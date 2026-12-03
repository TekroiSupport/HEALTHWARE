<?php

namespace App\Reports;

use App\Models\User;
use App\Reports\Catalogue\Activities;
use App\Reports\Catalogue\ApprovalTurnaround;
use App\Reports\Catalogue\BomTracker;
use App\Reports\Catalogue\ColdCalls;
use App\Reports\Catalogue\Demos;
use App\Reports\Catalogue\EventsCalendar;
use App\Reports\Catalogue\LeadFunnel;
use App\Reports\Catalogue\LeadsByEvent;
use App\Reports\Catalogue\LeadsVsOpportunities;
use App\Reports\Catalogue\MspDeviation;
use App\Reports\Catalogue\OpenProformas;
use App\Reports\Catalogue\OpenQuotations;
use App\Reports\Catalogue\ProspectStaging;
use App\Reports\Catalogue\WinLoss;

/**
 * The report catalogue R01 to R27 (docs/SPEC.md section 16): the reports built here, those that
 * live on their own screen, and those still to come.
 */
final class Reports
{
    /** @var list<class-string<Report>> */
    private const BUILT = [
        OpenProformas::class, OpenQuotations::class, MspDeviation::class, ApprovalTurnaround::class, ProspectStaging::class,
        BomTracker::class, LeadFunnel::class, LeadsVsOpportunities::class, LeadsByEvent::class, ColdCalls::class,
        WinLoss::class, Demos::class, EventsCalendar::class, Activities::class,
    ];

    /** Reports with a screen of their own: code => [title, access, group, href]. */
    private const ELSEWHERE = [
        'R01' => ['Target vs achievement', 'ITN', 'Sales', '/targets'],
        'R02' => ['Target by principal', 'ITN', 'Sales', '/targets'],
        'R11' => ['Robotic opportunity report C1 to C5', 'ITN', 'Pipeline', '/opportunities/robotic-report'],
        'R13' => ['Principal order forecast', 'ITN', 'Sales', '/forecast'],
    ];

    /** Not built yet: code => [title, access, group, why]. */
    private const LATER = [
        'R03' => ['Sales by model', 'ITN', 'Sales', 'Comes with the SAP sales reports.'],
        'R04' => ['Revenue with item detail', 'ITN', 'Sales', 'Comes with the SAP sales reports.'],
        'R05' => ['GM by invoiced transactions', 'N', 'Sales', 'Comes with the SAP sales reports.'],
        'R14' => ['Forecast vs actual', 'TN', 'Sales', 'Comes with the SAP sales reports.'],
        'R23' => ['Total travel expenditure', 'ITN', 'Activity', 'Needs the visit log of the field app [D12].'],
        'R24' => ['AR due and ageing', 'ITN', 'Sales', 'Comes with the SAP sales reports.'],
        'R25' => ['Incentive accrued', 'IT', 'Sales', 'Waits for HWPL\'s incentive policy [D13].'],
        'R26' => ['Installations by BP code', 'ITN', 'Service', 'Comes with the SAP sales reports.'],
        'R27' => ['AMC and warranty renewals due', 'ITN', 'Service', 'Comes with the SAP sales reports.'],
    ];

    public static function find(string $code): ?Report
    {
        foreach (self::BUILT as $class) {
            $r = new $class;
            if ($r->code() === strtoupper($code)) {
                return $r;
            }
        }

        return null;
    }

    /**
     * The catalogue as the user sees it: every report they may run, in code order.
     *
     * @return list<array{code: string, title: string, group: string, access: string, href: string|null, note: string|null}>
     */
    public static function catalogue(User $user): array
    {
        $out = [];
        foreach (self::BUILT as $class) {
            $r = new $class;
            if ($r->allows($user)) {
                $out[] = ['code' => $r->code(), 'title' => $r->title(), 'group' => $r->group(), 'access' => $r->access(), 'href' => '/reports/'.$r->code(), 'note' => $r->description()];
            }
        }
        $probe = new class extends Report
        {
            public string $acc = 'ITN';

            public function code(): string
            {
                return '';
            }

            public function title(): string
            {
                return '';
            }

            public function access(): string
            {
                return $this->acc;
            }

            public function group(): string
            {
                return '';
            }

            public function description(): string
            {
                return '';
            }

            public function columns(User $user): array
            {
                return [];
            }

            public function run(User $user, ReportFilters $f): array
            {
                return ['rows' => []];
            }
        };
        foreach ([...array_map(fn ($v) => [...$v, true], self::ELSEWHERE), ...array_map(fn ($v) => [...$v, false], self::LATER)] as $code => [$title, $access, $group, $where, $built]) {
            $probe->acc = $access;
            if ($probe->allows($user)) {
                $out[] = ['code' => $code, 'title' => $title, 'group' => $group, 'access' => $access, 'href' => $built ? $where : null, 'note' => $built ? null : $where];
            }
        }
        usort($out, fn ($a, $b) => strcmp($a['code'], $b['code']));

        return $out;
    }
}
