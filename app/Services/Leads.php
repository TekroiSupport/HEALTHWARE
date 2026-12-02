<?php

namespace App\Services;

use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Domain\Leads\LeadFlow;
use App\Domain\Leads\LeadStatus;
use App\Models\Doctor;
use App\Models\Lead;
use App\Models\User;
use App\Notifications\LeadAssigned;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creating, assigning and moving leads (docs/SPEC.md section 7.1). Every change
 * writes a lead_history row in the same transaction.
 */
final class Leads
{
    /**
     * Open leads and doctors with the same mobile or email (section 7.1, step 2).
     *
     * @return list<array{kind: string, name: string, detail: string, url: string|null}>
     */
    public function possibleDuplicates(string $company, ?string $mobile, ?string $email, ?int $exceptLeadId = null): array
    {
        $mobile = MobileNumber::normalise($mobile);
        $email = $email === null || trim($email) === '' ? null : mb_strtolower(trim($email));
        if ($mobile === null && $email === null) {
            return [];
        }

        $match = function ($q) use ($mobile, $email) {
            $q->where(function ($q) use ($mobile, $email) {
                if ($mobile !== null) {
                    $q->orWhere('mobile', $mobile);
                }
                if ($email !== null) {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
            });
        };

        $leads = Lead::where('company', $company)
            ->whereNotIn('status', [LeadStatus::Converted->value, LeadStatus::Closed->value])
            ->when($exceptLeadId, fn ($q) => $q->whereKeyNot($exceptLeadId))
            ->tap($match)->with('owner:id,name', 'account:id,name')->limit(10)->get()
            ->map(fn (Lead $l) => [
                'kind' => 'lead',
                'name' => $l->contact_name,
                'detail' => trim(($l->hospital() ?? '').' · '.$l->status->label().' · owner '.($l->owner?->name ?? 'none'), ' ·'),
                'url' => "/leads/{$l->id}",
            ]);

        $doctors = Doctor::where('company', $company)->tap($match)->with('accounts:id,name')->limit(10)->get()
            ->map(fn (Doctor $d) => [
                'kind' => 'doctor',
                'name' => $d->name,
                'detail' => 'doctor record · '.($d->primaryAccount()?->name ?? ''),
                'url' => "/doctors/{$d->id}",
            ]);

        return [...$leads->all(), ...$doctors->all()];
    }

    /**
     * @param  array<string, mixed>  $data  validated lead fields
     */
    public function create(User $by, array $data): Lead
    {
        return DB::transaction(function () use ($by, $data) {
            $status = LeadFlow::startStatus($by->role);

            $lead = Lead::create([
                ...$data,
                'company' => $by->company,
                'status' => $status,
                'owner_id' => $status === LeadStatus::Assigned ? $by->id : null,
                'assigned_at' => $status === LeadStatus::Assigned ? now() : null,
                'created_by' => $by->id,
            ]);

            $lead->history()->create([
                'kind' => 'created',
                'to_status' => $status->value,
                'to_owner_id' => $lead->owner_id,
                'by_user_id' => $by->id,
                'details' => ['source' => $lead->source],
            ]);

            return $lead;
        });
    }

    /**
     * People the user may assign leads to: Sales Execs in their team (RM) or anywhere (NSM).
     *
     * @return Collection<int, User>
     */
    public function assignees(User $by): Collection
    {
        if (! LeadFlow::mayAssign($by->role)) {
            return collect();
        }

        $scope = $by->dataScope();

        return User::where('company', $by->company)
            ->where('role', Role::Exec->value)
            ->where('active', true)
            ->when(! $scope->isEverything(), fn ($q) => $q->whereIn('id', $scope->ownerIds))
            ->with('clusters:id,name')
            ->orderBy('name')
            ->get();
    }

    public function assign(User $by, Lead $lead, User $to, ?string $reason): void
    {
        if (! LeadFlow::mayAssign($by->role)) {
            abort(403, 'Only a Regional Manager or the NSM assigns leads.');
        }
        if (! $this->assignees($by)->contains('id', $to->id)) {
            throw ValidationException::withMessages(['owner_id' => 'Choose a Sales Exec in your team.']);
        }
        if (! $lead->status->isOpen()) {
            throw ValidationException::withMessages(['owner_id' => 'Reopen the lead before assigning it.']);
        }
        $reassigning = $lead->owner_id !== null;
        if ($reassigning && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the lead moves to someone else.']);
        }
        if ($lead->owner_id === $to->id) {
            return;
        }

        DB::transaction(function () use ($by, $lead, $to, $reason) {
            $from = $lead->owner_id;
            $fromStatus = $lead->status;
            $lead->update([
                'owner_id' => $to->id,
                'assigned_at' => now(),
                'status' => $fromStatus === LeadStatus::New ? LeadStatus::Assigned : $fromStatus,
            ]);
            $lead->history()->create([
                'kind' => 'assigned',
                'from_status' => $fromStatus->value,
                'to_status' => $lead->status->value,
                'from_owner_id' => $from,
                'to_owner_id' => $to->id,
                'remarks' => $reason,
                'by_user_id' => $by->id,
            ]);
        });

        $to->notify(new LeadAssigned($lead->fresh(['account']), $by));
    }

    /**
     * @param  array<string, mixed>  $input  communication_type, cold_call_reason, closure_reason, follow_up_on, remarks
     */
    public function move(User $by, Lead $lead, LeadStatus $to, array $input): void
    {
        $problems = LeadFlow::check($lead->status, $to, $by->role, [
            ...$input,
            'today' => now()->toDateString(),
            'profile_complete' => $lead->profileComplete(),
        ]);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        DB::transaction(function () use ($by, $lead, $to, $input) {
            $from = $lead->status;
            $changes = ['status' => $to];

            if ($to === LeadStatus::ColdCall) {
                $changes += ['cold_call_reason' => $input['cold_call_reason'], 'follow_up_on' => $input['follow_up_on']];
            } elseif ($to === LeadStatus::Closed) {
                $changes += ['closure_reason' => $input['closure_reason'], 'follow_up_on' => null];
            } elseif ($to === LeadStatus::Contacted && filled($input['follow_up_on'] ?? null)) {
                $changes += ['follow_up_on' => $input['follow_up_on']];
            } elseif ($to === LeadStatus::Assigned) { // reopened
                $changes = ['status' => $lead->owner_id === null ? LeadStatus::New : LeadStatus::Assigned, 'closure_reason' => null];
                $to = $changes['status'];
            }
            $lead->update($changes);

            if ($to === LeadStatus::Contacted && filled($input['communication_type'] ?? null)) {
                app(Activities::class)->logLeadContact($by, $lead, $input['communication_type'], $input['follow_up_on'] ?? null, $input['remarks'] ?? null);
            }

            $lead->history()->create([
                'kind' => 'status',
                'from_status' => $from->value,
                'to_status' => $to->value,
                'details' => array_filter([
                    'communication_type' => $input['communication_type'] ?? null,
                    'cold_call_reason' => $input['cold_call_reason'] ?? null,
                    'closure_reason' => $input['closure_reason'] ?? null,
                    'follow_up_on' => $input['follow_up_on'] ?? null,
                ]),
                'remarks' => $input['remarks'] ?? null,
                'by_user_id' => $by->id,
            ]);
        });
    }
}
