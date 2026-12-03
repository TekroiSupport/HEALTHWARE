<?php

namespace App\Services;

use App\Domain\Universe\DefaultFitRules;
use App\Domain\Universe\FitScore;
use App\Models\Account;
use App\Models\AccountFitScore;
use App\Models\FitRule;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fit scores of hospitals for each principal (docs/SPEC.md section 23.2). The rule is the pure
 * App\Domain\Universe\FitScore; the scores are stored so the Universe can sort 10,000 hospitals
 * by fit. They are worked out again when a hospital's profile changes, when Admin saves a rule,
 * and every night.
 */
final class FitScores
{
    private const RELATIONS = ['departments:id,account_id,specialty,ots,beds', 'procedures:id,account_id,procedure,per_month', 'installs:id,account_id,category,principal_id'];

    /**
     * Save a new version of a principal's rule and score every hospital again.
     *
     * @param  list<array<string, mixed>>  $factors
     */
    public function saveRule(User $by, Principal $principal, array $factors, int $prospectAt, int $watchAt): FitRule
    {
        $problems = FitScore::ruleProblems($factors, $prospectAt, $watchAt);
        if ($problems !== []) {
            throw ValidationException::withMessages(['factors' => implode(' ', $problems)]);
        }
        $rule = DB::transaction(fn () => FitRule::create([
            'company' => $by->company, 'principal_id' => $principal->id,
            'version' => (int) FitRule::where('principal_id', $principal->id)->lockForUpdate()->max('version') + 1,
            'factors' => array_values($factors), 'prospect_at' => $prospectAt, 'watch_at' => $watchAt,
            'effective_from' => now()->toDateString(), 'created_by' => $by->id,
        ]));
        $this->forPrincipal($principal->id);

        return $rule;
    }

    /** Start a principal from the suggested rule, if there is one and none yet. */
    public function suggest(User $by, Principal $principal): ?FitRule
    {
        $default = DefaultFitRules::for($principal->code, $principal->name);
        if ($default === null || FitRule::where('principal_id', $principal->id)->exists()) {
            return null;
        }

        return $this->saveRule($by, $principal, $default['factors'], $default['prospect_at'], $default['watch_at']);
    }

    /** Score one hospital again for every principal (after its profile changed). */
    public function forAccount(Account $account): void
    {
        $account->load(self::RELATIONS);
        $kol = $this->kolAccounts([$account->id]);
        foreach ($this->rules() as $rule) {
            $this->store($account, $rule, $kol);
        }
    }

    /** Score every hospital again for one principal, or for all. */
    public function forPrincipal(?int $principalId = null): int
    {
        $rules = $this->rules()->when($principalId, fn ($c) => $c->where('principal_id', $principalId));
        if ($rules->isEmpty()) {
            return 0;
        }
        $n = 0;
        Account::query()->with(self::RELATIONS)->chunkById(500, function ($accounts) use ($rules, &$n) {
            $kol = $this->kolAccounts($accounts->pluck('id')->all());
            DB::transaction(function () use ($accounts, $rules, $kol, &$n) {
                foreach ($accounts as $a) {
                    foreach ($rules as $rule) {
                        $this->store($a, $rule, $kol);
                        $n++;
                    }
                }
            });
        });

        return $n;
    }

    /**
     * What the rule looks at for one hospital.
     *
     * @param  array<int, true>  $kolAccounts
     * @return array{specialties: list<string>, procedures: array<string, int>, ots: int|null, beds: int|null, kol: bool, installs: list<array{category: string, competitor: bool}>}
     */
    public static function facts(Account $a, array $kolAccounts): array
    {
        $deptOts = $a->departments->max('ots');
        $deptBeds = $a->departments->sum('beds');

        return [
            'specialties' => $a->departments->pluck('specialty')->unique()->values()->all(),
            'procedures' => $a->procedures->mapWithKeys(fn ($p) => [$p->procedure => (int) $p->per_month])->all(),
            'ots' => $a->ots ?? ($deptOts === null ? null : (int) $deptOts),
            'beds' => $a->beds ?? ($deptBeds > 0 ? (int) $deptBeds : null),
            'kol' => isset($kolAccounts[$a->id]),
            'installs' => $a->installs->map(fn ($i) => ['category' => $i->category, 'competitor' => $i->principal_id === null])->values()->all(),
        ];
    }

    /**
     * @param  array<int, true>  $kol
     */
    private function store(Account $a, FitRule $rule, array $kol): void
    {
        $out = FitScore::score($rule->factors, self::facts($a, $kol));
        AccountFitScore::updateOrCreate(['account_id' => $a->id, 'principal_id' => $rule->principal_id],
            ['fit_rule_id' => $rule->id, 'score' => $out['score'], 'reasons' => $out['reasons']]);
    }

    /**
     * The rules in force: each principal's newest version.
     *
     * @return Collection<int, FitRule>
     */
    private function rules()
    {
        return FitRule::whereIn('id', FitRule::selectRaw('MAX(id)')->groupBy('principal_id'))->get();
    }

    /**
     * Hospitals with a KOL among their doctors.
     *
     * @param  list<int>  $accountIds
     * @return array<int, true>
     */
    private function kolAccounts(array $accountIds): array
    {
        return DB::table('account_doctor')->join('doctors', 'doctors.id', '=', 'account_doctor.doctor_id')
            ->whereIn('account_doctor.account_id', $accountIds)->whereNotNull('doctors.kol_level')
            ->distinct()->pluck('account_doctor.account_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }
}
