<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Reports\PushSchedule;
use App\Domain\Targets\Period;
use App\Models\Cluster;
use App\Models\Principal;
use App\Models\Region;
use App\Models\ReportSubscription;
use App\Models\User;
use App\Reports\Excel;
use App\Reports\Report;
use App\Reports\ReportFilters;
use App\Reports\Reports;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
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
        $user = $request->user();

        return Inertia::render('Reports/Index', [
            'reports' => Reports::catalogue($user),
            'subscriptions' => ReportSubscription::where('user_id', $user->id)->orderBy('code')->get()
                ->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'title' => Reports::find($s->code)?->title(), 'frequency' => PushSchedule::FREQUENCIES[$s->frequency] ?? $s->frequency,
                    'lastSent' => $s->last_sent_at?->format('d M Y')])->values(),
        ]);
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
            'frequencies' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(PushSchedule::FREQUENCIES), PushSchedule::FREQUENCIES),
        ]);
    }

    public function export(Request $request, string $code): BinaryFileResponse
    {
        $report = $this->report($request->user(), $code);
        $path = tempnam(sys_get_temp_dir(), 'rpt');
        $name = Excel::write($report, $request->user(), ReportFilters::fromRequest($request), $path);

        return response()->download($path, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }

    /**
     * Push the report to me daily, weekly or monthly, with the filters chosen now.
     */
    public function subscribe(Request $request, string $code): RedirectResponse
    {
        $user = $request->user();
        $report = $this->report($user, $code);
        $data = $request->validate(['frequency' => ['required', Rule::in(array_keys(PushSchedule::FREQUENCIES))]]);
        $f = ReportFilters::fromRequest($request);
        ReportSubscription::updateOrCreate(['user_id' => $user->id, 'code' => $report->code(), 'frequency' => $data['frequency']],
            ['filters' => array_filter(['region' => $f->regionId, 'cluster' => $f->clusterId, 'principal' => $f->principalId, 'owner' => $f->ownerId])]);

        return back()->with('status', "{$report->code()} will come to you ".lcfirst(PushSchedule::FREQUENCIES[$data['frequency']]).', in the app, as an Excel file.');
    }

    public function unsubscribe(Request $request, int $subscription): RedirectResponse
    {
        ReportSubscription::where('user_id', $request->user()->id)->findOrFail($subscription)->delete();

        return back()->with('status', 'Stopped.');
    }

    public function pushed(Request $request, int $push): BinaryFileResponse
    {
        $p = DB::table('report_pushes')->where('id', $push)->where('user_id', $request->user()->id)->first();
        abort_if($p === null, 404);

        return response()->download(Storage::disk('local')->path($p->file), $p->file_name);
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
