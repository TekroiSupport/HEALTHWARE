<?php

namespace App\Services;

use App\Ai\AskRouter;
use App\Domain\Activities\ActivityRules;
use App\Domain\Ask\AskIntents;
use App\Domain\Demos\DemoFlow;
use App\Domain\FollowUps\FollowUpRules;
use App\Domain\Quotations\QuoteWorkflow;
use App\Domain\Targets\Period;
use App\Models\Activity;
use App\Models\Demo;
use App\Models\FollowUpDraft;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Reports\ReportFilters;
use App\Reports\Reports;
use App\Reports\SapReport;

/**
 * Ask TEKAI (docs/SPEC.md section 17): the set questions, answered from what the person may see.
 * Every answer is worked out here; the AI, when on, only picks the question.
 */
class AskTekai
{
    public function __construct(private readonly AskRouter $router, private readonly FieldPack $pack) {}

    /**
     * @return array{title: string, lines: list<string>, more: int, link: ?array{label: string, href: string}, examples: list<string>, intent: ?string}
     */
    public function answer(User $user, string $question): array
    {
        $intent = AskIntents::match($question) ?? $this->router->route($question);
        $answer = match ($intent) {
            'follow_ups' => $this->followUps($user),
            'approvals' => $this->approvals($user),
            'below_msp' => $this->belowMsp($user),
            'demos' => $this->demos($user),
            'quotes' => $this->quotes($user),
            'pipeline' => $this->pipeline($user),
            'ar' => $this->receivables($user),
            'revenue' => $this->revenue($user),
            default => AskIntents::help(),
        };

        return [...$answer, 'intent' => $intent];
    }

    private function followUps(User $u): array
    {
        $mine = Activity::where('owner_id', $u->id)->where('status', ActivityRules::PLANNED)->with(['account:id,name', 'doctor:id,name', 'lead:id,contact_name']);
        $overdue = (clone $mine)->where('starts_at', '<', today())->orderBy('starts_at')->limit(50)->get();
        $today = (clone $mine)->whereBetween('starts_at', [today(), today()->endOfDay()])->orderBy('starts_at')->get();
        $drafts = FollowUpDraft::where('owner_id', $u->id)->where('status', FollowUpRules::PENDING)->count();
        // who it is about, unless the subject says so already
        $about = function (Activity $a): ?string {
            $who = $a->doctor?->name ?? $a->lead?->contact_name ?? $a->account?->name;

            return $who !== null && ! str_contains($a->subject, $who) ? $who : null;
        };
        $lines = [
            ...$overdue->map(fn (Activity $a) => 'Overdue '.(int) $a->starts_at->copy()->startOfDay()->diffInDays(today(), true)." d: {$a->subject}".($about($a) ? ' · '.$about($a) : ''))->all(),
            ...$today->map(fn (Activity $a) => "Today {$a->starts_at->format('H:i')}: {$a->subject}".($about($a) ? ' · '.$about($a) : ''))->all(),
        ];
        if ($drafts) {
            array_unshift($lines, $drafts === 1 ? '1 follow-up draft waiting for you' : "{$drafts} follow-up drafts waiting for you");
        }

        return AskIntents::answer('Follow-ups due', array_map(fn ($l) => mb_substr($l, 0, 140), $lines), $drafts ? 'Open follow-ups' : 'Open activities', $drafts ? '/follow-ups' : '/activities', 'Nothing overdue or due today.');
    }

    private function approvals(User $u): array
    {
        $w = $this->pack->waiting($u);
        $lines = array_filter([
            $w['quotes'] ? ($w['quotes'] === 1 ? '1 quotation to approve' : "{$w['quotes']} quotations to approve") : null,
            ...array_map(fn ($p) => "{$p['owner']}: {$p['week']} plan, {$p['visits']} visits".($p['late'] ? ' (after the week began)' : ''), $w['plans']),
        ]);

        return AskIntents::answer('Waiting for your approval', array_values($lines), 'Open approvals', '/approvals', 'Nothing is waiting for you.');
    }

    private function belowMsp(User $u): array
    {
        $rows = QuoteVersion::query()->visibleTo($u)->where('status', QuoteWorkflow::PENDING)->where('lines_below_msp', '>', 0)
            ->with('opportunity.account:id,name')->orderBy('submitted_at')->limit(50)->get()
            ->map(fn (QuoteVersion $v) => "{$v->quote_no} v{$v->version} · {$v->opportunity->account->name} · ".($v->lines_below_msp === 1 ? '1 line' : "{$v->lines_below_msp} lines").' below MSP · '.$v->route_summary)->all();

        return AskIntents::answer('Quotations below MSP, waiting for approval', $rows, 'Open approvals', '/approvals', 'No quotation below MSP is waiting.');
    }

    private function demos(User $u): array
    {
        $since = today()->subDays(60);
        $demos = Demo::whereIn('opportunity_id', Opportunity::query()->visibleTo($u)->select('opportunities.id'))
            ->whereIn('status', [DemoFlow::RETURNED, DemoFlow::FEEDBACK_DONE, DemoFlow::CLOSED])->whereBetween('ends_on', [$since, today()])
            ->with(['account:id,name', 'unit:id,model'])->orderBy('ends_on')->get()
            ->filter(fn (Demo $d) => ! Activity::where('opportunity_id', $d->opportunity_id)->where('status', ActivityRules::COMPLETED)
                ->where('type', '!=', 'DEMO')->where('completed_at', '>', $d->ends_on->copy()->endOfDay())->exists());
        $lines = $demos->map(fn (Demo $d) => ($d->demo_no ?? 'Demo')." · {$d->account->name} · {$d->unit->model} · ended {$d->ends_on->format('j M')}, no follow-up for ".(int) $d->ends_on->diffInDays(today(), true).' days')->values()->all();

        return AskIntents::answer('Demos without follow-up (last 60 days)', $lines, 'Open demos', '/demos', 'Every recent demo has a follow-up logged.');
    }

    private function quotes(User $u): array
    {
        $expiring = QuoteVersion::query()->visibleTo($u)->where('status', QuoteWorkflow::ISSUED)->whereBetween('valid_until', [today(), today()->addDays(14)])
            ->with('opportunity.account:id,name')->orderBy('valid_until')->limit(50)->get()
            ->map(fn (QuoteVersion $v) => "{$v->quote_no} v{$v->version} · {$v->opportunity->account->name} · valid until {$v->valid_until->format('j M')}")->all();
        $pending = QuoteVersion::query()->visibleTo($u)->where('status', QuoteWorkflow::PENDING)->count();
        if ($pending) {
            $expiring[] = $pending === 1 ? '1 quotation waiting for approval' : "{$pending} quotations waiting for approval";
        }

        return AskIntents::answer('Quotations expiring in 14 days', $expiring, 'Open quotations', '/quotations', 'No issued quotation expires in the next 14 days.');
    }

    private function pipeline(User $u): array
    {
        $open = Opportunity::query()->visibleTo($u)->whereIn('stage', ['A', 'B', 'C', 'D', 'C1', 'C2', 'C3', 'C4'])->get(['id', 'stage', 'expected_close_on', 'expected_value']);
        $lines = $open->groupBy(fn ($o) => $o->stage->value)->sortKeys()->map(fn ($g) => $g->first()->stage->label().': '.$g->count())->values()->all();
        $closing = $open->filter(fn ($o) => $o->expected_close_on->isSameMonth(today()))->count();
        $late = $open->filter(fn ($o) => $o->expected_close_on->lt(today()->startOfMonth()))->count();
        if ($open->isNotEmpty()) {
            array_unshift($lines, "{$open->count()} open, worth ".AskIntents::money((float) $open->sum('expected_value')).'; '.$closing.' expected to close this month'.($late ? "; {$late} past their close date" : ''));
        }

        return AskIntents::answer('Your pipeline', $lines, 'Open pipeline', '/opportunities', 'No open opportunities.', 10);
    }

    private function receivables(User $u): array
    {
        $r = Reports::find('R24');
        if ($r === null || ! $r->allows($u)) {
            return AskIntents::answer('AR outstanding', [], null, null, 'Your role does not see receivables.');
        }
        $out = $r->run($u, $this->thisMonth());
        if (in_array(SapReport::SAP_DOWN, $out['notes'] ?? [], true)) {
            return AskIntents::answer('AR outstanding', [], null, null, SapReport::SAP_DOWN);
        }
        $lines = array_map(fn ($row) => "{$row['customer']} · ".AskIntents::money((float) $row['outstanding']).($row['oldest'] ? " · oldest {$row['oldest']} days" : ''), $out['rows']);
        if ($lines !== []) {
            array_unshift($lines, 'Total '.AskIntents::money((float) ($out['totals']['outstanding'] ?? 0)).' across '.(count($out['rows']) === 1 ? '1 customer' : count($out['rows']).' customers').' (SAP, today)');
        }

        return AskIntents::answer('AR outstanding', $lines, 'Open the AR report', '/reports/R24', 'Nothing outstanding for your customers.');
    }

    private function revenue(User $u): array
    {
        $r = Reports::find('R04');
        if ($r === null || ! $r->allows($u)) {
            return AskIntents::answer('Revenue this month', [], null, null, 'Your role does not see revenue.');
        }
        $out = $r->run($u, $this->thisMonth());
        if (in_array(SapReport::SAP_DOWN, $out['notes'] ?? [], true)) {
            return AskIntents::answer('Revenue this month', [], null, null, SapReport::SAP_DOWN);
        }

        return AskIntents::answer('Revenue this month', ['Net revenue '.AskIntents::money((float) ($out['totals']['net'] ?? 0)).' in '.today()->format('F').' so far (SAP invoices less credit notes, before GST)'],
            'Open the revenue report', '/reports/R04', 'No revenue yet this month.');
    }

    private function thisMonth(): ReportFilters
    {
        $period = now()->format('Y-m');
        [$from, $to] = Period::dates($period);

        return new ReportFilters($period, $from, $to);
    }
}
