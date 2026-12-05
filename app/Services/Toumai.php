<?php

namespace App\Services;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Toumai\ToumaiRules;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\ToumaiInstrument;
use App\Models\ToumaiProgramme;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Toumai programme after a robotic sale (docs/SPEC.md section 23.5).
 */
final class Toumai
{
    /**
     * A robotic deal reached C5: its site's programme opens at R1 (once).
     */
    public function open(Opportunity $o): ToumaiProgramme
    {
        return ToumaiProgramme::firstOrCreate(['opportunity_id' => $o->id], [
            'company' => $o->company,
            'account_id' => $o->account_id,
            'owner_id' => $o->owner_id,
            'step' => 'R1',
        ]);
    }

    /**
     * Who works on a programme: its Exec, their RM, the NSM, Sales Support, and the engineer assigned.
     */
    public function mayWork(User $user, ToumaiProgramme $p): bool
    {
        // the sales team and the assigned engineer work a programme; other national roles only read it
        if (! in_array($user->role, [Role::Exec, Role::Rm, Role::Nsm, Role::Support, Role::ClinicalApps], true)) {
            return false;
        }

        return $p->cae_id === $user->id || $user->role === Role::Support || ($user->role !== Role::ClinicalApps && $user->dataScope()->allowsOwner($p->owner_id));
    }

    public function assignCae(User $by, ToumaiProgramme $p, int $caeId): void
    {
        abort_unless($this->mayWork($by, $p) && $by->role !== Role::ClinicalApps, 403, 'The Sales Exec, the RM or the NSM assigns the engineer.');
        if (! User::whereKey($caeId)->where('company', $by->company)->where('role', Role::ClinicalApps->value)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['cae_id' => 'Choose a Clinical Apps engineer.']);
        }
        $p->update(['cae_id' => $caeId]);
    }

    /**
     * @param  array{survey?: array<string, string>, first_case_on?: string|null, surgeons_trained?: int, theatre_trained?: int, committed_cases?: int|null}  $data
     */
    public function saveSite(User $by, ToumaiProgramme $p, array $data): void
    {
        abort_unless($this->mayWork($by, $p), 403);
        $p->update($data);
    }

    /**
     * Mark the current step done; the next one starts. Every step's rule is checked.
     */
    public function completeStep(User $by, ToumaiProgramme $p, ?string $note): void
    {
        abort_unless($this->mayWork($by, $p), 403);
        $missing = ToumaiRules::missing($p->step, $this->facts($p));
        if ($missing !== []) {
            throw ValidationException::withMessages(['step' => 'Missing for '.ToumaiRules::label($p->step).': '.implode('; ', $missing).'.']);
        }
        DB::transaction(function () use ($by, $p, $note) {
            $p->steps()->create(['step' => $p->step, 'done_on' => now()->toDateString(), 'note' => $note, 'by_user_id' => $by->id]);
            $next = ToumaiRules::next($p->step);
            $p->update(['step' => $next, 'live_on' => $next === ToumaiRules::LIVE ? now()->toDateString() : null]);
        });
    }

    public function addInstrument(User $by, ToumaiProgramme $p, string $name, ?string $serial, int $maxUses): void
    {
        abort_unless($this->mayWork($by, $p), 403);
        $p->instruments()->create(['name' => trim($name), 'serial' => $serial, 'max_uses' => $maxUses]);
    }

    /**
     * Log a case done, with the instruments it used (one use each).
     *
     * @param  list<int>  $instrumentIds
     */
    public function logCase(User $by, ToumaiProgramme $p, string $doneOn, string $surgeon, string $procedure, ?string $remarks, array $instrumentIds): void
    {
        abort_unless($this->mayWork($by, $p), 403);
        DB::transaction(function () use ($by, $p, $doneOn, $surgeon, $procedure, $remarks, $instrumentIds) {
            $instruments = ToumaiInstrument::where('toumai_programme_id', $p->id)->whereIn('id', $instrumentIds)->lockForUpdate()->withCount('cases')->get();
            if ($instruments->count() !== count(array_unique($instrumentIds))) {
                throw ValidationException::withMessages(['instruments' => 'Choose instruments of this site.']);
            }
            $problem = ToumaiRules::caseProblem($p->step, $doneOn, now()->toDateString(),
                $instruments->map(fn ($i) => ['name' => $i->name, 'usable' => ToumaiRules::instrument($i->max_uses, $i->cases_count)['usable']])->all());
            if ($problem !== null) {
                throw ValidationException::withMessages(['done_on' => $problem]);
            }
            $case = $p->cases()->create(['done_on' => $doneOn, 'surgeon' => trim($surgeon), 'procedure' => trim($procedure), 'remarks' => $remarks, 'by_user_id' => $by->id]);
            $case->instruments()->attach($instruments->pluck('id'));
        });
    }

    /**
     * What the step rules need.
     *
     * @return array{survey: array<string, string>, surveyItems: list<string>, firstCaseOn: string|null, surgeonsTrained: int, theatreTrained: int, casesDone: int}
     */
    public function facts(ToumaiProgramme $p): array
    {
        $items = collect(Lookup::options(LookupList::ToumaiSurveyItem));

        return [
            // by label, so the missing items read as the survey does
            'survey' => collect($p->survey ?? [])->mapWithKeys(fn ($v, $code) => [$items->firstWhere('code', $code)['label'] ?? $code => $v])->all(),
            'surveyItems' => $items->pluck('label')->all(),
            'firstCaseOn' => $p->first_case_on?->toDateString(),
            'surgeonsTrained' => (int) $p->surgeons_trained,
            'theatreTrained' => (int) $p->theatre_trained,
            'casesDone' => $p->cases()->count(),
        ];
    }
}
