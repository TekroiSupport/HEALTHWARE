<?php

namespace App\Services;

use App\Domain\Identity\Hierarchy;
use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Domain\Identity\UserRules;
use App\Models\Cluster;
use App\Models\Region;
use App\Models\SapPartner;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Users and their territory, kept by Admin (docs/SPEC.md sections 3.3 and 23.8). Every change is
 * audited. The same rules as `crm:create-user` and `crm:assign-territory`.
 */
final class AdminUsers
{
    public function __construct(private readonly Audit $audit) {}

    /**
     * @param  array<string, mixed>  $data  name, email, mobile, role, manager_id, sap_slp_code, dealer_card_code, regions, clusters
     * @return array{user: User, password: string}
     */
    public function create(User $by, array $data): array
    {
        $role = Role::from($data['role']);
        $this->check($by, null, $role, $data);
        $password = Str::password(16);

        $user = DB::transaction(function () use ($by, $data, $role, $password) {
            $u = User::create([
                'name' => $data['name'], 'email' => $data['email'], 'password' => $password, 'role' => $role,
                'manager_id' => $data['manager_id'] ?? null, 'mobile' => MobileNumber::normalise($data['mobile']),
                'sap_slp_code' => $data['sap_slp_code'] ?? null, 'dealer_card_code' => $role === Role::Dealer ? $data['dealer_card_code'] : null,
                'company' => $by->company, 'active' => true,
            ]);
            $this->territory($u, $role, $data);
            $this->audit->record($by, 'created', 'User', $u, [], $this->snapshot($u->fresh()));

            return $u;
        });

        return ['user' => $user, 'password' => $password];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $by, User $user, array $data): void
    {
        $role = Role::from($data['role']);
        $this->check($by, $user, $role, $data);
        $active = (bool) ($data['active'] ?? true);
        $reports = User::where('manager_id', $user->id)->where('active', true)->count();
        $problems = UserRules::changeProblems($by->id === $user->id, (bool) $user->active, $active, $user->role, $role, $reports);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        DB::transaction(function () use ($by, $user, $data, $role, $active) {
            $before = $this->snapshot($user);
            $user->update([
                'name' => $data['name'], 'email' => $data['email'], 'role' => $role, 'manager_id' => $data['manager_id'] ?? null,
                'mobile' => MobileNumber::normalise($data['mobile']), 'sap_slp_code' => $data['sap_slp_code'] ?? null,
                'dealer_card_code' => $role === Role::Dealer ? $data['dealer_card_code'] : null, 'active' => $active,
            ]);
            $this->territory($user, $role, $data);
            $this->audit->record($by, $before['active'] && ! $active ? 'switched off' : (! $before['active'] && $active ? 'switched on' : 'changed'), 'User', $user, $before, $this->snapshot($user->fresh()));
            if (! $active) {
                // signed out everywhere at once
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        });
    }

    /** A new temporary password, shown once to Admin; the user is signed out everywhere. */
    public function resetPassword(User $by, User $user): string
    {
        $password = Str::password(16);
        $user->forceFill(['password' => $password])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $this->audit->record($by, 'password reset', 'User', $user, always: true);

        return $password;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function check(User $by, ?User $user, Role $role, array $data): void
    {
        $out = [];
        $mobile = MobileNumber::normalise((string) ($data['mobile'] ?? ''));
        if ($mobile === null) {
            $out['mobile'] = 'An Indian mobile number: ten digits starting 6 to 9. Sign-in codes go to it.';
        } elseif (User::where('mobile', $mobile)->when($user, fn ($q) => $q->whereKeyNot($user->id))->exists()) {
            $out['mobile'] = 'Another user has this mobile number.';
        }
        $manager = empty($data['manager_id']) ? null : User::where('company', $by->company)->find($data['manager_id']);
        if (! empty($data['manager_id']) && $manager === null) {
            $out['manager_id'] = 'Choose the manager from the list.';
        } elseif ($problem = Hierarchy::managerProblem($user?->id ?? 0, $role, $manager?->id, $manager?->role, User::hierarchy())) {
            $out['manager_id'] = $problem;
        } elseif ($manager !== null && ! $manager->active) {
            $out['manager_id'] = 'That manager is switched off.';
        }
        if ($role === Role::Dealer) {
            $ok = SapPartner::where('card_code', (string) ($data['dealer_card_code'] ?? ''))->where('group_code', (int) config('crm.sap_dealer_group'))
                ->where('card_type', 'C')->where('frozen', false)->exists();
            if (! $ok) {
                $out['dealer_card_code'] = 'The SAP code of an active customer in the Dealer group (synced from SAP).';
            }
        }
        $out += UserRules::territoryProblems($role, count($data['regions'] ?? []), count($data['clusters'] ?? []));
        if ($out !== []) {
            throw ValidationException::withMessages($out);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function territory(User $u, Role $role, array $data): void
    {
        $u->regions()->sync($role === Role::Rm ? Region::where('company', $u->company)->whereIn('id', $data['regions'] ?? [])->pluck('id') : []);
        $u->clusters()->sync(in_array($role, [Role::Exec, Role::ClinicalApps], true)
            ? Cluster::whereHas('region', fn ($q) => $q->where('company', $u->company))->whereIn('id', $data['clusters'] ?? [])->pluck('id') : []);
    }

    /**
     * What the audit log keeps of a user: names, not ids.
     *
     * @return array<string, mixed>
     */
    private function snapshot(User $u): array
    {
        $u->load(['regions:id,name', 'clusters:id,name', 'manager:id,name']);

        return [
            'name' => $u->name, 'email' => $u->email, 'role' => $u->role->label(), 'manager' => $u->manager?->name, 'mobile' => $u->mobile,
            'sap_slp_code' => $u->sap_slp_code, 'dealer_card_code' => $u->dealer_card_code, 'active' => (bool) $u->active,
            'regions' => $u->regions->pluck('name')->all(), 'clusters' => $u->clusters->pluck('name')->all(),
        ];
    }
}
