<?php

namespace App\Services;

use App\Domain\Demos\DemoFlow;
use App\Domain\Identity\Role;
use App\Domain\Identity\Scope;
use App\Domain\Opportunities\Stage;
use App\Domain\Quotations\QuoteWorkflow;
use App\Domain\Targets\Period;
use App\Models\Demo;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Reports\Catalogue\GrossMargin;
use App\Reports\Catalogue\LeadFunnel;
use App\Reports\Catalogue\MspDeviation;
use App\Reports\Catalogue\OpenQuotations;
use App\Reports\Catalogue\ReceivablesAgeing;
use App\Reports\Catalogue\Travel;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Reports\SapReport;

/**
 * The three dashboards on Home (docs/SPEC.md section 16): Sales Exec, RM and NSM, as in the
 * accepted prototype. CRM figures come at once; SAP figures (target achievement, AR, GM) load
 * after the page, so Home never waits for SAP.
 */
final class Dashboards
{
    public function __construct(private readonly Targets $targets) {}

    /**
     * Which dashboard a user gets: exec, rm or nsm; null for roles without one.
     */
    public function kind(User $user): ?string
    {
        if (! $user->role->maySell() || in_array($user->role, [Role::Dealer, Role::ClinicalApps], true)) {
            return null;
        }

        return match ($user->role->scope()) {
            Scope::Own => 'exec',
            Scope::Team => 'rm',
            Scope::National => 'nsm',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function crm(User $user, string $period): array
    {
        $f = $this->filters($period);
        $opps = Opportunity::query()->visibleTo($user);
        $open = (clone $opps)->whereIn('stage', ['A', 'B', 'C', 'D', 'C1', 'C2', 'C3', 'C4'])->with('robotic')->limit(10000)->get(['id', 'stage', 'expected_value', 'pipeline']);
        $stage = fn (array $stages) => array_map(fn (Stage $s) => ['stage' => $s->value, 'label' => $s->label(),
            'count' => $open->filter(fn ($o) => $o->stage === $s)->count(), 'value' => (float) $open->filter(fn ($o) => $o->stage === $s)->sum('expected_value')], $stages);

        $quotes = (new OpenQuotations)->run($user, $f);
        $msp = (new MspDeviation)->run($user, $f);
        $funnel = (new LeadFunnel)->run($user, $f);
        $pending = QuoteVersion::query()->visibleTo($user)->where('status', QuoteWorkflow::PENDING)->count();
        $turnaround = $this->medianHours($user);
        $demos = $this->demoConversion($user);
        $visits = (new Travel)->run($user, $f)['totals'];
        // the value below MSP comes from MSP itself: only for the roles that see it [D3]
        $belowValue = $user->role->seesMsp() ? array_sum(array_map(fn ($r) => ($r['msp'] ?? null) !== null ? max(0, $r['msp'] - $r['net']) * $r['quantity'] : 0, $msp['rows'])) : null;

        return [
            'pipeline' => ['standard' => $stage(Stage::open()), 'robotic' => $stage(Stage::openRobotic()),
                'weighted' => round($open->sum(fn ($o) => $o->weightedValue()), 2)],
            'quotes' => ['rows' => array_slice($quotes['rows'], 0, 6), 'count' => count($quotes['rows']), 'value' => $quotes['totals']['value'] ?? 0.0,
                'gmPercent' => $quotes['totals']['gmPercent'] ?? null],
            'msp' => ['rows' => array_slice($msp['rows'], 0, 5), 'lines' => count($msp['rows']), 'below' => $belowValue === null ? null : round($belowValue, 2)],
            'funnel' => array_slice(array_map(fn ($r) => ['source' => $r['source'], 'total' => $r['total'], 'converted' => $r['CONVERTED'], 'conversion' => $r['conversion']], $funnel['rows']), 0, 6),
            'approvals' => ['pending' => $pending, 'medianHours' => $turnaround],
            'demos' => $demos,
            'visits' => ['planned' => $visits['planned'], 'visited' => $visits['visited'], 'missed' => $visits['missed'], 'unplanned' => $visits['unplanned'],
                'km' => $visits['km'], 'compliance' => Report::share($visits['visited'], $visits['visited'] + $visits['missed'])],
            'openPi' => (float) QuoteVersion::query()->visibleTo($user)->where('category', 'PI')->whereIn('status', [QuoteWorkflow::APPROVED, QuoteWorkflow::ISSUED])
                ->whereIn('opportunity_id', (clone $opps)->whereNotIn('stage', ['E', 'F', 'C5'])->select('opportunities.id'))
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()->toDateString()))->sum('total_net'),
        ];
    }

    /**
     * The SAP side: target achievement with its drill, AR, and GM for the NSM.
     *
     * @return array<string, mixed>
     */
    public function sap(User $user, string $period, string $kind): array
    {
        $people = $this->targets->people($user);
        $board = $this->targets->board($people, $period);
        $managers = User::whereIn('id', $people->pluck('manager_id')->filter()->unique())->pluck('name', 'id');

        $row = fn (string $name, float $t, float $b, float $bl, array $children = []) => ['name' => $name, 'target' => $t, 'booked' => $b, 'billed' => $bl,
            'percent' => Report::share($bl, $t), 'children' => $children];
        $drill = match ($kind) {
            // the Exec: by principal
            'exec' => array_map(fn ($p) => $row($p['principal'], $p['targetValue'], $p['booked'], $p['billed']), $board['rows'][0]['principals'] ?? []),
            // the RM: by Exec, each by principal
            'rm' => array_map(fn ($r) => $row($r['name'], $r['target'], $r['booked'], $r['billed'],
                array_map(fn ($p) => $row($p['principal'], $p['targetValue'], $p['booked'], $p['billed']), $r['principals'])), $board['rows']),
            // the NSM: by RM's team, each by Exec
            default => collect($board['rows'])->groupBy(fn ($r) => $people->firstWhere('id', $r['userId'])?->manager_id ?? 0)
                ->map(fn ($g, $m) => $row(($managers[$m] ?? 'No manager')."'s team", (float) $g->sum('target'), (float) $g->sum('booked'), (float) $g->sum('billed'),
                    $g->map(fn ($r) => $row($r['name'], $r['target'], $r['booked'], $r['billed']))->values()->all()))->sortByDesc('target')->values()->all(),
        };

        $f = $this->filters($period);
        $ar = (new ReceivablesAgeing)->run($user, $this->filters(now()->format('Y-m')));
        $gm = $kind === 'nsm' && $user->role === Role::Nsm ? (new GrossMargin)->run($user, $f) : null;

        return [
            'totals' => $board['totals'],
            'drill' => $drill,
            'sapError' => $board['sapError'],
            'unlinked' => $board['unlinked'],
            'ar' => ['outstanding' => $ar['totals']['outstanding'] ?? 0.0,
                'overdue' => round(($ar['totals']['b1'] ?? 0) + ($ar['totals']['b2'] ?? 0) + ($ar['totals']['b3'] ?? 0) + ($ar['totals']['b4'] ?? 0), 2),
                'error' => in_array(SapReport::SAP_DOWN, $ar['notes'] ?? [], true)],
            'gmPercent' => $gm['totals']['gmPercent'] ?? null,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function periods(): array
    {
        $month = now()->format('Y-m');
        $fy = Period::fiscalYear($month);
        $q = Period::quarterOf($month);

        return [['value' => $month, 'label' => Period::label($month)], ['value' => $q, 'label' => Period::label($q)], ['value' => "FY{$fy}", 'label' => Period::label("FY{$fy}")]];
    }

    private function filters(string $period): ReportFilters
    {
        [$from, $to] = Period::dates($period);

        return new ReportFilters($period, $from, $to);
    }

    /**
     * Median hours from submission to the final decision, over the last 90 days.
     */
    private function medianHours(User $user): ?float
    {
        $hours = QuoteVersion::query()->visibleTo($user)->whereNotNull('submitted_at')->whereNotNull('approved_at')
            ->where('approved_at', '>=', now()->subDays(90))->limit(2000)->get(['submitted_at', 'approved_at'])
            ->map(fn ($v) => $v->submitted_at->diffInMinutes($v->approved_at) / 60)->sort()->values();

        return $hours->isEmpty() ? null : round($hours->median(), 1);
    }

    /**
     * Demos done in the last 90 days and how many of their opportunities ordered.
     *
     * @return array{held: int, ordered: int, rate: float|null}
     */
    private function demoConversion(User $user): array
    {
        $held = Demo::query()->visibleTo($user)->whereIn('status', [DemoFlow::RETURNED, DemoFlow::FEEDBACK_DONE, DemoFlow::CLOSED])
            ->where('ends_on', '>=', now()->subDays(90)->toDateString())->with('opportunity:id,stage')->limit(5000)->get();
        $ordered = $held->filter(fn ($d) => $d->opportunity?->stage->isWon())->count();

        return ['held' => $held->count(), 'ordered' => $ordered, 'rate' => Report::share($ordered, $held->count())];
    }
}
