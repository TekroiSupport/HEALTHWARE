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
        $this->artisan('crm:create-user', ['email' => 'nsm@example.com', 'name' => 'Rajiv Menon', 'role' => 'NSM', 'mobile' => '9848010001'])
            ->expectsOutputToContain('Temporary password:')
            ->assertSuccessful();
        $this->artisan('crm:create-user', ['email' => 'rm@example.com', 'name' => 'Meera Nair', 'role' => 'rm', '--manager' => 'nsm@example.com', 'mobile' => '9848010002'])
            ->assertSuccessful();
        $this->artisan('crm:create-user', ['email' => 'exec@example.com', 'name' => 'Anand Rao', 'role' => 'EXEC', '--manager' => 'rm@example.com', '--slp' => '12', 'mobile' => '9848010003'])
            ->assertSuccessful();

        $exec = User::where('email', 'exec@example.com')->first();
        $this->assertSame(Role::Exec, $exec->role);
        $this->assertSame('rm@example.com', $exec->manager->email);
        $this->assertSame(12, $exec->sap_slp_code);
        $this->assertSame('+919848010003', $exec->mobile);

        $rm = User::where('email', 'rm@example.com')->first();
        $this->assertSame([$rm->id, $exec->id], $rm->dataScope()->ownerIds);
    }

    public function test_an_exec_needs_an_rm_as_manager(): void
    {
        $this->artisan('crm:create-user', ['email' => 'nsm@example.com', 'name' => 'N', 'role' => 'NSM', 'mobile' => '9848010004']);

        $this->artisan('crm:create-user', ['email' => 'e@example.com', 'name' => 'E', 'role' => 'EXEC', 'mobile' => '9848010005'])
            ->expectsOutput('Sales Exec must report to a Regional Manager.')
            ->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'e@example.com', 'name' => 'E', 'role' => 'EXEC', '--manager' => 'nsm@example.com', 'mobile' => '9848010006'])
            ->expectsOutput('Sales Exec must report to a Regional Manager.')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'e@example.com']);
    }

    public function test_refuses_unknown_roles_dealers_duplicates_and_missing_managers(): void
    {
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'BOSS', 'mobile' => '9848010007'])->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'DEALER', 'mobile' => '9848010008'])->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'FIN', '--manager' => 'nobody@example.com', 'mobile' => '9848010009'])
            ->expectsOutput('No user has the manager email nobody@example.com.')
            ->assertFailed();

        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'ADMIN', 'mobile' => '9848010010'])->assertSuccessful();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'ADMIN', 'mobile' => '9848010011'])->assertFailed();
    }

    public function test_mobile_must_be_an_indian_mobile_and_unique(): void
    {
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'ADMIN', 'mobile' => '040 2345 6789'])
            ->expectsOutput('The mobile number must be an Indian mobile: ten digits starting 6 to 9.')
            ->assertFailed();

        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'ADMIN', 'mobile' => '+91 98480 12345'])
            ->expectsOutputToContain('+91 ••••• ••345')
            ->assertSuccessful();
        $this->artisan('crm:create-user', ['email' => 'b@example.com', 'name' => 'B', 'role' => 'FIN', 'mobile' => '09848012345'])
            ->expectsOutput('Another user already has this mobile number.')
            ->assertFailed();
    }
}
