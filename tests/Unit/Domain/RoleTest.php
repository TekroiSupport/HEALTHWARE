<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Role;
use App\Domain\Identity\Scope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RoleTest extends TestCase
{
    /**
     * @return array<string, array{Role, Scope}>
     */
    public static function scopes(): array
    {
        return [
            'Sales Exec sees own' => [Role::Exec, Scope::Own],
            'Clinical Apps sees own' => [Role::ClinicalApps, Scope::Own],
            'RM sees team' => [Role::Rm, Scope::Team],
            'NSM sees national' => [Role::Nsm, Scope::National],
            'Support sees national' => [Role::Support, Scope::National],
            'Finance sees national' => [Role::Finance, Scope::National],
            'Purchase sees national' => [Role::Purchase, Scope::National],
            'Admin sees national' => [Role::Admin, Scope::National],
            'Dealer sees own BP' => [Role::Dealer, Scope::Dealer],
        ];
    }

    #[DataProvider('scopes')]
    public function test_scope_level(Role $role, Scope $scope): void
    {
        $this->assertSame($scope, $role->scope());
    }

    public function test_every_role_has_a_scope_and_a_label(): void
    {
        foreach (Role::cases() as $role) {
            $this->assertInstanceOf(Scope::class, $role->scope());
            $this->assertNotSame('', $role->label());
        }
    }

    public function test_only_nsm_sees_margin(): void
    {
        foreach (Role::cases() as $role) {
            $this->assertSame($role === Role::Nsm, $role->seesMargin(), $role->value);
        }
    }

    public function test_msp_is_seen_by_sales_exec_and_above_only(): void
    {
        $sees = [Role::Exec, Role::Rm, Role::Nsm, Role::Support];
        foreach (Role::cases() as $role) {
            $this->assertSame(in_array($role, $sees, true), $role->seesMsp(), $role->value);
        }
    }

    public function test_only_admin_may_not_sell(): void
    {
        foreach (Role::cases() as $role) {
            $this->assertSame($role !== Role::Admin, $role->maySell(), $role->value);
        }
    }
}
