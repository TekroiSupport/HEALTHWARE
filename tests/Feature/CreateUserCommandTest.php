<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Models\SapPartner;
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

    public function test_refuses_unknown_roles_dealers_without_a_dealer_duplicates_and_missing_managers(): void
    {
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'BOSS', 'mobile' => '9848010007'])->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'DEALER', 'mobile' => '9848010008'])
            ->expectsOutput('A dealer user needs --dealer with the SAP code of an active customer of the Dealer group (synced hourly).')->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'FIN', '--manager' => 'nobody@example.com', 'mobile' => '9848010009'])
            ->expectsOutput('No user has the manager email nobody@example.com.')
            ->assertFailed();

        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'ADMIN', 'mobile' => '9848010010'])->assertSuccessful();
        $this->artisan('crm:create-user', ['email' => 'a@example.com', 'name' => 'A', 'role' => 'ADMIN', 'mobile' => '9848010011'])->assertFailed();
    }

    public function test_creates_a_dealer_user_for_a_sap_dealer_under_an_rm(): void
    {
        SapPartner::create(['card_code' => 'C07554', 'name' => 'North East Meditech', 'card_type' => 'C', 'group_code' => 104]);
        SapPartner::create(['card_code' => 'C00087', 'name' => 'A hospital', 'card_type' => 'C', 'group_code' => 106]);
        $nsm = User::factory()->role(Role::Nsm)->create(['email' => 'nsm2@example.com']);
        User::factory()->role(Role::Rm)->create(['email' => 'rm2@example.com', 'manager_id' => $nsm->id]);
        $args = ['email' => 'd@example.com', 'name' => 'Dealer Desk', 'role' => 'DEALER', 'mobile' => '9848010030', '--manager' => 'rm2@example.com'];

        $this->artisan('crm:create-user', [...$args, '--dealer' => 'C00087'])->assertFailed();   // not a dealer
        $this->artisan('crm:create-user', [...$args, '--dealer' => 'C07554', '--manager' => null])->expectsOutput('Dealer must report to a Regional Manager.')->assertFailed();
        $this->artisan('crm:create-user', ['email' => 'x@example.com', 'name' => 'X', 'role' => 'ADMIN', 'mobile' => '9848010031', '--dealer' => 'C07554'])
            ->expectsOutput('--dealer is only for DEALER users.')->assertFailed();
        $this->artisan('crm:create-user', [...$args, '--dealer' => 'C07554'])->expectsOutput('Created Dealer Desk (Dealer for North East Meditech).')->assertSuccessful();
        $this->assertDatabaseHas('users', ['email' => 'd@example.com', 'role' => 'DEALER', 'dealer_card_code' => 'C07554']);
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
