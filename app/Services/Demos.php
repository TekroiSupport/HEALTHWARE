<?php

namespace App\Services;

use App\Domain\Demos\DemoAvailability;
use App\Domain\Demos\DemoFlow;
use App\Domain\Identity\Role;
use App\Models\Demo;
use App\Models\DemoEvent;
use App\Models\DemoUnit;
use App\Models\Opportunity;
use App\Models\User;
use App\Notifications\DemoUpdate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Requesting, approving, extending and cancelling demo bookings (docs/SPEC.md section 11).
 *
 * Every change that books dates runs with the unit's row locked, so two requests
 * for the same serial cannot both pass the availability check.
 */
final class Demos
{
    /**
     * @param  array{unit_id: int, starts_on: string, ends_on: string, site: string, reason: string}  $data
     * @param  list<array{item_code: string, description: string, quantity: float|int|string}>  $lines
     */
    public function request(User $by, Opportunity $o, array $data, array $lines): Demo
    {
        $demo = DB::transaction(function () use ($by, $o, $data, $lines) {
            $unit = $this->lockUnit($data['unit_id'], $by);
            if (! $unit->active || $unit->condition !== 'GOOD') {
                throw ValidationException::withMessages(['unit_id' => "{$unit->serial} cannot be booked now: it is ".strtolower($unit->state()['label']).'.']);
            }
            $this->assertFree($unit, ['starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on']], 'starts_on');

            $demo = Demo::create([
                'company' => $o->company,
                'opportunity_id' => $o->id,
                'account_id' => $o->account_id,
                'unit_id' => $unit->id,
                'requested_by' => $by->id,
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'],
                'booked_ends_on' => $data['ends_on'],
                'site' => $data['site'],
                'reason' => $data['reason'],
                'status' => DemoFlow::REQUESTED,
                'waiting_since' => now(),
            ]);
            $demo->update(['demo_no' => 'DM-'.(1000 + $demo->id)]);
            $this->replaceLines($demo, $lines);
            $this->log($demo, $by, 'requested', null);

            return $demo;
        });

        $this->tell($this->withRole($demo->company, Role::DemoApprover), $demo, 'demo requested, waiting for your approval');

        return $demo;
    }

    /**
     * The Demo Approver approves, allocating the Clinical Apps Engineer, and may change the BOM.
     *
     * @param  list<array{item_code: string, description: string, quantity: float|int|string}>|null  $lines
     */
    public function approve(User $by, Demo $demo, int $caeId, ?array $lines, ?string $remarks): Demo
    {
        $this->authorise($by, $demo, 'approve');
        $engineer = $this->engineers($demo->company)->firstWhere('id', $caeId);
        if ($engineer === null) {
            throw ValidationException::withMessages(['cae_id' => 'Choose a Clinical Apps Engineer.']);
        }

        DB::transaction(function () use ($by, $demo, $engineer, $lines, $remarks) {
            $unit = $this->lockUnit($demo->unit_id, $by);
            $demo->refresh();
            $next = $this->nextOrFail($demo, 'approve', $unit->is_ultrasound);
            // dates may have been taken since the request, by a booking approved in between
            $this->assertFree($unit, ['starts_on' => $demo->starts_on->toDateString(), 'ends_on' => $demo->ends_on->toDateString(), 'id' => $demo->id, 'extension' => true], 'status');

            $demo->update(['status' => $next, 'cae_id' => $engineer->id, 'approved_by' => $by->id, 'approved_at' => now(), 'waiting_since' => null, 'escalated_at' => null]);
            if ($lines !== null) {
                $this->replaceLines($demo, $lines);
            }
            $this->log($demo, $by, 'approved', trim("Engineer: {$engineer->name}. ".($lines !== null ? 'BOM changed. ' : '').($remarks ?? '')));
        });

        $demo->load('unit');
        $people = collect([$demo->requester, $engineer])
            ->merge($this->withRole($demo->company, Role::Warehouse))
            ->merge($demo->unit->is_ultrasound ? $this->withRole($demo->company, Role::Regulatory) : []);
        $this->tell($people, $demo, $demo->unit->is_ultrasound ? 'approved, PCPNDT documents needed before dispatch' : 'approved');

        return $demo;
    }

    public function reject(User $by, Demo $demo, string $reason): void
    {
        $this->authorise($by, $demo, 'reject');
        DB::transaction(function () use ($by, $demo, $reason) {
            $demo->update(['status' => $this->nextOrFail($demo, 'reject', false), 'waiting_since' => null, 'escalated_at' => null]);
            $this->log($demo, $by, 'rejected', $reason);
        });
        $this->tell(collect([$demo->requester]), $demo, 'not approved: '.$reason);
    }

    public function cancel(User $by, Demo $demo, string $reason, bool $requesterSide): void
    {
        if (! DemoFlow::mayAct('cancel', $this->roles($by), $requesterSide)) {
            abort(403);
        }
        DB::transaction(function () use ($by, $demo, $reason) {
            $demo->update(['status' => $this->nextOrFail($demo, 'cancel', false), 'extension_to' => null, 'extension_reason' => null, 'waiting_since' => null, 'escalated_at' => null]);
            $this->log($demo, $by, 'cancelled', $reason);
        });
        $people = collect([$demo->requester, $demo->engineer])->merge($demo->approved_at ? $this->withRole($demo->company, Role::Warehouse) : []);
        $this->tell($people->filter(fn ($u) => $u && $u->id !== $by->id), $demo, 'cancelled: '.$reason);
    }

    /**
     * Ask for more days. The Demo Approver decides; until then the dates stay as they are.
     */
    public function requestExtension(User $by, Demo $demo, string $newEnd, string $reason): void
    {
        $problems = DemoFlow::extensionProblems($demo->status, $demo->ends_on->toDateString(), $newEnd, $demo->extension_to !== null);
        if ($problems !== []) {
            throw ValidationException::withMessages(['ends_on' => $problems[0]]);
        }

        DB::transaction(function () use ($by, $demo, $newEnd, $reason) {
            $unit = $this->lockUnit($demo->unit_id, $by);
            $this->assertFree($unit, ['starts_on' => $demo->starts_on->toDateString(), 'ends_on' => $newEnd, 'id' => $demo->id, 'extension' => true], 'ends_on');
            $demo->update(['extension_to' => $newEnd, 'extension_reason' => $reason, 'waiting_since' => now(), 'escalated_at' => null]);
            $this->log($demo, $by, 'extension asked', 'To '.date('j M Y', strtotime($newEnd)).": {$reason}");
        });

        $this->tell($this->withRole($demo->company, Role::DemoApprover), $demo, 'extension to '.date('j M', strtotime($newEnd)).' waiting for your approval');
    }

    public function decideExtension(User $by, Demo $demo, bool $approve, ?string $remarks): void
    {
        $this->authorise($by, $demo, 'decide_extension');
        if ($demo->extension_to === null) {
            throw ValidationException::withMessages(['extension' => 'No extension is waiting.']);
        }
        $newEnd = $demo->extension_to->toDateString();

        DB::transaction(function () use ($by, $demo, $approve, $remarks, $newEnd) {
            $unit = $this->lockUnit($demo->unit_id, $by);
            if ($approve) {
                $this->assertFree($unit, ['starts_on' => $demo->starts_on->toDateString(), 'ends_on' => $newEnd, 'id' => $demo->id, 'extension' => true], 'extension');
            }
            $demo->update([
                'ends_on' => $approve ? $newEnd : $demo->ends_on,
                'extension_to' => null, 'extension_reason' => null, 'waiting_since' => null, 'escalated_at' => null,
            ]);
            $this->log($demo, $by, $approve ? 'extended' : 'extension refused', trim(($approve ? 'To '.date('j M Y', strtotime($newEnd)).'. ' : '').($remarks ?? '')) ?: null);
        });

        $people = collect([$demo->requester, $demo->engineer])->merge($approve ? $this->withRole($demo->company, Role::Warehouse) : []);
        $this->tell($people->filter(), $demo, $approve ? 'extended to '.date('j M', strtotime($newEnd)) : 'extension not approved'.($remarks ? ": {$remarks}" : ''));
    }

    /**
     * Clinical Apps Engineers who can be allocated.
     *
     * @return Collection<int, User>
     */
    public function engineers(string $company): Collection
    {
        return $this->withRole($company, Role::ClinicalApps);
    }

    /**
     * Active users of a company holding a role, as primary role or extra approver role.
     *
     * @return Collection<int, User>
     */
    public function withRole(string $company, Role $role): Collection
    {
        return User::where('company', $company)->where('active', true)
            ->where(fn ($q) => $q->where('role', $role->value)->orWhere('approver_roles', 'like', '%"'.$role->value.'"%'))
            ->orderBy('name')->limit(200)->get()
            ->filter(fn (User $u) => $u->hasRole($role))->values();
    }

    /**
     * @return list<Role>
     */
    public function roles(User $user): array
    {
        return [$user->role, ...array_values(array_filter(array_map(fn ($r) => Role::tryFrom($r), $user->approver_roles ?? [])))];
    }

    private function authorise(User $by, Demo $demo, string $action): void
    {
        abort_unless(DemoFlow::mayAct($action, $this->roles($by), false), 403);
    }

    private function nextOrFail(Demo $demo, string $action, bool $ultrasound): string
    {
        $next = DemoFlow::next($demo->status, $action, $ultrasound);
        if ($next === null) {
            $verb = ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'][$action] ?? $action;
            throw ValidationException::withMessages(['status' => 'A demo that is '.strtolower($demo->statusLabel())." cannot be {$verb}."]);
        }

        return $next;
    }

    private function lockUnit(int $id, User $by): DemoUnit
    {
        return DemoUnit::where('company', $by->company)->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function assertFree(DemoUnit $unit, array $request, string $field): void
    {
        $r = DemoAvailability::check(['ultrasound' => $unit->is_ultrasound, 'serial' => $unit->serial], $request, $unit->bookings(), now()->toDateString());
        if (! $r['ok']) {
            throw ValidationException::withMessages([$field => $r['problems']]);
        }
    }

    /**
     * @param  list<array{item_code: string, description: string, quantity: float|int|string}>  $lines
     */
    private function replaceLines(Demo $demo, array $lines): void
    {
        $demo->lines()->delete();
        foreach ($lines as $l) {
            $demo->lines()->create(['item_code' => $l['item_code'], 'description' => $l['description'], 'quantity' => $l['quantity']]);
        }
    }

    private function log(Demo $demo, User $by, string $action, ?string $remarks): void
    {
        DemoEvent::create(['demo_id' => $demo->id, 'action' => $action, 'to_status' => $demo->status, 'remarks' => $remarks, 'by_user_id' => $by->id]);
    }

    /**
     * @param  iterable<User|null>  $people
     */
    private function tell(iterable $people, Demo $demo, string $what): void
    {
        $to = collect($people)->filter()->unique('id')->values();
        if ($to->isNotEmpty()) {
            Notification::send($to, new DemoUpdate($demo, $what));
        }
    }
}
