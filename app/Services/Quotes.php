<?php

namespace App\Services;

use App\Domain\Quotations\ApprovalRoute;
use App\Domain\Quotations\LinePrice;
use App\Domain\Quotations\QuoteCategory;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Opportunity;
use App\Models\QuoteLine;
use App\Models\QuoteVersion;
use App\Models\SapItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quotation versions and their lines (docs/SPEC.md section 9). Prices are worked
 * out here, never by a screen; the approval route is worked out on every save.
 */
final class Quotes
{
    /**
     * A new Draft version. Lines are copied from the latest version, keeping their
     * frozen MRP and MSP; the first version starts empty.
     */
    public function newVersion(User $by, Opportunity $o, QuoteCategory $category): QuoteVersion
    {
        if (! $o->stage->isOpen()) {
            throw ValidationException::withMessages(['category' => 'The opportunity is closed.']);
        }
        if (QuoteVersion::where('opportunity_id', $o->id)->whereIn('status', ['DRAFT', 'SENT_BACK', 'PENDING'])->exists()) {
            throw ValidationException::withMessages(['category' => 'This opportunity already has a version in progress. Finish it first.']);
        }
        $approvedDq = QuoteVersion::where('opportunity_id', $o->id)->where('category', 'DQ')->whereIn('status', ['APPROVED', 'ISSUED', 'ACCEPTED'])->exists();
        if (! in_array($category, QuoteCategory::allowedNext($approvedDq), true)) {
            throw ValidationException::withMessages(['category' => 'A Proforma Invoice needs an approved Discounted Quote before it.']);
        }

        return DB::transaction(function () use ($by, $o, $category) {
            $latest = QuoteVersion::where('opportunity_id', $o->id)->orderByDesc('version')->with('lines')->first();
            $dqSequence = $category === QuoteCategory::Discounted
                ? QuoteVersion::where('opportunity_id', $o->id)->where('category', 'DQ')->max('dq_sequence') + 1
                : null;

            $v = QuoteVersion::create([
                'opportunity_id' => $o->id,
                'quote_no' => 'QT-'.(1000 + $o->id),
                'version' => ($latest->version ?? 0) + 1,
                'category' => $category,
                'dq_sequence' => $dqSequence,
                'status' => QuoteVersion::DRAFT,
                'created_by' => $by->id,
            ]);

            if ($latest !== null) {
                foreach ($latest->lines as $l) {
                    $v->lines()->create($l->only(['item_code', 'name', 'part_number', 'quantity', 'mrp', 'msp', 'cost', 'discount_percent', 'net_unit', 'net_total', 'below_msp_percent', 'msp_reason', 'sort']));
                }
                if ($category === QuoteCategory::Budgetary) {
                    $v->lines()->update(['discount_percent' => 0]); // a budgetary quote is at MRP
                }
            }

            $this->recalculate($v->fresh());

            return $v->fresh();
        });
    }

    /**
     * Replace a draft's lines. New items take MRP, MSP and cost from the item copy now;
     * items already on the version keep the prices frozen on it.
     *
     * @param  list<array{item_code: string, quantity: float, discount_percent: float, msp_reason?: string|null}>  $input
     */
    public function saveLines(QuoteVersion $v, array $input, ?string $remarks): void
    {
        if (! QuoteWorkflow::editable($v->status)) {
            throw ValidationException::withMessages(['lines' => 'Only a draft or a sent-back version can be changed. Start a new version.']);
        }

        $principal = $v->opportunity->principal;
        $frozen = $v->lines->keyBy('item_code');
        $items = SapItem::whereIn('item_code', array_column($input, 'item_code'))->where('active', true)->get()->keyBy('item_code');

        DB::transaction(function () use ($v, $input, $frozen, $items, $principal, $remarks) {
            $v->lines()->delete();
            foreach (array_values($input) as $i => $row) {
                $source = $frozen[$row['item_code']] ?? $items[$row['item_code']] ?? null;
                if ($source === null) {
                    throw ValidationException::withMessages(["lines.{$i}.item_code" => 'This item is not in the item list.']);
                }
                if ($source instanceof SapItem && $source->principal_code !== $principal->code) {
                    throw ValidationException::withMessages(["lines.{$i}.item_code" => "This item is not a {$principal->name} item."]);
                }
                $discount = $v->category === QuoteCategory::Budgetary ? 0.0 : (float) $row['discount_percent'];

                $v->lines()->create([
                    'item_code' => $source->item_code,
                    'name' => $source->name,
                    'part_number' => $source->part_number,
                    'quantity' => $row['quantity'],
                    'mrp' => $source->mrp,
                    'msp' => $source->msp,
                    'cost' => $source->getAttribute('cost'),
                    'discount_percent' => $discount,
                    'net_unit' => 0,
                    'net_total' => 0,
                    'msp_reason' => $row['msp_reason'] ?? null,
                    'sort' => $i,
                ]);
            }
            $v->update(['remarks' => $remarks]);
            $this->recalculate($v->fresh());
        });
    }

    /**
     * Prices, totals and the approval route, from the lines as stored.
     */
    public function recalculate(QuoteVersion $v): void
    {
        $v->load('lines', 'opportunity.principal.bands');
        $routeLines = [];
        $totalMrp = 0.0;
        $totalNet = 0.0;
        $below = 0;

        foreach ($v->lines as $line) {
            $p = LinePrice::of((float) $line->mrp, (float) $line->discount_percent, (float) $line->quantity);
            $belowMsp = $p->belowMspPercent($line->msp === null ? null : (float) $line->msp);
            $line->update([
                'discount_percent' => $p->discountPercent,
                'net_unit' => $p->netUnit,
                'net_total' => $p->netTotal,
                'below_msp_percent' => $belowMsp,
            ]);
            $routeLines[] = ['discountPercent' => $p->discountPercent, 'belowMspPercent' => $belowMsp];
            $totalMrp += $p->mrpTotal;
            $totalNet += $p->netTotal;
            $below += $belowMsp > 0 ? 1 : 0;
        }

        $route = ApprovalRoute::for($routeLines, $v->opportunity->principal->routingBands(), (float) config('crm.rm_msp_limit_percent'));

        $v->update([
            'route' => ['steps' => array_map(fn ($r) => $r->value, $route['steps']), 'mspLines' => $route['mspLines'], 'beyondRmLimit' => $route['beyondRmLimit']],
            'route_summary' => $route['blocked'] === null ? ApprovalRoute::describe($route['steps']) : 'Cannot be routed',
            'blocked_reason' => $route['blocked'],
            'total_mrp' => round($totalMrp, 2),
            'total_net' => round($totalNet, 2),
            'lines_below_msp' => $below,
        ]);
    }

    /**
     * Lines below MSP need a reason before the version goes for approval (section 9.3).
     *
     * @return list<int> indexes of lines below MSP without a reason
     */
    public function missingMspReasons(QuoteVersion $v): array
    {
        return $v->lines->values()
            ->filter(fn (QuoteLine $l) => (float) $l->below_msp_percent > 0 && trim((string) $l->msp_reason) === '')
            ->keys()->all();
    }
}
