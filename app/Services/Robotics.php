<?php

namespace App\Services;

use App\Domain\Opportunities\RoboticGate;
use App\Domain\Opportunities\Stage;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Opportunity;
use App\Models\OpportunityRobotic;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Sap\SapAccountFinancials;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Robotic system opportunities, stages C1 to C5 (docs/SPEC.md section 7.4).
 */
final class Robotics
{
    public function __construct(private readonly SapAccountFinancials $financials) {}

    /**
     * What the C-stage gates need. The advance is read from SAP only when asked (moving to C5).
     *
     * @return array<string, mixed>
     */
    public function facts(Opportunity $o, bool $withAdvance = false): array
    {
        $o->loadMissing('robotic.leader', 'account');
        $r = $o->robotic;
        $facts = [
            'country' => $r?->country,
            'city' => $r?->city,
            'cityType' => $r?->city_type,
            'hotspot' => $r?->hotspot,
            'leader' => $r?->leader?->name,
            'accountType' => $o->account?->classification,
            'surgeonDiscussion' => $r?->surgeon_discussion_on !== null,
            'user' => $r?->user_name,
            'influencer' => $r?->influencer,
            'gatekeeper' => $r?->gatekeeper,
            'decisionMaker' => $r?->decision_maker,
            'competition' => count($r?->competition ?? []),
            'riskAppetite' => $r?->risk_appetite,
            'financialCapability' => $r?->financial_capability,
            'conviction' => $r?->conviction_on !== null && $r->conviction_kind !== null,
            'doi' => $r?->doi,
            'convictionConfirmed' => $r?->conviction_confirmed_at !== null,
            'negoSurgeon' => $r?->nego_surgeon_on !== null,
            'negoPurchase' => $r?->nego_purchase_on !== null,
            'negoFinance' => $r?->nego_finance_on !== null,
            'probability' => $r?->probability,
            'purchaseMonth' => $r?->purchase_month,
            'dqIssued' => QuoteVersion::where('opportunity_id', $o->id)->where('category', 'DQ')
                ->whereIn('status', [QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED, QuoteWorkflow::SUPERSEDED])->exists(),
            'advance' => false,
            'advanceProblem' => null,
        ];

        if ($withAdvance) {
            $facts = [...$facts, ...$this->advance($o)];
        }

        return $facts;
    }

    /**
     * The 10% advance against the customer PO, from SAP (section 13, step 1).
     *
     * @return array{advance: bool, advanceProblem: string|null, receipts: list<array<string, mixed>>}
     */
    public function advance(Opportunity $o): array
    {
        $po = app(Orders::class)->live($o);
        if ($po === null || $o->account?->sap_card_code === null) {
            return ['advance' => false, 'advanceProblem' => null, 'receipts' => []];
        }
        $po->loadMissing('proforma');
        $since = ($po->proforma->issued_at ?? $po->po_date)->toDateString();
        try {
            $read = $this->financials->advancesSince($o->account->sap_card_code, $since);
        } catch (Throwable) {
            return ['advance' => false, 'advanceProblem' => 'Advance received in SAP (SAP could not be read just now)', 'receipts' => []];
        }
        $problem = RoboticGate::advanceProblem((float) $po->po_value, $read['total'], (float) config('crm.robotic_advance_percent'));

        return ['advance' => $problem === null, 'advanceProblem' => $problem, 'receipts' => $read['receipts']];
    }

    /**
     * The robotic fields at creation (C1).
     *
     * @param  array<string, mixed>  $data
     */
    public function start(Opportunity $o, array $data): void
    {
        $o->robotic()->create([
            'country' => $data['country'] ?? 'India',
            'city' => $data['city'] ?? $o->account->city,
            'city_type' => $data['city_type'] ?? null,
            'hotspot' => $data['hotspot'] ?? null,
            'leader_id' => $data['leader_id'] ?? null,
            'probability' => RoboticGate::defaultProbability(Stage::C1),
        ]);
    }

    /**
     * Save the robotic tab. Only the owning Sales Exec (or their manager) confirms the conviction (C3).
     *
     * @param  array<string, mixed>  $data
     */
    public function save(User $by, Opportunity $o, array $data): void
    {
        DB::transaction(function () use ($by, $o, $data) {
            $r = $o->robotic ?? new OpportunityRobotic(['city' => $o->account->city]);
            $confirm = (bool) ($data['conviction_confirmed'] ?? false);
            unset($data['conviction_confirmed']);
            $r->fill($data);
            if ($confirm && $r->conviction_confirmed_at === null) {
                $r->conviction_confirmed_by = $by->id;
                $r->conviction_confirmed_at = now();
            } elseif (! $confirm) {
                $r->conviction_confirmed_by = null;
                $r->conviction_confirmed_at = null;
            }
            $o->robotic()->save($r);
            $o->history()->create(['kind' => 'robotic', 'details' => ['fields' => array_keys(array_filter($data, fn ($v) => $v !== null))], 'by_user_id' => $by->id]);
        });
    }

    /**
     * After a stage move: the probability follows the stage's default [D9] unless the Exec set another.
     */
    public function moved(Opportunity $o, Stage $from, Stage $to): void
    {
        // won: the site's Toumai programme opens at R1 (section 23.5, G1)
        if ($to === Stage::C5) {
            app(Toumai::class)->open($o);
        }
        $r = $o->robotic;
        if ($r === null || ! $to->isRobotic()) {
            return;
        }
        if ($r->probability === null || ($from->isRobotic() && $r->probability === RoboticGate::defaultProbability($from))) {
            $r->update(['probability' => RoboticGate::defaultProbability($to)]);
        }
    }
}
