<?php

namespace App\Services;

use App\Domain\Demos\DemoFlow;
use App\Domain\Leads\LeadStatus;
use App\Domain\Opportunities\Stage;
use App\Domain\Opportunities\StageGate;
use App\Models\Demo;
use App\Models\Lead;
use App\Models\Opportunity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creating, editing and moving opportunities (docs/SPEC.md sections 7.1 step 5a, 7.3, 7.5).
 * Every change writes opportunity_history in the same transaction.
 */
final class Opportunities
{
    /**
     * What the stage gate needs to know.
     *
     * @return array<string, mixed>
     */
    public function facts(Opportunity $o, array $extra = []): array
    {
        $o->loadMissing('lines', 'account');

        return [
            'account' => $o->account !== null && $o->account->cluster_id !== null,
            'contact' => $o->contact() !== null,
            'principal' => $o->principal_id !== null,
            'bomLines' => $o->lines->filter(fn ($l) => (float) $l->quantity > 0)->count(),
            'value' => (float) $o->expected_value,
            'closeDate' => $o->expected_close_on !== null,
            'approvedDemo' => Demo::where('opportunity_id', $o->id)->whereIn('status', DemoFlow::APPROVED_OR_LATER)->exists(),
            ...QuoteApprovals::stageFacts($o),
            'forecastStatusAll' => app(Forecasts::class)->everyLineHasStatus($o),
            ...($o->isRobotic() ? app(Robotics::class)->facts($o, (bool) ($extra['withAdvance'] ?? false)) : []),
            // direct: the customer PO and its sales order; dealer: the end user's PO, the dealer order serving it and its sales order
            ...($o->channel === 'dealer' ? app(DealerOrders::class)->stageFacts($o) : [...app(Orders::class)->stageFacts($o), 'dealerAndEndUser' => false]),
            'dealerSale' => $o->channel === 'dealer',
            ...$extra,
        ];
    }

    /**
     * Create at stage A. The data must already meet stage A (checked here too).
     *
     * @param  array<string, mixed>  $data  opportunity fields
     * @param  list<array<string, mixed>>  $lines
     */
    public function create(User $by, array $data, array $lines, ?Lead $fromLead = null): Opportunity
    {
        return DB::transaction(function () use ($by, $data, $lines, $fromLead) {
            $robotic = $data['robotic'] ?? null;
            unset($data['robotic']);
            $start = $robotic === null ? Stage::A : Stage::C1;
            $o = Opportunity::create([
                ...$data,
                'company' => $by->company,
                'pipeline' => $robotic === null ? 'standard' : 'robotic',
                'stage' => $start,
                'owner_id' => $fromLead?->owner_id ?? $by->id,
                'lead_id' => $fromLead?->id,
                'source' => $fromLead?->source ?? $data['source'],
                // the event stays with the business it brought (section 7.1)
                'event_id' => $fromLead?->event_id ?? ($data['event_id'] ?? null),
                'created_by' => $by->id,
            ]);
            $this->saveLines($o, $lines);
            if ($robotic !== null) {
                app(Robotics::class)->start($o, $robotic);
            }

            $missing = StageGate::missing($start, $this->facts($o->fresh()));
            if ($missing !== []) {
                throw ValidationException::withMessages(['stage' => "Missing for stage {$start->value}: ".implode('; ', $missing).'.']);
            }

            $o->history()->create([
                'kind' => 'created',
                'to_stage' => $start->value,
                'details' => ['source' => $o->source, 'lead_id' => $fromLead?->id],
                'by_user_id' => $by->id,
            ]);

            if ($fromLead !== null) {
                $fromStatus = $fromLead->status;
                $fromLead->update(['status' => LeadStatus::Converted, 'opportunity_id' => $o->id, 'follow_up_on' => null]);
                $fromLead->history()->create([
                    'kind' => 'status',
                    'from_status' => $fromStatus->value,
                    'to_status' => LeadStatus::Converted->value,
                    'details' => ['opportunity_id' => $o->id],
                    'by_user_id' => $by->id,
                ]);
            }

            return $o;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $lines
     */
    public function update(User $by, Opportunity $o, array $data, array $lines): void
    {
        if (! $o->stage->isOpen()) {
            throw ValidationException::withMessages(['stage' => 'A closed opportunity cannot be edited. Ask your Regional Manager to reopen it.']);
        }

        DB::transaction(function () use ($by, $o, $data, $lines) {
            $before = $o->lines->map(fn ($l) => [$l->product, $l->description, (float) $l->quantity])->all();
            $o->update($data);
            $this->saveLines($o, $lines);
            $o->unsetRelation('lines');

            $missing = StageGate::missing($o->stage, $this->facts($o->fresh()));
            if ($missing !== []) {
                throw ValidationException::withMessages(['stage' => "Missing for stage {$o->stage->value}: ".implode('; ', $missing).'.']);
            }

            $after = $o->fresh('lines')->lines->map(fn ($l) => [$l->product, $l->description, (float) $l->quantity])->all();
            if ($before !== $after) {
                // the BOM changes until the order is final; reports track how (R12)
                $o->history()->create(['kind' => 'bom', 'details' => ['before' => $before, 'after' => $after], 'by_user_id' => $by->id]);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $input  loss_reason, competitor, remarks, reopen_reason
     */
    public function move(User $by, Opportunity $o, Stage $to, array $input): void
    {
        $facts = $this->facts($o, [
            'withAdvance' => $to === Stage::C5,
            'lossReason' => $input['loss_reason'] ?? null,
            'competitor' => $input['competitor'] ?? null,
            'remarks' => $input['remarks'] ?? null,
        ]);

        $problems = StageGate::check($o->stage, $to, $by->role, $facts, $input['reopen_reason'] ?? null, $o->isRobotic());
        if ($problems !== []) {
            throw ValidationException::withMessages(['stage' => $problems]);
        }

        DB::transaction(function () use ($by, $o, $to, $input) {
            $from = $o->stage;
            $changes = ['stage' => $to];

            if ($to === Stage::E) {
                $changes += [
                    'loss_reason' => $input['loss_reason'],
                    'competitor' => $input['competitor'] ?? null,
                    'stage_before_close' => $from,
                    'closed_at' => now(),
                ];
            } elseif (! $from->isOpen()) { // reopened
                $changes += ['loss_reason' => null, 'competitor' => null, 'closed_at' => null, 'stage_before_close' => null];
            }
            $o->update($changes);
            app(Robotics::class)->moved($o, $from, $to);

            $o->history()->create([
                'kind' => 'stage',
                'from_stage' => $from->value,
                'to_stage' => $to->value,
                'details' => array_filter(['loss_reason' => $input['loss_reason'] ?? null, 'competitor' => $input['competitor'] ?? null]),
                'remarks' => $input['reopen_reason'] ?? $input['remarks'] ?? null,
                'by_user_id' => $by->id,
            ]);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function saveLines(Opportunity $o, array $lines): void
    {
        $o->lines()->delete();
        foreach (array_values($lines) as $i => $line) {
            $o->lines()->create([
                'product' => $line['product'],
                'description' => $line['description'],
                'quantity' => $line['quantity'],
                'unit_value' => $line['unit_value'] ?? null,
                'sort' => $i,
            ]);
        }
    }
}
