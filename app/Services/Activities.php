<?php

namespace App\Services;

use App\Domain\Activities\ActivityRules;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\Opportunity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Planning, completing, rescheduling and cancelling activities (docs/SPEC.md section 14).
 */
final class Activities
{
    /**
     * @param  array<string, mixed>  $data  type, subject, starts_at, duration_minutes, lead_id, opportunity_id, account_id, doctor_id, remarks
     */
    public function plan(User $by, array $data, ?User $owner = null): Activity
    {
        $data = $this->fillLinks($data);
        $problems = ActivityRules::planProblems([
            'type' => $data['type'] ?? null,
            'starts_at' => $data['starts_at'] ?? null,
            'links' => count(array_filter([$data['lead_id'] ?? null, $data['opportunity_id'] ?? null, $data['account_id'] ?? null, $data['doctor_id'] ?? null])),
        ]);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        return Activity::create([
            ...$data,
            'company' => $by->company,
            'status' => ActivityRules::PLANNED,
            'owner_id' => ($owner ?? $by)->id,
            'created_by' => $by->id,
        ]);
    }

    /**
     * Mark done. A next action other than None plans the follow-up as a new activity.
     * $today is the day it was done: today, or the day it was logged on the phone offline.
     *
     * @param  array<string, mixed>  $in  outcome, next_action, follow_up_on, remarks
     */
    public function complete(User $by, Activity $a, array $in, ?string $today = null): ?Activity
    {
        $problems = ActivityRules::completeProblems($a->status, $a->type, [...$in, 'today' => $today ?? now()->toDateString()]);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        return DB::transaction(function () use ($by, $a, $in) {
            $followUp = null;
            if ($in['next_action'] !== ActivityRules::NO_NEXT_ACTION) {
                $followUp = $this->plan($by, [
                    'type' => $this->typeForNextAction($in['next_action']),
                    'subject' => 'Follow-up: '.$a->subject,
                    'starts_at' => $in['follow_up_on'].' 10:00:00',
                    'lead_id' => $a->lead_id,
                    'opportunity_id' => $a->opportunity_id,
                    'account_id' => $a->account_id,
                    'doctor_id' => $a->doctor_id,
                ], $a->owner);
            }

            $a->update([
                'status' => ActivityRules::COMPLETED,
                'completed_at' => now(),
                'outcome' => $in['outcome'],
                'next_action' => $in['next_action'],
                'follow_up_on' => $in['follow_up_on'] ?? null,
                'follow_up_activity_id' => $followUp?->id,
                'remarks' => trim(($a->remarks ? $a->remarks."\n" : '').($in['remarks'] ?? '')) ?: null,
            ]);

            return $followUp;
        });
    }

    public function reschedule(User $by, Activity $a, string $startsAt, ?string $reason): Activity
    {
        if ($a->status !== ActivityRules::PLANNED) {
            throw ValidationException::withMessages(['starts_at' => 'Only a planned activity can be rescheduled.']);
        }
        if ($startsAt <= now()->format('Y-m-d H:i')) {
            throw ValidationException::withMessages(['starts_at' => 'Choose a time in the future.']);
        }

        return DB::transaction(function () use ($by, $a, $startsAt, $reason) {
            $new = $this->plan($by, [
                ...$a->only(['type', 'subject', 'duration_minutes', 'lead_id', 'opportunity_id', 'account_id', 'doctor_id', 'remarks']),
                'starts_at' => $startsAt,
            ], $a->owner);
            $a->update([
                'status' => ActivityRules::RESCHEDULED,
                'rescheduled_to_id' => $new->id,
                'remarks' => trim(($a->remarks ? $a->remarks."\n" : '').'Rescheduled'.($reason ? ": {$reason}" : '')),
            ]);

            return $new;
        });
    }

    public function cancel(User $by, Activity $a, string $reason): void
    {
        if ($a->status !== ActivityRules::PLANNED) {
            throw ValidationException::withMessages(['reason' => 'Only a planned activity can be cancelled.']);
        }
        $a->update(['status' => ActivityRules::CANCELLED, 'remarks' => trim(($a->remarks ? $a->remarks."\n" : '')."Cancelled: {$reason}")]);
    }

    /**
     * A lead marked Contacted logs the contact as a completed activity, and its
     * follow-up date as a planned one (section 7.1, steps 2 and 6).
     */
    public function logLeadContact(User $by, Lead $lead, string $communication, ?string $followUpOn, ?string $remarks): void
    {
        $done = $this->plan($by, [
            'type' => ActivityRules::typeForCommunication($communication),
            'subject' => "First contact with {$lead->contact_name}",
            'starts_at' => now()->format('Y-m-d H:i:s'),
            'lead_id' => $lead->id,
            'account_id' => $lead->account_id,
            'remarks' => $remarks,
        ], $lead->owner ?? $by);

        $followUp = null;
        if ($followUpOn !== null) {
            $followUp = $this->plan($by, [
                'type' => 'FOLLOW_UP',
                'subject' => "Follow up with {$lead->contact_name}",
                'starts_at' => $followUpOn.' 10:00:00',
                'lead_id' => $lead->id,
                'account_id' => $lead->account_id,
            ], $lead->owner ?? $by);
        }

        $done->update([
            'status' => ActivityRules::COMPLETED,
            'completed_at' => now(),
            'outcome' => null, // logged from the lead page: how it went is in the remarks
            'next_action' => $followUp ? 'CALL' : ActivityRules::NO_NEXT_ACTION,
            'follow_up_on' => $followUpOn,
            'follow_up_activity_id' => $followUp?->id,
        ]);
    }

    /**
     * Links implied by others: an opportunity brings its account; a lead its account.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fillLinks(array $data): array
    {
        if (empty($data['account_id']) && ! empty($data['opportunity_id'])) {
            $data['account_id'] = Opportunity::whereKey($data['opportunity_id'])->value('account_id');
        }
        if (empty($data['account_id']) && ! empty($data['lead_id'])) {
            $data['account_id'] = Lead::whereKey($data['lead_id'])->value('account_id');
        }

        return $data;
    }

    private function typeForNextAction(string $next): string
    {
        return match ($next) {
            'CALL' => 'CALL',
            'VISIT' => 'SITE_VISIT',
            'DEMO' => 'DEMO',
            default => 'FOLLOW_UP',
        };
    }
}
