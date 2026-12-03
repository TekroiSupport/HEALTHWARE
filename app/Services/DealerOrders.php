<?php

namespace App\Services;

use App\Domain\Dealers\DealerLinks;
use App\Domain\Dealers\DealerOrderRules;
use App\Domain\Identity\Role;
use App\Domain\Orders\OrderRules;
use App\Domain\Quotations\GstTaxCode;
use App\Models\DealerOrder;
use App\Models\DealerOrderLine;
use App\Models\DealerOrderLink;
use App\Models\EndUserPo;
use App\Models\EndUserPoLine;
use App\Models\Opportunity;
use App\Models\SapItem;
use App\Models\SapPartner;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\Payloads\DealerSalesOrderPayload;
use App\Sap\SapAccountFinancials;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Dealer orders, end-user POs and the links between them (docs/SPEC.md section 12).
 *
 * A dealer order is raised with the dealer's PO, approved by the RM over the person who raised
 * it (the NSM when a line is below MSP), credit-checked like a direct order, and queued as a
 * SAP sales order to the dealer with the dealer and end-user references.
 */
final class DealerOrders
{
    public function __construct(
        private readonly CrmQueue $queue,
        private readonly SapAccountFinancials $financials,
    ) {}

    /**
     * Dealers an order can be for: SAP customers of the Dealer group, not frozen.
     *
     * @return Collection<int, SapPartner>
     */
    public function dealers(string $company): Collection
    {
        return SapPartner::where('company', $company)->where('group_code', (int) config('crm.sap_dealer_group'))
            ->where('card_type', 'C')->where('frozen', false)->orderBy('name')->limit(1000)->get();
    }

    /**
     * @param  array{dealer_card_code: string, opportunity_id?: int|null, po_number: string, po_date: string, deliver_by: string}  $data
     * @param  list<array{item_code: string, quantity: float|string, unit_price: float|string, end_user_price?: float|string|null}>  $lines
     */
    public function create(User $by, array $data, array $lines, UploadedFile $file): DealerOrder
    {
        if ($by->role === Role::Dealer) {
            // a dealer orders for itself, at its own prices (section 12, D27)
            $data = [...$data, 'dealer_card_code' => (string) $by->dealer_card_code, 'opportunity_id' => null];
            $lines = $this->withDealerPrices($by, $lines);
        }
        $dealer = $this->dealer($by, $data['dealer_card_code']);
        $this->checkOpportunity($by, $data['opportunity_id'] ?? null);
        $rows = $this->checkedLines($lines);

        return DB::transaction(function () use ($by, $data, $dealer, $rows, $file) {
            $o = DealerOrder::create([
                'company' => $by->company,
                'dealer_card_code' => $dealer->card_code,
                'dealer_name' => $dealer->name,
                'owner_id' => $by->id,
                'opportunity_id' => $data['opportunity_id'] ?? null,
                'po_number' => trim($data['po_number']),
                'po_date' => $data['po_date'],
                'deliver_by' => $data['deliver_by'],
                'po_file' => $file->store('dealer-orders', 'local'),
                'po_file_name' => mb_substr($file->getClientOriginalName(), 0, 150),
                'status' => DealerOrderRules::PENDING,
                'approver_role' => $this->approver($rows, $by),
            ]);
            $this->saveLines($o, $rows);
            $o->events()->create(['action' => 'submitted', 'by_user_id' => $by->id]);

            return $o;
        });
    }

    /**
     * Correct a returned order and send it for approval again. Lines with end-user POs linked
     * stay, with at least the linked quantity.
     *
     * @param  array{po_number: string, po_date: string, deliver_by: string}  $data
     * @param  list<array<string, mixed>>  $lines
     */
    public function resubmit(User $by, DealerOrder $o, array $data, array $lines, ?UploadedFile $file): void
    {
        if (! DealerOrderRules::editable($o->status) || $o->owner_id !== $by->id) {
            throw ValidationException::withMessages(['lines' => 'Only the person who raised it changes an order returned for correction.']);
        }
        if ($by->role === Role::Dealer) {
            $lines = $this->withDealerPrices($by, $lines);
        }
        $rows = $this->checkedLines($lines);
        $linked = DealerOrderLink::whereIn('dealer_order_line_id', $o->lines()->pluck('id'))->with('orderLine:id,item_code')->get()
            ->groupBy(fn ($l) => $l->orderLine->item_code)->map(fn ($g) => (float) $g->sum('quantity'));
        $byItem = collect($rows)->groupBy('item_code')->map(fn ($g) => (float) $g->sum('quantity'));
        foreach ($linked as $item => $q) {
            if (($byItem[$item] ?? 0) < $q) {
                throw ValidationException::withMessages(['lines' => "End-user POs are linked to {$q} of {$item}: keep at least that many, or unlink them first."]);
            }
        }

        DB::transaction(function () use ($by, $o, $data, $rows, $file) {
            $o->update([
                'po_number' => trim($data['po_number']),
                'po_date' => $data['po_date'],
                'deliver_by' => $data['deliver_by'],
                'status' => DealerOrderRules::PENDING,
                'approver_role' => $this->approver($rows, $by),
                'remarks' => null,
                ...($file === null ? [] : ['po_file' => $file->store('dealer-orders', 'local'), 'po_file_name' => mb_substr($file->getClientOriginalName(), 0, 150)]),
            ]);
            $this->saveLines($o, $rows);
            $o->events()->create(['action' => 'resubmitted', 'by_user_id' => $by->id]);
        });
    }

    public function mayDecide(User $user, DealerOrder $o): bool
    {
        return $o->status === DealerOrderRules::PENDING && $user->role->maySell()
            && DealerOrderRules::mayDecide($user->role, $o->approver_role, $user->dataScope()->allowsOwner($o->owner_id), $o->owner_id === $user->id);
    }

    /**
     * Approve (credit check, then the sales order is queued), return for correction or reject.
     *
     * @param  'approve'|'return'|'reject'  $action
     */
    public function decide(User $by, DealerOrder $o, string $action, ?string $remarks): void
    {
        abort_unless($this->mayDecide($by, $o), 403, 'This dealer order is not waiting for you.');
        if ($action !== 'approve' && trim((string) $remarks) === '') {
            throw ValidationException::withMessages(['remarks' => 'Say why, so it can be corrected.']);
        }
        if ($action === 'approve' && ($missing = $this->itemsWithoutRate($o)) !== []) {
            throw ValidationException::withMessages(['remarks' => 'Sales Support must set the GST rate of '.implode(', ', $missing).' first.']);
        }
        $overdue = $action === 'approve' ? $this->overdue($o) : [];

        DB::transaction(function () use ($by, $o, $action, $remarks, $overdue) {
            $o->events()->create(['action' => match ($action) {
                'approve' => 'approved', 'return' => 'returned', default => 'rejected'
            }, 'remarks' => $remarks, 'by_user_id' => $by->id]);
            if ($action !== 'approve') {
                $o->update(['status' => $action === 'return' ? DealerOrderRules::RETURNED : DealerOrderRules::REJECTED, 'remarks' => $remarks]);

                return;
            }
            $o->update(['status' => $overdue === [] ? DealerOrderRules::QUEUED : DealerOrderRules::CREDIT_HOLD, 'overdue' => $overdue === [] ? null : $overdue, 'remarks' => $remarks]);
            if ($overdue === []) {
                $this->queueOrder($o, $by);
            }
        });
    }

    /**
     * Finance releases a credit hold or rejects the order, with remarks.
     *
     * @param  'release'|'reject'  $action
     */
    public function decideHold(User $by, DealerOrder $o, string $action, ?string $remarks): void
    {
        abort_unless($by->hasRole(Role::Finance), 403, 'Only Finance releases a credit hold.');
        if ($o->status !== DealerOrderRules::CREDIT_HOLD) {
            throw ValidationException::withMessages(['remarks' => 'This order is not on credit hold.']);
        }
        if (trim((string) $remarks) === '') {
            throw ValidationException::withMessages(['remarks' => 'Remarks are needed: they stay on the order.']);
        }
        DB::transaction(function () use ($by, $o, $action, $remarks) {
            $o->events()->create(['action' => $action === 'release' ? 'released' : 'rejected', 'remarks' => $remarks, 'by_user_id' => $by->id]);
            $o->update(['status' => $action === 'release' ? DealerOrderRules::QUEUED : DealerOrderRules::REJECTED, 'remarks' => $remarks]);
            if ($action === 'release') {
                $this->queueOrder($o, $by);
            }
        });
    }

    /**
     * @param  array{dealer_card_code: string, account_id?: int|null, end_user: string, organisation: string, address?: string|null, opportunity_id?: int|null, po_number: string, po_date: string}  $data
     * @param  list<array{item_code: string, quantity: float|string, unit_price: float|string}>  $lines
     */
    public function createEndUserPo(User $by, array $data, array $lines, UploadedFile $file): EndUserPo
    {
        if ($by->role === Role::Dealer) {
            $data = [...$data, 'dealer_card_code' => (string) $by->dealer_card_code, 'opportunity_id' => null, 'account_id' => null];
        }
        $dealer = $this->dealer($by, $data['dealer_card_code']);
        $opportunity = $this->checkOpportunity($by, $data['opportunity_id'] ?? null);
        $items = SapItem::whereIn('item_code', array_column($lines, 'item_code'))->where('active', true)->get()->keyBy('item_code');
        foreach (array_values($lines) as $i => $l) {
            if (! isset($items[$l['item_code']])) {
                throw ValidationException::withMessages(["lines.{$i}.item_code" => 'This item is not in the item list.']);
            }
            if ((float) $l['quantity'] <= 0 || floor((float) $l['quantity']) != (float) $l['quantity']) {
                throw ValidationException::withMessages(["lines.{$i}.quantity" => 'Quantity must be a whole number above 0.']);
            }
        }

        return DB::transaction(function () use ($by, $data, $lines, $file, $dealer, $opportunity, $items) {
            $po = EndUserPo::create([
                'company' => $by->company,
                'dealer_card_code' => $dealer->card_code,
                'dealer_name' => $dealer->name,
                'account_id' => $opportunity?->account_id ?? ($data['account_id'] ?? null),
                'end_user' => trim($data['end_user']),
                'organisation' => trim($data['organisation']),
                'address' => $data['address'] ?? null,
                'opportunity_id' => $opportunity?->id,
                'po_number' => trim($data['po_number']),
                'po_date' => $data['po_date'],
                'po_file' => $file->store('end-user-pos', 'local'),
                'po_file_name' => mb_substr($file->getClientOriginalName(), 0, 150),
                'owner_id' => $by->id,
            ]);
            $total = 0.0;
            foreach (array_values($lines) as $i => $l) {
                $po->lines()->create(['item_code' => $l['item_code'], 'name' => $items[$l['item_code']]->name, 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'sort' => $i]);
                $total += (float) $l['quantity'] * (float) $l['unit_price'];
            }
            $po->update(['total' => $total]);

            return $po;
        });
    }

    /**
     * Link part of a dealer order line to an end-user PO line. Locked, so two people linking at
     * once can never push the linked quantity over the order's.
     */
    public function link(User $by, EndUserPoLine $poLine, int $orderLineId, float $quantity): void
    {
        DB::transaction(function () use ($by, $poLine, $orderLineId, $quantity) {
            $orderLine = DealerOrderLine::lockForUpdate()->with('order')->find($orderLineId);
            if ($orderLine === null || ! DealerOrder::query()->visibleTo($by)->whereKey($orderLine->dealer_order_id)->exists()) {
                throw ValidationException::withMessages(['order_line_id' => 'Choose a dealer order line.']);
            }
            $poLine = EndUserPoLine::lockForUpdate()->with('po')->findOrFail($poLine->id);
            $problem = DealerLinks::problem($quantity,
                ['item' => $orderLine->item_code, 'quantity' => (float) $orderLine->quantity, 'linked' => (float) $orderLine->links()->sum('quantity'), 'status' => $orderLine->order->status, 'dealer' => $orderLine->order->dealer_card_code],
                ['item' => $poLine->item_code, 'quantity' => (float) $poLine->quantity, 'linked' => (float) $poLine->links()->sum('quantity'), 'dealer' => $poLine->po->dealer_card_code],
            );
            if ($problem !== null) {
                throw ValidationException::withMessages(['quantity' => $problem]);
            }
            $link = DealerOrderLink::firstOrNew(['dealer_order_line_id' => $orderLine->id, 'end_user_po_line_id' => $poLine->id]);
            $link->fill(['quantity' => (float) $link->quantity + $quantity, 'linked_by' => $by->id])->save();
        });
    }

    public function unlink(DealerOrderLink $link): void
    {
        if ($link->orderLine->order->orderNumber() !== null) {
            throw ValidationException::withMessages(['quantity' => 'The sales order is in SAP already: this link stays.']);
        }
        $link->delete();
    }

    /**
     * Facts for stage F of a dealer opportunity (section 7.3): the end user's PO, a dealer
     * order serving it, and that order's SAP sales order number.
     *
     * @return array{customerPo: bool, dealerAndEndUser: bool, sapOrder: bool}
     */
    public function stageFacts(Opportunity $o): array
    {
        $poLines = EndUserPoLine::whereIn('end_user_po_id', EndUserPo::where('opportunity_id', $o->id)->select('id'))->select('id');
        $orders = DealerOrder::where(fn ($q) => $q->where('opportunity_id', $o->id)
            ->orWhereIn('id', DealerOrderLine::whereIn('id', DealerOrderLink::whereIn('end_user_po_line_id', $poLines)->select('dealer_order_line_id'))->select('dealer_order_id')))
            ->where('status', DealerOrderRules::QUEUED)->with('job')->get();

        return [
            'customerPo' => EndUserPo::where('opportunity_id', $o->id)->exists(),
            'dealerAndEndUser' => DealerOrderLink::whereIn('end_user_po_line_id', $poLines)->exists(),
            'sapOrder' => $orders->contains(fn (DealerOrder $d) => $d->orderNumber() !== null),
        ];
    }

    /**
     * Items with no GST rate: the order cannot be approved until Sales Support sets them.
     *
     * @return list<string>
     */
    public function itemsWithoutRate(DealerOrder $o): array
    {
        $rates = SapItem::whereIn('item_code', $o->lines()->pluck('item_code'))->pluck('gst_rate', 'item_code');

        return $o->lines()->pluck('item_code')->unique()->filter(fn ($c) => ! in_array($rates[$c] ?? null, GstTaxCode::RATES, true))->values()->all();
    }

    private function queueOrder(DealerOrder $o, User $by): void
    {
        $o->load('lines.links.poLine.po.account', 'owner');
        $pos = $o->lines->flatMap(fn ($l) => $l->links->map(fn ($k) => $k->poLine->po))->unique('id')->values();
        $endUser = $pos->map(fn ($p) => $p->account?->sap_card_code)->filter()->unique();
        $endUserPos = $pos->isEmpty() ? null : $pos->pluck('po_number')->implode(', ');

        $job = $this->queue->add(DocumentType::SalesOrder, 'create', 'dealer_order', $o->id, 1,
            DealerSalesOrderPayload::from($o, [
                'dealerState' => SapPartner::whereKey($o->dealer_card_code)->value('state'),
                'companyState' => (string) config('crm.company_state'),
                'rates' => SapItem::whereIn('item_code', $o->lines->pluck('item_code'))->pluck('gst_rate', 'item_code')->all(),
                'warehouse' => (string) config('crm.quote_warehouse'),
                'salesPerson' => $o->owner?->sap_slp_code,
                'approvalId' => $o->events()->where('action', 'approved')->latest('id')->value('id'),
                // one end user only: an order serving several end users carries their PO numbers, not a code
                'endUser' => $endUser->count() === 1 ? $endUser->first() : null,
                'endUserPos' => $endUserPos,
            ], now()->toDateString()),
            $by->id);
        $o->update(['queue_item_id' => $job->id, 'end_user_pos' => $endUserPos === null ? null : mb_substr($endUserPos, 0, 100)]);
        $o->events()->create(['action' => 'queued', 'by_user_id' => $by->id]);
    }

    /**
     * @return list<array{docNum: int, days: int, balance: float}>
     */
    private function overdue(DealerOrder $o): array
    {
        try {
            $invoices = $this->financials->openInvoices($o->dealer_card_code);
        } catch (Throwable) {
            throw ValidationException::withMessages(['remarks' => Orders::SAP_DOWN]);
        }

        return OrderRules::overdue($invoices, now()->toDateString(), (int) config('crm.credit_hold_overdue_days'));
    }

    /**
     * A dealer's lines priced from its SAP dealer price list: a dealer cannot type its own price.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function withDealerPrices(User $by, array $lines): array
    {
        try {
            $prices = app(DealerPrices::class)->prices((string) $by->dealer_card_code, array_column($lines, 'item_code'));
        } catch (Throwable) {
            throw ValidationException::withMessages(['lines' => 'Your prices could not be read from SAP just now. Try again in a few minutes.']);
        }
        foreach (array_values($lines) as $i => $l) {
            if (! isset($prices[$l['item_code']])) {
                throw ValidationException::withMessages(["lines.{$i}.item_code" => 'Healthware has not set your price for this item. Ask your Healthware contact.']);
            }
            $lines[$i]['unit_price'] = $prices[$l['item_code']];
        }

        return array_values($lines);
    }

    private function dealer(User $by, string $code): SapPartner
    {
        $dealer = $this->dealers($by->company)->firstWhere('card_code', $code);
        if ($dealer === null) {
            throw ValidationException::withMessages(['dealer_card_code' => 'Choose a dealer from the list.']);
        }

        return $dealer;
    }

    private function checkOpportunity(User $by, ?int $id): ?Opportunity
    {
        if ($id === null) {
            return null;
        }
        $o = Opportunity::query()->visibleTo($by)->find($id);
        if ($o === null || $o->channel !== 'dealer') {
            throw ValidationException::withMessages(['opportunity_id' => 'Choose a dealer opportunity.']);
        }

        return $o;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{item_code: string, name: string, part_number: string|null, quantity: float, mrp: float, msp: float|null, unit_price: float, end_user_price: float|null}>
     */
    private function checkedLines(array $lines): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one item.']);
        }
        $items = SapItem::whereIn('item_code', array_column($lines, 'item_code'))->where('active', true)->get()->keyBy('item_code');
        $rows = [];
        foreach (array_values($lines) as $i => $l) {
            $item = $items[$l['item_code']] ?? null;
            if ($item === null) {
                throw ValidationException::withMessages(["lines.{$i}.item_code" => 'This item is not in the item list.']);
            }
            $rows[] = [
                'item_code' => $item->item_code, 'name' => $item->name, 'part_number' => $item->part_number,
                'quantity' => (float) $l['quantity'], 'mrp' => (float) $item->mrp, 'msp' => $item->msp === null ? null : (float) $item->msp,
                'unit_price' => (float) $l['unit_price'],
                'end_user_price' => ($l['end_user_price'] ?? null) === null || $l['end_user_price'] === '' ? null : (float) $l['end_user_price'],
            ];
        }
        $problems = DealerOrderRules::lineProblems(array_map(fn ($r) => ['quantity' => $r['quantity'], 'price' => $r['unit_price'], 'mrp' => $r['mrp'], 'endUserPrice' => $r['end_user_price']], $rows));
        if ($problems !== []) {
            throw ValidationException::withMessages(collect($problems)->mapWithKeys(fn ($p, $i) => ["lines.{$i}.unit_price" => $p])->all());
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function approver(array $rows, User $by): Role
    {
        return DealerOrderRules::approver(array_map(fn ($r) => ['price' => $r['unit_price'], 'msp' => $r['msp']], $rows), $by->role);
    }

    /**
     * Replace the lines, keeping each item's line (and its links) where the item stays.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function saveLines(DealerOrder $o, array $rows): void
    {
        $existing = $o->lines()->get()->keyBy('item_code');
        $keep = [];
        $total = 0.0;
        foreach ($rows as $i => $r) {
            $line = $existing[$r['item_code']] ?? null;
            $values = [...$r, 'sort' => $i];
            if ($line !== null && ! in_array($line->id, $keep, true)) {
                $line->update($values);
            } else {
                $line = $o->lines()->create($values);
            }
            $keep[] = $line->id;
            $total += $r['quantity'] * $r['unit_price'];
        }
        $o->lines()->whereNotIn('id', $keep)->delete();
        $o->update(['total' => $total]);
    }
}
