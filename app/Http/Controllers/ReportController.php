<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Targets\Period;
use App\Models\Cluster;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Reports\Reports;
use App\Reports\XlsxWriter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Reports (docs/SPEC.md section 16): the catalogue, each report with its filters, and its
 * Excel export and print view (for PDF). Every report runs in the user's own scope.
 */
class ReportController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Reports/Index', ['reports' => Reports::catalogue($request->user())]);
    }

    public function show(Request $request, string $code): Response
    {
        $user = $request->user();
        $report = $this->report($user, $code);
        $f = ReportFilters::fromRequest($request);

        return Inertia::render('Reports/Show', [
            'report' => ['code' => $report->code(), 'title' => $report->title(), 'description' => $report->description(), 'filters' => $report->filters()],
            'columns' => $report->columns($user),
            ...$report->run($user, $f),
            'filters' => $f->toArray(),
            'periodLabel' => $f->label(),
            'options' => $this->options($user),
        ]);
    }

    public function export(Request $request, string $code): BinaryFileResponse
    {
        $user = $request->user();
        $report = $this->report($user, $code);
        $f = ReportFilters::fromRequest($request);
        $columns = $report->columns($user);
        $result = $report->run($user, $f);
        $line = fn (array $row) => array_map(fn ($c) => $this->cell($row[$c['key']] ?? null, $c['type'] ?? 'text'), $columns);

        $path = tempnam(sys_get_temp_dir(), 'rpt');
        XlsxWriter::write($path, $report->code(), array_column($columns, 'label'), [
            ...array_map($line, $result['rows']),
            ...(isset($result['totals']) ? [$line($result['totals'])] : []),
        ]);

        return response()->download($path, "{$report->code()} {$report->title()} {$f->period}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    public function print(Request $request, string $code): View
    {
        $user = $request->user();
        $report = $this->report($user, $code);
        $f = ReportFilters::fromRequest($request);

        return view('reports.print', ['report' => $report, 'columns' => $report->columns($user), 'result' => $report->run($user, $f),
            'periodLabel' => $f->label(), 'filters' => $this->filterText($f), 'user' => $user]);
    }

    private function report(User $user, string $code): Report
    {
        $report = Reports::find($code);
        abort_if($report === null, 404);
        abort_unless($report->allows($user), 403, 'This report is not available for your role.');

        return $report;
    }

    private function cell(mixed $v, string $type): string|int|float|null
    {
        return $v === null ? null : match ($type) {
            'money', 'number', 'percent' => is_numeric($v) ? (float) $v : (string) $v,
            default => (string) $v,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function options(User $user): array
    {
        $fy = Period::fiscalYear(now()->format('Y-m'));
        $months = [];
        for ($d = now()->startOfMonth(), $i = 0; $i < 12; $i++, $d = $d->subMonth()) {
            $months[] = $d->format('Y-m');
        }
        $scope = $user->dataScope();

        return [
            'periods' => [
                ...array_map(fn ($m) => ['value' => $m, 'label' => Period::label($m)], $months),
                ...array_map(fn ($q) => ['value' => "{$fy}-Q{$q}", 'label' => Period::label("{$fy}-Q{$q}")], [1, 2, 3, 4]),
                ['value' => "FY{$fy}", 'label' => Period::label("FY{$fy}")],
                ['value' => 'FY'.($fy - 1), 'label' => Period::label('FY'.($fy - 1))],
            ],
            'regions' => Region::orderBy('name')->get(['id', 'name']),
            'clusters' => Cluster::orderBy('name')->get(['id', 'name', 'region_id']),
            'principals' => Principal::where('company', $user->company)->where('active', true)->orderBy('name')->get(['id', 'name']),
            // the people a user may drill into: their own scope only
            'owners' => User::where('company', $user->company)->where('active', true)
                ->whereIn('role', [Role::Exec->value, Role::Rm->value, Role::Nsm->value, Role::ClinicalApps->value])
                ->when(! $scope->isEverything(), fn ($q) => $q->whereIn('id', $scope->ownerIds))->orderBy('name')->limit(500)->get(['id', 'name']),
        ];
    }

    private function filterText(ReportFilters $f): string
    {
        return implode(' · ', array_filter([
            $f->regionId ? 'Region '.Region::whereKey($f->regionId)->value('name') : null,
            $f->clusterId ? 'Cluster '.Cluster::whereKey($f->clusterId)->value('name') : null,
            $f->principalId ? Principal::whereKey($f->principalId)->value('name') : null,
            $f->ownerId ? User::whereKey($f->ownerId)->value('name') : null,
        ]));
    }
}
