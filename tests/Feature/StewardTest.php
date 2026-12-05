<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Steward\RecordMerge;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\DoctorConsent;
use App\Models\Lookup;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StewardTest extends TestCase
{
    use RefreshDatabase;

    private User $support;

    private User $exec;

    private Cluster $hyd;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $this->hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->support = User::factory()->role(Role::Support)->create(['name' => 'Sana']);
        $this->exec = User::factory()->role(Role::Exec)->create();
        $this->exec->clusters()->attach($this->hyd);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function account(string $name, array $extra = []): Account
    {
        return Account::forceCreate(['company' => 'HWPL', 'name' => $name, 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $this->hyd->id, ...$extra]);
    }

    public function test_the_merge_covers_every_table_that_points_at_an_account_or_a_doctor(): void
    {
        $found = ['account' => [], 'doctor' => []];
        foreach (Schema::getTables() as $t) {
            foreach (Schema::getForeignKeys($t['name']) as $fk) {
                $kind = ['accounts' => 'account', 'doctors' => 'doctor'][$fk['foreign_table']] ?? null;
                if ($kind) {
                    $found[$kind][] = $t['name'].'.'.$fk['columns'][0];
                }
            }
        }
        foreach ($found as $kind => $refs) {
            $missing = array_diff($refs, RecordMerge::REFERENCES[$kind]);
            $this->assertSame([], array_values($missing), "Add these to RecordMerge::REFERENCES['{$kind}'] (and UNIQUE if they have a unique key).");
        }
    }

    public function test_merging_hospitals_moves_everything_and_keeps_history(): void
    {
        $kept = $this->account('Lotus Hospitals', ['phone' => null, 'remarks' => 'Main gate on NH65']);
        $other = $this->account('Lotus Hospital Pvt Ltd', ['gstin' => '36AABCL1234F1Z5', 'beds' => 120, 'sap_card_code' => 'C09', 'phone' => '040 2345 6789', 'remarks' => 'Old entry']);
        $doctor = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Rao', 'specialty' => 'UROLOGY']);
        $doctor2 = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Iyer', 'specialty' => 'UROLOGY']);
        $kept->doctors()->attach($doctor->id, ['is_primary' => true]);
        $other->doctors()->attach([$doctor->id => ['is_primary' => false], $doctor2->id => ['is_primary' => false]]);
        DB::table('account_departments')->insert([['account_id' => $kept->id, 'specialty' => 'UROLOGY'], ['account_id' => $other->id, 'specialty' => 'UROLOGY'], ['account_id' => $other->id, 'specialty' => 'RADIOLOGY']]);
        $opp = Opportunity::forceCreate(['company' => 'HWPL', 'title' => 'Tower', 'account_id' => $other->id, 'principal_id' => Principal::value('id'), 'stage' => 'B',
            'expected_value' => 1, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE', 'owner_id' => $this->exec->id]);
        $act = Activity::forceCreate(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'x', 'starts_at' => now(), 'status' => 'PLANNED', 'account_id' => $other->id, 'owner_id' => $this->exec->id]);

        $this->as($this->support)->get('/universe/steward')->assertInertia(fn (Assert $p) => $p->component('Steward/Index')->where('kind', 'account')->where('total', 1)
            ->where('pairs.0.reasons', ['Same name in the same city'])->where('pairs.0.b.lines', fn ($l) => in_array('Customer in SAP · C09', collect($l)->all(), true)));

        $this->as($this->support)->post('/universe/steward/merge', ['kind' => 'account', 'kept' => $kept->id, 'merged' => $other->id, 'reason' => 'Same hospital'])
            ->assertSessionHas('status');
        $this->assertNull(Account::find($other->id));
        $kept->refresh();
        $this->assertSame(['36AABCL1234F1Z5', 120, 'C09', '040 2345 6789', "Main gate on NH65\nFrom Lotus Hospital Pvt Ltd: Old entry"],
            [$kept->gstin, $kept->beds, $kept->sap_card_code, $kept->phone, $kept->remarks]);
        $this->assertSame($kept->id, $opp->refresh()->account_id);
        $this->assertSame($kept->id, $act->refresh()->account_id);
        $this->assertEqualsCanonicalizing([$doctor->id, $doctor2->id], $kept->doctors()->pluck('doctors.id')->all());
        $this->assertTrue((bool) $kept->doctors()->where('doctors.id', $doctor->id)->first()->pivot->is_primary);   // the kept link stays
        $this->assertEqualsCanonicalizing(['UROLOGY', 'RADIOLOGY'], DB::table('account_departments')->where('account_id', $kept->id)->pluck('specialty')->all());

        $m = DB::table('record_merges')->sole();
        $snap = json_decode($m->snapshot, true);
        $this->assertSame(['Lotus Hospital Pvt Ltd', 'Same hospital', 'C09'], [$m->merged_name, $m->reason, $snap['record']['sap_card_code']]);
        $this->assertSame(1, $snap['moved']['opportunities']);
        $this->assertSame('merged', AuditLog::where('kind', 'Hospital')->sole()->action);

        // an old link goes to the kept hospital; the pair is gone from the queue
        $this->as($this->exec)->get("/accounts/{$other->id}")->assertRedirect("/accounts/{$kept->id}");
        $this->as($this->support)->get('/universe/steward')->assertInertia(fn (Assert $p) => $p->where('total', 0)->has('recent', 1));
    }

    public function test_two_sap_customers_are_not_merged_here(): void
    {
        $a = $this->account('Ruby Hall', ['sap_card_code' => 'C1']);
        $b = $this->account('Ruby Hall Clinic', ['sap_card_code' => 'C2']);
        $this->as($this->support)->post('/universe/steward/merge', ['kind' => 'account', 'kept' => $a->id, 'merged' => $b->id])
            ->assertSessionHasErrors(['merge' => 'Both are customers in SAP (C1 and C2). Merge them in SAP first, then here.']);
        $this->assertNotNull(Account::find($b->id));
    }

    public function test_merging_doctors_keeps_consents_messages_and_hospitals(): void
    {
        $acc = $this->account('Sunrise');
        $kept = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Ramesh Kumar', 'specialty' => 'UROLOGY', 'mobile' => '+919876543210']);
        $other = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. K. Ramesh', 'specialty' => 'UROLOGY', 'mobile' => '9876543210', 'email' => 'ramesh@example.com']);
        $acc->doctors()->attach([$kept->id => ['is_primary' => false], $other->id => ['is_primary' => true]]);
        DoctorConsent::create(['doctor_id' => $other->id, 'channel' => 'whatsapp', 'granted' => true, 'source' => 'WRITTEN', 'recorded_at' => now()]);
        Message::create(['channel' => 'whatsapp', 'recipient_type' => 'doctor', 'recipient_id' => $other->id, 'recipient_name' => 'Dr. K. Ramesh', 'address' => '919876543210', 'body' => 'x', 'status' => 'sent']);

        $this->as($this->support)->get('/universe/steward?kind=doctor')->assertInertia(fn (Assert $p) => $p->where('kind', 'doctor')->where('total', 1)
            ->where('pairs.0.reasons', ['Same mobile', 'Same name at the same hospital']));
        $this->as($this->support)->post('/universe/steward/merge', ['kind' => 'doctor', 'kept' => $kept->id, 'merged' => $other->id]);

        $kept->refresh();
        $this->assertSame('ramesh@example.com', $kept->email);
        // the kept record's consent stands: the other record's grant does not widen it (a new ledger entry says so)
        $this->assertFalse($kept->load('consents')->consentNow()['whatsapp']['granted']);
        $this->assertStringStartsWith('Records merged (Dr. K. Ramesh)', $kept->consents->sortByDesc('id')->first()->remarks);
        $this->assertSame(2, $kept->consents->count());   // the moved grant is kept, never edited
        $this->assertSame($kept->id, Message::sole()->recipient_id);
        $this->assertSame([$acc->id], $kept->accounts()->pluck('accounts.id')->all());
        $this->as($this->exec)->get("/doctors/{$other->id}")->assertRedirect("/doctors/{$kept->id}");
    }

    public function test_different_and_who_may(): void
    {
        $a = $this->account('Care Hospital');
        $b = $this->account('Care Hospitals');
        $this->as($this->exec)->get('/universe/steward')->assertForbidden();
        $this->as($this->exec)->post('/universe/steward/merge', ['kind' => 'account', 'kept' => $a->id, 'merged' => $b->id])->assertForbidden();
        $this->as($this->support)->post('/universe/steward/different', ['kind' => 'account', 'a' => $b->id, 'b' => $a->id])->assertSessionHas('status', 'Marked as different: not offered again.');
        $this->as($this->support)->get('/universe/steward')->assertInertia(fn (Assert $p) => $p->where('total', 0));
        $this->as($this->support)->get('/universe')->assertInertia(fn (Assert $p) => $p->where('steward', true));
        $this->as($this->exec)->get('/universe')->assertInertia(fn (Assert $p) => $p->where('steward', false));
    }
}
