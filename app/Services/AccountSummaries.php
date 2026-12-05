<?php

namespace App\Services;

use App\Ai\AccountSummarizer;
use App\Domain\Accounts\AccountSummary;
use App\Domain\Accounts\IndianState;
use App\Domain\Activities\ActivityRules;
use App\Domain\Demos\DemoFlow;
use App\Domain\Lookups\LookupList;
use App\Domain\Quotations\QuoteWorkflow;
use App\Domain\Tenders\TenderRules;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Demo;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The Account 360 summary (docs/SPEC.md section 17): built from what the viewer may see, written by
 * the AI when it is on, kept a day per account and viewer.
 */
class AccountSummaries
{
    public function __construct(private readonly AccountSummarizer $ai) {}

    /**
     * With no AI: the standard summary, made fresh each time (it costs nothing). With AI on: the one
     * kept for this viewer from the last 24 hours, or, when asked, a new one (each costs a request;
     * the standard one if the AI gives nothing usable). Null: AI on and none kept yet.
     *
     * @return array{lines: list<string>, nextStep: ?string, byAi: bool, at: string, aiAvailable: bool}|null
     */
    public function for(User $viewer, Account $a, bool $refresh = false): ?array
    {
        if ($this->ai->isAi() && ! $refresh) {
            $kept = DB::table('account_summaries')->where('account_id', $a->id)->where('user_id', $viewer->id)->first();

            return $kept && now()->diffInHours($kept->generated_at, true) < 24 ? $this->shown($kept->summary, $kept->next_step, (bool) $kept->by_ai, $kept->generated_at) : null;
        }

        [$facts, $c] = $this->facts($viewer, $a);
        $written = $this->ai->isAi() ? $this->ai->summarise($facts) : null;
        $ai = $written === null ? null : AccountSummary::cleanAi($written['summary'] ?? null, $written['nextStep'] ?? null);
        $summary = $ai['summary'] ?? implode("\n", AccountSummary::standard($facts));
        $next = $ai ? $ai['nextStep'] : AccountSummary::nextStep($c['overdue'], $c['next'] !== null, count($c['open']), $c['quoteValidUntil'], now()->toDateString(), $c['daysQuiet']);

        if ($this->ai->isAi()) {
            DB::table('account_summaries')->updateOrInsert(['account_id' => $a->id, 'user_id' => $viewer->id], [
                'summary' => $summary, 'next_step' => $next, 'by_ai' => $ai !== null, 'facts' => json_encode($facts),
                'generated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $this->shown($summary, $next, $ai !== null, now());
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, mixed>}
     */
    public function facts(User $viewer, Account $a): array
    {
        $a->loadMissing(['cluster.region:id,name', 'owner:id,name', 'departments', 'doctors.consents']);
        $labels = fn (LookupList $l) => Lookup::where('list', $l->value)->pluck('label', 'code');
        $specialty = $labels(LookupList::Specialty);
        $types = $labels(LookupList::ActivityType);
        $outcomes = $labels(LookupList::CallOutcome);

        $opps = Opportunity::query()->visibleTo($viewer)->where('account_id', $a->id)->with('principal:id,name')->get();
        $open = $opps->filter(fn ($o) => $o->stage->isOpen())->sortBy('expected_close_on')->values();
        $quote = QuoteVersion::whereIn('opportunity_id', $opps->pluck('id'))->whereIn('status', [QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED])->latest('id')->first();
        $acts = Activity::where('account_id', $a->id)->where(fn ($q) => $q->whereNull('opportunity_id')->orWhereIn('opportunity_id', $opps->pluck('id')));
        $last = (clone $acts)->where('status', ActivityRules::COMPLETED)->latest('completed_at')->first();
        $next = (clone $acts)->where('status', ActivityRules::PLANNED)->where('starts_at', '>=', today())->orderBy('starts_at')->first();
        $demo = Demo::where('account_id', $a->id)->whereIn('opportunity_id', $opps->pluck('id'))->with('unit:id,model')->latest('starts_on')->first();
        $tenders = Tender::query()->visibleTo($viewer)->where('account_id', $a->id)->whereIn('stage', TenderRules::OPEN)->orderBy('bid_due_on')->get(['id', 'bid_due_on']);
        $consents = $a->doctors->map(fn ($d) => $d->consentNow());
        $primary = $a->doctors->first(fn ($d) => $d->pivot->is_primary);
        $daysQuiet = $last ? (int) $last->completed_at->copy()->startOfDay()->diffInDays(today()) : null;

        $c = [
            'name' => $a->name, 'kind' => $labels(LookupList::AccountClassification)[$a->classification] ?? $a->classification, 'city' => $a->city,
            'state' => IndianState::name($a->state), 'region' => $a->cluster->region->name, 'cluster' => $a->cluster->name, 'owner' => $a->owner?->name,
            'beds' => $a->beds, 'ots' => $a->ots,
            'departments' => $a->departments->map(fn ($d) => $specialty[$d->specialty] ?? $d->specialty)->sort()->values()->all(),
            'doctors' => $a->doctors->count(), 'kols' => $a->doctors->whereNotNull('kol_level')->count(),
            'whatsapp' => $consents->filter(fn ($c) => $c['whatsapp']['granted'])->count(), 'email' => $consents->filter(fn ($c) => $c['email']['granted'])->count(),
            'primary' => $primary ? $primary->name.($primary->pivot->designation ? ", {$primary->pivot->designation}" : '') : null,
            'open' => $open->map(fn ($o) => ['title' => $o->title, 'stage' => $o->stage->label(), 'principal' => $o->principal->name, 'closeOn' => $o->expected_close_on->format('M Y')])->all(),
            'won12' => $opps->filter(fn ($o) => $o->stage->isWon() && $o->closed_at && $o->closed_at->gte(now()->subYear()))->count(),
            'lost12' => $opps->filter(fn ($o) => $o->stage->value === 'E' && $o->closed_at && $o->closed_at->gte(now()->subYear()))->count(),
            'quote' => $quote ? ['no' => $quote->quote_no, 'version' => $quote->version, 'validUntil' => $quote->valid_until?->format('j M Y')] : null,
            'lastContact' => $last ? ['date' => $last->completed_at->format('j M'), 'what' => ($types[$last->type] ?? $last->type).': '.$last->subject.($last->outcome ? ' ('.($outcomes[$last->outcome] ?? $last->outcome).')' : '')] : null,
            'daysQuiet' => $daysQuiet,
            'next' => $next ? ['date' => $next->starts_at->format('j M'), 'what' => ($types[$next->type] ?? $next->type).': '.$next->subject] : null,
            'overdue' => (clone $acts)->where('status', ActivityRules::PLANNED)->where('starts_at', '<', today())->count(),
            'demo' => $demo ? ['no' => $demo->demo_no, 'unit' => $demo->unit->model, 'dates' => $demo->starts_on->format('j M').' – '.$demo->ends_on->format('j M Y'),
                'status' => DemoFlow::label($demo->status), 'score' => $demo->feedback_score === null ? null : (float) $demo->feedback_score] : null,
            'tenders' => $tenders->count(), 'nextBidDue' => $tenders->first()?->bid_due_on?->format('j M Y'),
            'sapCode' => $a->sap_card_code,
        ];

        return [AccountSummary::facts($c), [...$c, 'quoteValidUntil' => $quote?->valid_until?->toDateString()]];
    }

    /**
     * @return array{lines: list<string>, nextStep: ?string, byAi: bool, at: string, aiAvailable: bool}
     */
    private function shown(string $summary, ?string $next, bool $byAi, mixed $at): array
    {
        return ['lines' => $byAi ? [$summary] : explode("\n", $summary), 'nextStep' => $next, 'byAi' => $byAi,
            'at' => Carbon::parse($at)->format('j M, H:i'), 'aiAvailable' => $this->ai->isAi()];
    }
}
