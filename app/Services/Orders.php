<?php

namespace App\Services;

use App\Domain\Accounts\IndianState;
use App\Domain\Accounts\TaxIds;
use App\Domain\Identity\Role;
use App\Domain\Opportunities\Stage;
use App\Domain\Orders\OrderRules;
use App\Domain\Posting\QueueStatus;
use App\Domain\Quotations\QuoteCategory;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Account;
use App\Models\CustomerRequest;
use App\Models\Opportunity;
use App\Models\OrderRequest;
use App\Models\QueueItem;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Sap\DocumentType;
use App\Sap\Payloads\CustomerConversionPayload;
use App\Sap\Payloads\SalesOrderPayload;
use App\Sap\SapAccountFinancials;
use App\Sap\SapCatalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * From customer PO to SAP sales order (docs/SPEC.md sections 8.2 and 13).
 *
 * 1. The Exec records the customer's PO against the issued Proforma Invoice; its value must
 *    match the PI within the tolerance.
 * 2. A business partner that is not a customer yet needs the customer creation request,
 *    which Finance approves (the queue converts the partner) or rejects.
 * 3. Invoices overdue too long put the order on credit hold, which Finance releases or rejects.
 * 4. The sales order is queued, copied from the PI's SAP quotation.
 */
final class Orders
{
    public const SAP_DOWN = 'SAP could not be read just now. Try again in a few minutes.';

    public function __construct(
        private readonly CrmQueue $queue,
        private readonly SapCatalog $catalog,
        private readonly SapAccountFinancials $financials,
    ) {}

    /**
     * Proforma Invoices a PO can be recorded against: issued or accepted.
     *
     * @return Collection<int, QuoteVersion>
     */
    public function proformas(Opportunity $o)
    {
        return QuoteVersion::where('opportunity_id', $o->id)->where('category', QuoteCategory::ProformaInvoice->value)
            ->whereIn('status', [QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED])->orderByDesc('version')->get();
    }

    /**
     * The order request that counts for the opportunity: the latest one not rejected.
     */
    public function live(Opportunity $o): ?OrderRequest
    {
        return OrderRequest::where('opportunity_id', $o->id)->where('status', '!=', OrderRules::REJECTED)->latest('id')->first();
    }

    /**
     * Facts for stage F (section 7.3).
     *
     * @return array{customerPo: bool, sapOrder: bool}
     */
    public function stageFacts(Opportunity $o): array
    {
        $r = $this->live($o);

        return ['customerPo' => $r !== null, 'sapOrder' => $r?->orderNumber() !== null];
    }

    /**
     * Whether the account must become a customer first, read live from SAP.
     * True when SAP still has it as a lead and no creation request was approved.
     *
     * @throws ValidationException when SAP cannot be read
     */
    public function needsCustomer(Account $account, string $field = 'po_number'): bool
    {
        if (CustomerRequest::where('account_id', $account->id)->where('status', CustomerRequest::APPROVED)->exists()) {
            return false;
        }

        return ($this->header($account, $field)['type'] ?? 'L') !== 'C';
    }

    public function pendingCustomerRequest(Account $account): ?CustomerRequest
    {
        return CustomerRequest::where('account_id', $account->id)->where('status', CustomerRequest::PENDING)->latest('id')->first();
    }

    /**
     * Record the customer's PO. $customer holds the customer creation request when the
     * business partner is not a customer yet.
     *
     * @param  array{quote_version_id: int, po_number: string, po_date: string, po_value: float|string, deliver_by: string}  $data
     * @param  array<string, mixed>|null  $customer  validated fields with gst_file and pan_file uploads
     */
    public function submit(User $by, Opportunity $o, array $data, UploadedFile $poFile, ?array $customer): OrderRequest
    {
        $o->loadMissing('account', 'owner');
        if (! $o->stage->isOpen() || $o->stage === Stage::F) {
            throw ValidationException::withMessages(['po_number' => 'This opportunity is closed.']);
        }
        if ($o->channel === 'dealer') {
            throw ValidationException::withMessages(['po_number' => 'Dealer orders are recorded with the dealer order, not here.']);
        }
        if ($this->live($o) !== null) {
            throw ValidationException::withMessages(['po_number' => 'This opportunity has a customer PO already.']);
        }

        $pi = $this->proformas($o)->firstWhere('id', (int) $data['quote_version_id']);
        if ($pi === null) {
            throw ValidationException::withMessages(['quote_version_id' => 'Choose an issued Proforma Invoice of this opportunity.']);
        }
        if ($this->piJob($pi)?->status !== QueueStatus::Posted) {
            throw ValidationException::withMessages(['quote_version_id' => 'This Proforma Invoice has not reached SAP yet. See "Not yet posted".']);
        }
        if (($problem = OrderRules::poProblem((float) $data['po_value'], (float) $pi->total_net, (float) config('crm.po_pi_tolerance_percent'))) !== null) {
            throw ValidationException::withMessages(['po_value' => $problem]);
        }

        $account = $o->account;
        $needsCustomer = $this->needsCustomer($account);
        $pending = $this->pendingCustomerRequest($account);
        if ($needsCustomer && $pending === null && $customer === null) {
            throw ValidationException::withMessages(['customer' => "{$account->name} is not a customer in SAP yet. Fill in the customer details for Finance."]);
        }
        if ($needsCustomer && $pending === null) {
            $this->checkCustomer($customer);
        }
        $overdue = $needsCustomer ? [] : $this->overdue($account, 'po_number');

        return DB::transaction(function () use ($by, $o, $pi, $data, $poFile, $customer, $account, $needsCustomer, $pending, $overdue) {
            if ($needsCustomer && $pending === null) {
                $this->createCustomerRequest($by, $account, $customer);
            }

            $r = OrderRequest::create([
                'opportunity_id' => $o->id,
                'quote_version_id' => $pi->id,
                'account_id' => $account->id,
                'po_number' => trim($data['po_number']),
                'po_date' => $data['po_date'],
                'po_value' => $data['po_value'],
                'deliver_by' => $data['deliver_by'],
                'po_file' => $poFile->store("orders/{$o->id}", 'local'),
                'po_file_name' => mb_substr($poFile->getClientOriginalName(), 0, 150),
                'status' => OrderRules::next(! $needsCustomer, $overdue !== [], false),
                'overdue' => $overdue === [] ? null : $overdue,
                'created_by' => $by->id,
            ]);
            $pi->update(['status' => QuoteWorkflow::ACCEPTED]);
            $o->history()->create(['kind' => 'order', 'details' => ['order_request_id' => $r->id, 'po_number' => $r->po_number, 'status' => $r->status], 'by_user_id' => $by->id]);

            if ($r->status === OrderRules::QUEUED) {
                $this->queueOrder($r, $by);
            }

            return $r;
        });
    }

    /**
     * Send the customer details again after Finance rejected them.
     *
     * @param  array<string, mixed>  $customer
     */
    public function resubmitCustomer(User $by, OrderRequest $r, array $customer): void
    {
        if ($r->status !== OrderRules::CUSTOMER_PENDING || $this->pendingCustomerRequest($r->account) !== null) {
            throw ValidationException::withMessages(['customer' => 'Finance has these customer details already.']);
        }
        $this->checkCustomer($customer);
        DB::transaction(fn () => $this->createCustomerRequest($by, $r->account, $customer));
    }

    public function mayDecide(User $user): bool
    {
        return $user->hasRole(Role::Finance);
    }

    /**
     * Finance approves (the queue converts the partner to a customer, and the orders waiting
     * for it go on) or rejects with remarks.
     *
     * @param  'approve'|'reject'  $action
     */
    public function decideCustomer(User $by, CustomerRequest $cr, string $action, ?string $remarks): void
    {
        abort_unless($this->mayDecide($by), 403, 'Only Finance decides customer creation.');
        if ($cr->status !== CustomerRequest::PENDING) {
            throw ValidationException::withMessages(['remarks' => 'This request has been decided already.']);
        }
        if ($action === 'reject' && trim((string) $remarks) === '') {
            throw ValidationException::withMessages(['remarks' => 'Say why, so the Sales Exec knows what to correct.']);
        }

        $account = $cr->account;
        if ($action === 'reject') {
            $cr->update(['status' => CustomerRequest::REJECTED, 'remarks' => $remarks, 'decided_by' => $by->id, 'decided_at' => now()]);

            return;
        }

        $header = $this->header($account, 'remarks');
        $waiting = OrderRequest::where('account_id', $account->id)->where('status', OrderRules::CUSTOMER_PENDING)->get();
        $overdue = $waiting->isEmpty() ? [] : $this->overdue($account, 'remarks');

        DB::transaction(function () use ($by, $cr, $remarks, $account, $header, $waiting, $overdue) {
            $job = $this->queue->add(DocumentType::BusinessPartner, 'update', 'account', $account->id, $cr->id,
                CustomerConversionPayload::from($cr, ['bill' => $header['bill'] ?? null, 'ship' => $header['ship'] ?? null]),
                $by->id, null, "BusinessPartners('{$account->sap_card_code}')");
            $cr->update(['status' => CustomerRequest::APPROVED, 'remarks' => $remarks, 'decided_by' => $by->id, 'decided_at' => now(), 'queue_item_id' => $job->id]);
            // legal fields change only through Finance (section 8.2, step 5)
            $account->forceFill(['gstin' => $cr->gstin, 'pan' => $cr->pan, 'state' => $cr->bill_state])->save();

            foreach ($waiting as $r) {
                $status = OrderRules::next(true, $overdue !== [], false);
                $r->update(['status' => $status, 'overdue' => $overdue === [] ? null : $overdue]);
                if ($status === OrderRules::QUEUED) {
                    $this->queueOrder($r, $by);
                }
            }
        });
    }

    /**
     * Finance releases a credit hold (the order is queued) or rejects the order. Remarks either way.
     *
     * @param  'release'|'reject'  $action
     */
    public function decideHold(User $by, OrderRequest $r, string $action, ?string $remarks): void
    {
        abort_unless($this->mayDecide($by), 403, 'Only Finance releases a credit hold.');
        if ($r->status !== OrderRules::CREDIT_HOLD) {
            throw ValidationException::withMessages(['remarks' => 'This order is not on credit hold.']);
        }
        if (trim((string) $remarks) === '') {
            throw ValidationException::withMessages(['remarks' => 'Remarks are needed: they stay on the order.']);
        }

        DB::transaction(function () use ($by, $r, $action, $remarks) {
            $r->update(['status' => $action === 'release' ? OrderRules::next(true, true, true) : OrderRules::REJECTED,
                'remarks' => $remarks, 'decided_by' => $by->id, 'decided_at' => now()]);
            if ($r->status === OrderRules::QUEUED) {
                $this->queueOrder($r, $by);
            }
        });
    }

    /**
     * The PI's quotation job.
     */
    public function piJob(QuoteVersion $pi): ?QueueItem
    {
        return QueueItem::where(['doc_type' => DocumentType::Quotation->value, 'operation' => 'create', 'record_type' => 'quote_version', 'record_id' => $pi->id])->first();
    }

    private function queueOrder(OrderRequest $r, User $by): void
    {
        $r->loadMissing('proforma', 'account', 'opportunity.owner');
        // the conversion to customer, if it has not reached SAP yet
        $conversion = CustomerRequest::where('account_id', $r->account_id)->where('status', CustomerRequest::APPROVED)->latest('id')->first()?->job;
        $parent = $conversion !== null && $conversion->status !== QueueStatus::Posted ? $conversion : null;
        $approvalId = $r->proforma->approvals()->where('action', 'approve')->latest('id')->value('id');

        $job = $this->queue->add(DocumentType::SalesOrder, 'create', 'order_request', $r->id, 1,
            SalesOrderPayload::from($r, (string) $r->account->sap_card_code, (int) $this->piJob($r->proforma)->sap_key,
                $approvalId, $r->opportunity->owner?->sap_slp_code, now()->toDateString()),
            $by->id, $parent);
        $r->update(['queue_item_id' => $job->id]);
    }

    /**
     * @param  array<string, mixed>  $c
     */
    private function checkCustomer(array $c): void
    {
        $errors = [];
        $gstin = $c['gstin'] ?? null;
        if (! TaxIds::panValid($c['pan'] ?? null)) {
            $errors['customer.pan'] = 'This is not a valid PAN: five letters, four digits, a letter.';
        }
        if ($gstin !== null) {
            if (! TaxIds::gstinValid($gstin)) {
                $errors['customer.gstin'] = 'This GSTIN is not valid: check each character.';
            } elseif (TaxIds::panOfGstin($gstin) !== ($c['pan'] ?? null)) {
                $errors['customer.pan'] = 'The PAN must be the one inside the GSTIN ('.TaxIds::panOfGstin($gstin).').';
            } elseif (! IndianState::gstinMatches($gstin, $c['bill_state'] ?? null)) {
                $errors['customer.bill_state'] = 'The GSTIN is not from '.IndianState::name($c['bill_state'] ?? null).'.';
            }
            if (($c['gst_file'] ?? null) === null) {
                $errors['customer.gst_file'] = 'Attach the GST registration certificate.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, mixed>  $c
     */
    private function createCustomerRequest(User $by, Account $account, array $c): CustomerRequest
    {
        $gst = $c['gst_file'] ?? null;
        $pan = $c['pan_file'];
        $same = (bool) ($c['ship_same'] ?? false);

        return CustomerRequest::create([
            'account_id' => $account->id,
            'gstin' => $c['gstin'] ?? null,
            'pan' => $c['pan'],
            'pay_terms_code' => (int) $c['pay_terms_code'],
            'pay_terms_name' => mb_substr((string) $c['pay_terms_name'], 0, 120),
            'bill_street' => $c['bill_street'], 'bill_city' => $c['bill_city'], 'bill_pin' => $c['bill_pin'], 'bill_state' => $c['bill_state'],
            'ship_street' => $same ? $c['bill_street'] : $c['ship_street'],
            'ship_city' => $same ? $c['bill_city'] : $c['ship_city'],
            'ship_pin' => $same ? $c['bill_pin'] : $c['ship_pin'],
            'ship_state' => $same ? $c['bill_state'] : $c['ship_state'],
            'gst_file' => $gst?->store("customers/{$account->id}", 'local'),
            'gst_file_name' => $gst === null ? null : mb_substr($gst->getClientOriginalName(), 0, 150),
            'pan_file' => $pan->store("customers/{$account->id}", 'local'),
            'pan_file_name' => mb_substr($pan->getClientOriginalName(), 0, 150),
            'status' => CustomerRequest::PENDING,
            'created_by' => $by->id,
        ]);
    }

    /**
     * @return array{type: string, bill: string|null, ship: string|null}|null
     */
    private function header(Account $account, string $field): ?array
    {
        if ($account->sap_card_code === null) {
            return null;
        }
        try {
            return $this->catalog->partnerHeader($account->sap_card_code);
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => self::SAP_DOWN]);
        }
    }

    /**
     * @return list<array{docNum: int, days: int, balance: float}>
     */
    private function overdue(Account $account, string $field): array
    {
        try {
            $invoices = $this->financials->openInvoices((string) $account->sap_card_code);
        } catch (Throwable) {
            throw ValidationException::withMessages([$field => self::SAP_DOWN]);
        }

        return OrderRules::overdue($invoices, now()->toDateString(), (int) config('crm.credit_hold_overdue_days'));
    }
}
