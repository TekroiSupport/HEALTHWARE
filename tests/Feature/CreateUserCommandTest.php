<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateUserCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_the_reporting_line_top_down(): void
    {
        $this->artisan('crm:create-user', ['email' => 'nsm@example.com', 'name' => 'Rajiv Menon', 'role' => 'NSM'])
            ->expectsOutputToContain('Temporary password:')
            ->assertSuccessful();
        $this->artisan('crm:create-user', ['email' => 'rm@example.com', 'name' => 'Meera Nair', 'role' => 'rm', '--manager' => 'nsm@example.com'])
            ->assertSuccessful();
        $this->artisan('crm:create-user', ['email' => 'exec@example.com', 'name' => 'Anand Rao', 'role' => 'EXEC', '--manager' => 'rm@example.com', '--slp' => '12'])
            ->assertSuccessful();

        $exec = User::where('email', 'exec@example.com')->first();
        $this->assertSame(Role::Exec, $exec->role);
        $this->assertSame('rm@example.com', $exec->manager->email);
        $this->assertSame(12, $exec->sap_slp_code);
        $this->assertFalse($exec->hasTwoFactor());

        $rm = User::where('email', 'rm@example.com')->first();
        $this->assertSame([$rm->id, $exec->id], $rm->dataScope()->ownerIds);
    }

    public function test_an_exec_needs_an_rm_as_manager(): void
    {
        $this->artisan('crm:create-user', ['email' => 'nsm@example.com', 'name' => 'N', 'role' => 'NSM']);

        $this->artisan('crm:create-user', ['email' => 'e@example.com', 'name' => 'E', 'role' => 'EXEC'])
            ->expectsOutput('Sales Exec must report to a Regional Manager.')
            ->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'e@example.com', 'name' => 'E', 'role' => 'EXEC', '--manager' => 'nsm@example.com'])
            ->expectsOutput('Sales Exec must report to a Regional Manager.')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'e@example.com']);
    }

    public function test_refuses_unknown_roles_dealers_duplicates_and_missing_managers(): void
    {
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'BOSS'])->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'DEALER'])->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'FIN', '--manager' => 'nobody@example.com'])
            ->expectsOutput('No user has the manager email nobody@example.com.')
            ->assertFailed();

        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'ADMIN'])->assertSuccessful();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'ADMIN'])->assertFailed();
    }
}
