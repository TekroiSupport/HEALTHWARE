<?php

namespace App\Services;

use App\Domain\Identity\Role;
use App\Domain\Targets\Period;
use App\Domain\Targets\TargetRules;
use App\Models\Principal;
use App\Models\User;
use App\Sap\SapCatalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Targets per Sales Exec and month, and achievement read live from SAP (docs/SPEC.md section 15).
 */
final class Targets
{
    public function __construct(private readonly SapCatalog $sap) {}

    /**
     * Sales Execs a user's targets screen covers: themselves, their team, or everyone.
     *
     * @return Collection<int, User>
     */
    public function people(User $viewer): Collection
    {
        $scope = $viewer->dataScope();

        return User::where('company', $viewer->company)->where('active', true)->where('role', Role::Exec->value)
            ->when(! $scope->isEverything(), fn ($q) => $q->whereIn('id', $scope->ownerIds))
            ->orderBy('name')->limit(500)->get(['id', 'name', 'sap_slp_code', 'manager_id']);
    }

    /**
     * Target, booked and billed per Sales Exec and principal for a period.
     *
     * @param  Collection<int, User>  $people
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>, sapError: string|null, unlinked: list<string>}
     */
    public function board(Collection $people, string $period): array
    {
        $months = Period::months($period) ?? [];
        [$from, $to] = Period::dates($period);
        $principals = Principal::orderBy('name')->get(['id', 'name', 'sap_firm_code']);
        $byFirm = $principals->whereNotNull('sap_firm_code')->keyBy('sap_firm_code');

        $targets = DB::table('targets')->whereIn('user_id', $people->pluck('id'))->whereIn('month', $months)->get();

        $sapError = null;
        $actual = [];
        $slps = $people->pluck('sap_slp_code')->filter()->map(fn ($c) => (int) $c)->unique()->values()->all();
        if ($slps !== [] && $this->sap->configured()) {
            try {
                foreach ($this->sap->achievement($slps, $from, $to) as $a) {
                    $pid = $byFirm[$a['firm']]->id ?? 0;   // 0: items of no CRM principal
                    $sign = $a['kind'] === 'credited' ? -1 : 1;
                    $kind = $a['kind'] === 'booked' ? 'booked' : 'billed';
                    $actual[$a['slp']][$pid][$kind]['value'] = ($actual[$a['slp']][$pid][$kind]['value'] ?? 0) + $sign * $a['value'];
                    $actual[$a['slp']][$pid][$kind]['quantity'] = ($actual[$a['slp']][$pid][$kind]['quantity'] ?? 0) + $sign * $a['quantity'];
                }
            } catch (Throwable $e) {
                report($e);
                $sapError = 'SAP could not be read just now: achievement is not shown.';
            }
        } elseif ($slps !== []) {
            $sapError = 'The SAP connection is not set up: achievement is not shown.';
        }

        $rows = [];
        foreach ($people as $p) {
            $mine = $targets->where('user_id', $p->id);
            $a = $p->sap_slp_code ? ($actual[(int) $p->sap_slp_code] ?? []) : [];
            $sum = fn (string $kind, string $what) => array_sum(array_map(fn ($x) => $x[$kind][$what] ?? 0, $a));
            $target = (float) $mine->whereNull('principal_id')->sum('value');

            $byPrincipal = $principals->map(function ($pr) use ($mine, $a) {
                $t = $mine->where('principal_id', $pr->id);

                return [
                    'principalId' => $pr->id, 'principal' => $pr->name,
                    'targetValue' => (float) $t->sum('value'), 'targetQty' => (float) $t->sum('quantity'),
                    'booked' => round($a[$pr->id]['booked']['value'] ?? 0, 2), 'billed' => round($a[$pr->id]['billed']['value'] ?? 0, 2),
                    'billedQty' => $a[$pr->id]['billed']['quantity'] ?? 0,
                ];
            })->filter(fn ($r) => $r['targetValue'] > 0 || $r['booked'] != 0 || $r['billed'] != 0)->values();
            if (isset($a[0])) {
                $byPrincipal->push(['principalId' => null, 'principal' => 'Other', 'targetValue' => 0.0, 'targetQty' => 0.0,
                    'booked' => round($a[0]['booked']['value'] ?? 0, 2), 'billed' => round($a[0]['billed']['value'] ?? 0, 2), 'billedQty' => $a[0]['billed']['quantity'] ?? 0]);
            }

            $billed = round($sum('billed', 'value'), 2);
            $rows[] = [
                'userId' => $p->id, 'name' => $p->name, 'linked' => (bool) $p->sap_slp_code,
                'target' => $target, 'booked' => round($sum('booked', 'value'), 2), 'billed' => $billed,
                'percent' => TargetRules::percent($billed, $target),
                'principals' => $byPrincipal->all(),
            ];
        }

        $target = array_sum(array_column($rows, 'target'));
        $billed = array_sum(array_column($rows, 'billed'));

        return [
            'rows' => $rows,
            'totals' => ['target' => $target, 'booked' => array_sum(array_column($rows, 'booked')), 'billed' => $billed, 'percent' => TargetRules::percent($billed, $target)],
            'sapError' => $sapError,
            'unlinked' => array_values(array_column(array_filter($rows, fn ($r) => ! $r['linked']), 'name')),
        ];
    }

    /**
     * Save a Sales Exec's targets for a month: the overall value and each principal's value and quantity.
     *
     * @param  array{value: float|int|string, principals?: list<array{principal_id: int, value: mixed, quantity?: mixed}>}  $in
     */
    public function set(User $by, User $exec, string $month, array $in): void
    {
        $problem = TargetRules::maySet($by->role, $exec->role === Role::Exec && $by->dataScope()->allowsOwner($exec->id), $this->locked($by->company, $month));
        if ($problem !== null) {
            throw ValidationException::withMessages(['month' => $problem]);
        }

        DB::transaction(function () use ($by, $exec, $month, $in) {
            $this->put($by, $exec, $month, null, (float) $in['value'], null);
            foreach ($in['principals'] ?? [] as $p) {
                $this->put($by, $exec, $month, (int) $p['principal_id'], (float) ($p['value'] ?? 0), isset($p['quantity']) && $p['quantity'] !== '' ? (float) $p['quantity'] : null);
            }
        });
    }

    public function locked(string $company, string $month): bool
    {
        return DB::table('target_locks')->where(['company' => $company, 'month' => $month])->exists();
    }

    public function lock(User $by, string $month): void
    {
        abort_unless(TargetRules::mayLock($by->role), 403);
        if ($this->locked($by->company, $month)) {
            throw ValidationException::withMessages(['month' => 'This month is locked already.']);
        }
        DB::table('target_locks')->insert(['company' => $by->company, 'month' => $month, 'locked_by' => $by->id, 'locked_at' => now()]);
    }

    private function put(User $by, User $exec, string $month, ?int $principalId, float $value, ?float $qty): void
    {
        $key = ['user_id' => $exec->id, 'month' => $month, 'principal_id' => $principalId];
        $old = DB::table('targets')->where($key)->first();
        if ($old !== null && (float) $old->value === $value && ($old->quantity === null ? null : (float) $old->quantity) === $qty) {
            return;
        }
        if ($old === null && $value == 0 && $qty === null) {
            return;
        }
        DB::table('targets')->updateOrInsert($key, ['company' => $exec->company, 'value' => $value, 'quantity' => $qty, 'set_by' => $by->id, 'updated_at' => now(), 'created_at' => $old->created_at ?? now()]);
        DB::table('target_events')->insert([...$key, 'from_value' => $old?->value, 'to_value' => $value, 'from_quantity' => $old?->quantity, 'to_quantity' => $qty, 'by_user_id' => $by->id, 'created_at' => now()]);
    }
}
