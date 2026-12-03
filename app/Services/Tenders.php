<?php

namespace App\Services;

use App\Domain\Identity\Role;
use App\Domain\Tenders\TenderRules;
use App\Models\Tender;
use App\Models\User;
use App\Notifications\TenderUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tenders from capture to result (docs/SPEC.md section 23.4).
 */
final class Tenders
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function capture(User $by, array $data): Tender
    {
        return Tender::create([...$data, 'company' => $by->company, 'stage' => TenderRules::CAPTURED, 'owner_id' => $data['owner_id'] ?? $by->id, 'created_by' => $by->id]);
    }

    /**
     * The Sales Exec recommends go or no-go; it goes to the RM, or the NSM above the limit.
     *
     * @param  array{eligible: bool, emdCapacity: bool, l1Realistic: bool}  $checklist
     */
    public function recommend(User $by, Tender $t, string $recommendation, string $reason, array $checklist): void
    {
        if (! in_array($t->stage, [TenderRules::CAPTURED, TenderRules::GO_PENDING], true)) {
            throw ValidationException::withMessages(['recommendation' => 'Go / no-go is decided already.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why.']);
        }
        $role = TenderRules::approverRole($t->estimated_value, (float) config('crm.tender_nsm_above'));
        $t->update(['stage' => TenderRules::GO_PENDING, 'recommendation' => $recommendation, 'recommendation_reason' => $reason, 'checklist' => $checklist,
            'recommended_by' => $by->id, 'recommended_at' => now(), 'approver_role' => $role, 'decided_by' => null, 'decided_at' => null, 'decision_remarks' => null]);

        $approvers = $role === 'NSM'
            ? User::where('company', $t->company)->where('role', Role::Nsm)->get()
            : User::whereKey($t->owner->manager_id)->where('role', Role::Rm)->get();
        foreach ($approvers as $u) {
            $u->notify(new TenderUpdate($t->id, ($recommendation === 'GO' ? 'Go' : 'No-go')." recommended: {$t->reference}", "{$t->title} · {$t->account->name} · by {$by->name}"));
        }
    }

    public function mayDecide(User $user, Tender $t): bool
    {
        if ($t->stage !== TenderRules::GO_PENDING || $user->id === $t->recommended_by) {
            return false;
        }

        return $t->approver_role === 'NSM'
            ? $user->role === Role::Nsm
            : $user->role === Role::Nsm || ($user->role === Role::Rm && $user->dataScope()->allowsOwner($t->owner_id));
    }

    /** The approver agrees or not; not agreeing sends it back to Captured with the remarks. */
    public function decide(User $by, Tender $t, bool $agree, ?string $remarks): void
    {
        abort_unless($this->mayDecide($by, $t), 403, 'This go / no-go is not waiting for you.');
        if (! $agree && trim((string) $remarks) === '') {
            throw ValidationException::withMessages(['remarks' => 'Say why, so the Sales Exec knows.']);
        }
        $stage = ! $agree ? TenderRules::CAPTURED : ($t->recommendation === 'GO' ? TenderRules::GO : TenderRules::NO_GO);
        $t->update(['stage' => $stage, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_remarks' => $remarks,
            'closed_on' => $stage === TenderRules::NO_GO ? now()->toDateString() : null]);
        $t->owner->notify(new TenderUpdate($t->id, $agree ? ($stage === TenderRules::GO ? "Go: {$t->reference}" : "No-go confirmed: {$t->reference}") : "Go / no-go sent back: {$t->reference}",
            $t->title.' · by '.$by->name.($remarks ? " · “{$remarks}”" : '')));
    }

    /**
     * @param  array{reason?: string|null, our_price?: float|null, our_rank?: int|null, bids?: list<array{bidder: string, price: float, rank: int}>}  $in
     */
    public function move(User $by, Tender $t, string $to, array $in): void
    {
        DB::transaction(function () use ($t, $to, $in) {
            $t = Tender::whereKey($t->id)->lockForUpdate()->with('clauses')->first();
            if ($t->stage === TenderRules::FINANCIAL && array_key_exists('our_rank', $in)) {
                $t->fill(['our_price' => $in['our_price'], 'our_rank' => $in['our_rank']]);
            }
            $problems = TenderRules::moveProblems($to, [
                'stage' => $t->stage, 'bid_due_on' => $t->bid_due_on?->toDateString(), 'emd_status' => $t->emd_status,
                'pending_clauses' => $t->clauses->where('status', TenderRules::PENDING)->count(), 'clauses' => $t->clauses->count(),
                'our_rank' => $t->our_rank, 'our_price' => $t->our_price, 'reason' => $in['reason'] ?? null,
            ]);
            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }
            if ($t->stage === TenderRules::FINANCIAL) {
                $t->bids()->delete();
                foreach ($in['bids'] ?? [] as $b) {
                    $t->bids()->create($b);
                }
            }
            $t->stage = $to;
            if (! TenderRules::isOpen($to)) {
                $t->closed_on = now()->toDateString();
            }
            if (in_array($to, [TenderRules::LOST, TenderRules::CANCELLED], true) || ($to === TenderRules::WON && ($in['reason'] ?? null))) {
                $t->closed_reason = $in['reason'] ?? null;
            }
            $t->save();
        });
    }

    public function emd(User $by, Tender $t, string $to, array $data): void
    {
        if ($to !== $t->emd_status) {
            $problem = TenderRules::emdMoveProblem($t->emd_status, $to);
            if ($problem !== null) {
                throw ValidationException::withMessages(['emd_status' => $problem]);
            }
        }
        if ($to === 'SUBMITTED' && (empty($data['emd_amount']) || empty($data['emd_instrument']))) {
            throw ValidationException::withMessages(['emd_amount' => 'Give the amount and the instrument.']);
        }
        $t->update([...$data, 'emd_status' => $to, 'emd_status_on' => $to !== $t->emd_status ? now()->toDateString() : $t->emd_status_on]);
    }

    /**
     * Key-date reminders due today, sent once each (to the owner; the bid due date also to their manager).
     */
    public function sendReminders(): int
    {
        $sent = 0;
        $days = array_map('intval', (array) config('crm.tender_reminder_days'));
        Tender::whereIn('stage', TenderRules::OPEN)->with(['owner.manager', 'account:id,name'])->chunkById(200, function ($tenders) use (&$sent, $days) {
            foreach ($tenders as $t) {
                $dates = array_map(fn ($f) => $t->{$f}?->toDateString(), array_combine(array_keys(TenderRules::DATES), array_keys(TenderRules::DATES)));
                $due = TenderRules::remindersDue($dates, now()->toDateString(), $days, $t->reminders_sent ?? []);
                if ($due === []) {
                    continue;
                }
                foreach ($due as $r) {
                    $when = $r['days'] === 0 ? 'today' : ($r['days'] === 1 ? 'tomorrow' : "in {$r['days']} days");
                    $n = new TenderUpdate($t->id, TenderRules::DATES[$r['field']]." {$when}: {$t->reference}", "{$t->title} · {$t->account->name} · ".$t->{$r['field']}->format('D j M'), true);
                    $t->owner->notify($n);
                    if ($r['field'] === 'bid_due_on' && $t->owner->manager) {
                        $t->owner->manager->notify($n);
                    }
                    $sent++;
                }
                $t->update(['reminders_sent' => [...($t->reminders_sent ?? []), ...array_column($due, 'key')]]);
            }
        });

        return $sent;
    }
}
