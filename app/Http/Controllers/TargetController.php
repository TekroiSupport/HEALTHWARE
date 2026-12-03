<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Targets\Period;
use App\Domain\Targets\TargetRules;
use App\Models\Principal;
use App\Models\User;
use App\Services\Targets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Targets and achievement (docs/SPEC.md section 15; reports R01 and R02).
 */
class TargetController extends Controller
{
    public function __construct(private readonly Targets $targets) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $thisMonth = now()->format('Y-m');
        $fy = Period::fiscalYear($thisMonth);
        $period = Period::months((string) $request->query('period')) !== null ? (string) $request->query('period') : $thisMonth;
        $months = Period::months("FY{$fy}");
        $people = $this->targets->people($user);

        return Inertia::render('Targets/Index', [
            'period' => $period,
            'periodLabel' => Period::label($period),
            'periods' => [
                ...array_map(fn ($m) => ['value' => $m, 'label' => Period::label($m)], $months),
                ...array_map(fn ($q) => ['value' => "{$fy}-Q{$q}", 'label' => Period::label("{$fy}-Q{$q}")], [1, 2, 3, 4]),
                ['value' => "FY{$fy}", 'label' => Period::label("FY{$fy}")],
                ['value' => 'FY'.($fy - 1), 'label' => Period::label('FY'.($fy - 1))],
            ],
            'board' => $this->targets->board($people, $period),
            'canSet' => in_array($user->role, [Role::Rm, Role::Nsm], true),
            'canLock' => TargetRules::mayLock($user->role),
            'locked' => count(Period::months($period)) === 1 && $this->targets->locked($user->company, $period),
            'lockable' => count(Period::months($period)) === 1 && $period < $thisMonth,
            'month' => $thisMonth,
        ]);
    }

    public function edit(Request $request, int $user, string $month): Response
    {
        abort_unless(Period::months($month) !== null && count(Period::months($month)) === 1, 404);
        $exec = $this->exec($request, $user);
        $rows = DB::table('targets')->where(['user_id' => $exec->id, 'month' => $month])->get();

        return Inertia::render('Targets/Edit', [
            'exec' => ['id' => $exec->id, 'name' => $exec->name],
            'month' => $month,
            'monthLabel' => Period::label($month),
            'value' => (float) ($rows->whereNull('principal_id')->first()->value ?? 0),
            'principals' => Principal::where('active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($p) => [
                'principal_id' => $p->id, 'name' => $p->name,
                'value' => (float) ($rows->firstWhere('principal_id', $p->id)->value ?? 0),
                'quantity' => $rows->firstWhere('principal_id', $p->id)?->quantity === null ? '' : (float) $rows->firstWhere('principal_id', $p->id)->quantity,
            ]),
            'locked' => $this->targets->locked($exec->company, $month),
            'history' => DB::table('target_events')->where(['user_id' => $exec->id, 'month' => $month])->orderByDesc('id')->limit(30)->get()
                ->map(fn ($e) => [
                    'principal' => $e->principal_id ? Principal::whereKey($e->principal_id)->value('name') : 'Overall',
                    'from' => $e->from_value === null ? null : (float) $e->from_value, 'to' => (float) $e->to_value,
                    'by' => User::whereKey($e->by_user_id)->value('name'), 'at' => date('j M Y, H:i', strtotime($e->created_at)),
                ]),
        ]);
    }

    public function update(Request $request, int $user, string $month): RedirectResponse
    {
        abort_unless(Period::months($month) !== null && count(Period::months($month)) === 1, 404);
        $exec = $this->exec($request, $user);
        $data = $request->validate([
            'value' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'principals' => ['array'],
            'principals.*.principal_id' => ['required', 'integer', 'exists:principals,id'],
            'principals.*.value' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'principals.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'copy_to_year_end' => ['boolean'],
        ], ['value.required' => 'Give the target value for the month (0 for none).']);

        $months = [$month];
        if ($data['copy_to_year_end'] ?? false) {
            $months = array_values(array_filter(Period::months('FY'.Period::fiscalYear($month)), fn ($m) => $m >= $month));
        }
        foreach ($months as $m) {
            $this->targets->set($request->user(), $exec, $m, $data);
        }

        return redirect()->route('targets.index', ['period' => $month])->with('status', count($months) > 1
            ? "Targets saved for {$exec->name}, ".Period::label($month).' to '.Period::label(end($months)).'.'
            : "Targets saved for {$exec->name}, ".Period::label($month).'.');
    }

    public function lock(Request $request): RedirectResponse
    {
        $data = $request->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        if ($data['month'] >= now()->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'Only a month that has ended can be locked.']);
        }
        $this->targets->lock($request->user(), $data['month']);

        return back()->with('status', Period::label($data['month']).' is locked: its targets cannot change.');
    }

    private function exec(Request $request, int $id): User
    {
        $viewer = $request->user();

        return User::where('company', $viewer->company)->where('role', Role::Exec->value)
            ->when(! $viewer->dataScope()->isEverything(), fn ($q) => $q->whereIn('id', $viewer->dataScope()->ownerIds))
            ->findOrFail($id);
    }
}
