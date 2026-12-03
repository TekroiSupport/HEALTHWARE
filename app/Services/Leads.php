<?php

namespace App\Services;

use App\Domain\Accounts\DuplicateCheck;
use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Domain\Leads\LeadFlow;
use App\Domain\Leads\LeadStatus;
use App\Domain\Leads\LeadTransfer as LeadTransferRule;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\Lead;
use App\Models\LeadTransfer;
use App\Models\Region;
use App\Models\SapPartner;
use App\Models\User;
use App\Notifications\Escalation;
use App\Notifications\LeadAssigned;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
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

        // SAP customers and leads with the same mobile or email (section 7.1, step 2)
        $last10 = $mobile === null ? null : substr($mobile, -10);
        $sap = SapPartner::where('company', $company)
            ->where(function ($q) use ($last10, $email) {
                if ($last10 !== null) {
                    $q->orWhere('cellular', 'like', '%'.$last10)->orWhere('phone1', 'like', '%'.$last10)->orWhere('phone2', 'like', '%'.$last10);
                }
                if ($email !== null) {
                    $q->orWhereRaw('LOWER(email) = ?', [$email]);
                }
            })->limit(10)->get()
            ->map(fn (SapPartner $p) => [
                'kind' => 'sap',
                'name' => $p->name,
                'detail' => "{$p->card_code} · {$p->typeLabel()} in SAP".($p->city ? " · {$p->city}" : ''),
                'url' => null,
            ]);

        return [...$leads->all(), ...$doctors->all(), ...$sap->all()];
    }

    /**
     * Accounts with the same hospital name in the same city (section 7.1, step 2).
     *
     * @return list<array{kind: string, name: string, detail: string, url: string, accountId: int, exact: bool}>
     */
    public function hospitalMatches(string $company, ?string $hospital, string $city): array
    {
        if ($hospital === null || trim($hospital) === '') {
            return [];
        }
        $new = ['name' => $hospital, 'city' => $city];

        $accounts = Account::where('company', $company)->whereRaw('LOWER(city) = ?', [mb_strtolower(trim($city))])->limit(500)->get(['id', 'name', 'city']);
        $matches = DuplicateCheck::matches($new, $accounts->map(fn (Account $a) => ['id' => $a->id, 'name' => $a->name, 'city' => $a->city]));

        return array_map(fn ($m) => [
            'kind' => 'account',
            'name' => $accounts->firstWhere('id', $m['id'])->name,
            'detail' => 'account · '.implode(', ', $m['reasons']).' · choose it as the hospital instead of typing the name',
            'url' => "/accounts/{$m['id']}",
            'accountId' => (int) $m['id'],
            'exact' => in_array('Same name in the same city', $m['reasons'], true),
        ], $matches);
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

    /**
     * The RM of the lead's region asks to send it to another region (section 7.2).
     */
    public function requestTransfer(User $by, Lead $lead, Region $to, string $reason): LeadTransfer
    {
        $myRegions = $by->regions()->pluck('regions.id')->all();
        $leadRegion = $lead->cluster?->region_id;
        $inMine = ($leadRegion !== null && in_array($leadRegion, $myRegions, true)) || ($lead->owner_id !== null && $by->dataScope()->allowsOwner($lead->owner_id));
        $pending = LeadTransfer::where('lead_id', $lead->id)->where('status', LeadTransferRule::PENDING)->exists();
        $problem = LeadTransferRule::mayRequest($by->role, $inMine, in_array($to->id, $myRegions, true), $lead->status->isOpen(), $pending);
        if ($problem !== null) {
            throw ValidationException::withMessages(['to_region_id' => $problem]);
        }

        $t = DB::transaction(function () use ($by, $lead, $to, $reason) {
            $t = LeadTransfer::create(['lead_id' => $lead->id, 'to_region_id' => $to->id, 'requested_by' => $by->id, 'reason' => mb_substr($reason, 0, 250)]);
            $lead->history()->create(['kind' => 'transfer', 'remarks' => "Asked to send to {$to->name}: {$reason}", 'by_user_id' => $by->id]);

            return $t;
        });

        Notification::send($this->rmsOf($to), new Escalation(
            "Lead from another region: {$lead->contact_name}",
            "{$by->name} asks to send it to {$to->name}: {$reason}",
            '/leads?queue=transfers',
        ));

        return $t;
    }

    /**
     * The RM of the receiving region approves, giving it to one of their Sales Execs, or refuses.
     */
    public function decideTransfer(User $by, LeadTransfer $t, bool $approve, ?User $to, ?string $remarks): void
    {
        $myRegions = $by->regions()->pluck('regions.id')->all();
        $problem = LeadTransferRule::mayDecide($by->role, in_array($t->to_region_id, $myRegions, true), $t->status);
        if ($problem !== null) {
            abort(403, $problem);
        }
        if (! $approve && trim((string) $remarks) === '') {
            throw ValidationException::withMessages(['remarks' => 'Say why the lead is not taken.']);
        }
        if ($approve && ($to === null || ! $this->assignees($by)->contains('id', $to->id))) {
            throw ValidationException::withMessages(['owner_id' => 'Choose a Sales Exec in your team.']);
        }

        DB::transaction(function () use ($by, $t, $approve, $to, $remarks) {
            $t->update(['status' => $approve ? LeadTransferRule::APPROVED : LeadTransferRule::REJECTED, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_remarks' => $remarks]);
            $lead = $t->lead;
            if ($approve) {
                $from = $lead->owner_id;
                $fromStatus = $lead->status;
                $lead->update(['owner_id' => $to->id, 'assigned_at' => now(), 'status' => $fromStatus === LeadStatus::New ? LeadStatus::Assigned : $fromStatus, 'escalated_at' => null]);
                $lead->history()->create([
                    'kind' => 'assigned', 'from_status' => $fromStatus->value, 'to_status' => $lead->status->value,
                    'from_owner_id' => $from, 'to_owner_id' => $to->id,
                    'remarks' => "Taken from another region: {$t->reason}", 'by_user_id' => $by->id,
                ]);
            } else {
                $lead->history()->create(['kind' => 'transfer', 'remarks' => "Not taken by {$t->toRegion->name}: {$remarks}", 'by_user_id' => $by->id]);
            }
        });

        if ($approve) {
            $to->notify(new LeadAssigned($t->lead->fresh(['account']), $by));
        }
        if ($t->requester !== null) {
            $t->requester->notify(new Escalation(
                ($approve ? 'Lead taken: ' : 'Lead not taken: ').$t->lead->contact_name,
                $approve ? "{$by->name} gave it to {$to->name}." : "{$by->name}: {$remarks}",
                "/leads/{$t->lead_id}",
            ));
        }
    }

    /**
     * Sales Ops routes a lead whose PIN or city was in no cluster (section 7.2).
     */
    public function route(User $by, Lead $lead, Cluster $cluster): void
    {
        DB::transaction(function () use ($by, $lead, $cluster) {
            $lead->update(['cluster_id' => $cluster->id]);
            $lead->history()->create(['kind' => 'routed', 'remarks' => "Routed to {$cluster->region->name} · {$cluster->name}", 'by_user_id' => $by->id]);
        });
    }

    /**
     * @return Collection<int, User>
     */
    private function rmsOf(Region $region): Collection
    {
        return User::where('role', Role::Rm->value)->where('active', true)
            ->whereHas('regions', fn ($q) => $q->where('regions.id', $region->id))->get();
    }
}
