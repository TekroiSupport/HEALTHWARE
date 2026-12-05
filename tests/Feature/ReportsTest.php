<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Domain\Leads\LeadStatus;
use App\Domain\Lookups\LookupList;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Cluster;
use App\Models\Event;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $execPune;

    private Cluster $hyd;

    private Opportunity $won;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $this->hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        $this->nsm = User::factory()->role(Role::Nsm)->create(['name' => 'Rajiv']);
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id, 'name' => 'Meera']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand']);
        $this->exec->clusters()->attach($this->hyd);
        $rmWest = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $rmWest->id, 'name' => 'Sneha']);
        $this->execPune->clusters()->attach($pune);

        $acc = fn (string $name, Cluster $c) => Account::forceCreate(['company' => 'HWPL', 'name' => $name, 'classification' => 'CORPORATE', 'address' => 'x', 'city' => $c->name, 'cluster_id' => $c->id]);
        $sunrise = $acc('Sunrise', $this->hyd);
        $ruby = $acc('Ruby Hall', $pune);
        $rw = Principal::where('code', 'RW')->value('id');
        $opp = fn (string $title, Account $a, User $owner, string $stage, int $value) => Opportunity::forceCreate(['company' => 'HWPL', 'title' => $title, 'account_id' => $a->id,
            'principal_id' => $rw, 'stage' => $stage, 'expected_value' => $value, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE', 'owner_id' => $owner->id]);
        $tower = $opp('Logic tower', $sunrise, $this->exec, 'D', 1000000);
        $opp('Scope set', $sunrise, $this->exec, 'B', 400000);
        $opp('Pune laser', $ruby, $this->execPune, 'C', 2000000);
        $this->won = $opp('Won tower', $sunrise, $this->exec, 'F', 500000);
        $this->won->history()->create(['kind' => 'stage', 'from_stage' => 'D', 'to_stage' => 'F', 'by_user_id' => $this->exec->id]);
        $lost = $opp('Lost one', $sunrise, $this->exec, 'E', 300000);
        $lost->history()->create(['kind' => 'stage', 'from_stage' => 'C', 'to_stage' => 'E', 'details' => ['loss_reason' => 'BUDGET'], 'by_user_id' => $this->exec->id]);

        // an issued PI with cost, and an approved discounted quote below MSP
        $pi = QuoteVersion::create(['opportunity_id' => $tower->id, 'quote_no' => 'QT-1', 'version' => 2, 'category' => 'PI', 'status' => 'ISSUED', 'total_net' => 900000,
            'valid_until' => '2026-12-31', 'approved_at' => '2026-12-05 10:00:00', 'submitted_at' => '2026-12-04 10:00:00']);
        $pi->lines()->create(['item_code' => 'HWPL1', 'name' => 'Tower', 'quantity' => 1, 'mrp' => 1000000, 'msp' => 950000, 'cost' => 600000, 'discount_percent' => 10,
            'net_unit' => 900000, 'net_total' => 900000, 'below_msp_percent' => 5.3, 'msp_reason' => 'Competitive tender']);
        $pi->approvals()->create(['step_role' => 'EXEC', 'action' => 'submitted', 'by_user_id' => $this->exec->id, 'created_at' => '2026-12-04 10:00:00']);
        $pi->approvals()->create(['step_role' => 'NSM', 'action' => 'approve', 'by_user_id' => $this->nsm->id, 'created_at' => '2026-12-05 16:00:00']);

        // leads of December: two by website (one converted), one by conference cold-called
        $lead = fn (string $source, LeadStatus $status, ?int $opp = null) => Lead::forceCreate(['company' => 'HWPL', 'contact_name' => 'Dr. '.$source, 'city' => 'Hyderabad',
            'cluster_id' => $this->hyd->id, 'product_interest' => 'BK_ULTRASOUND', 'source' => $source, 'status' => $status, 'owner_id' => $this->exec->id, 'opportunity_id' => $opp]);
        $lead('WEBSITE', LeadStatus::Converted, $this->won->id);
        $lead('WEBSITE', LeadStatus::Contacted);
        $cold = $lead('CONFERENCE', LeadStatus::ColdCall);
        $cold->history()->create(['kind' => 'status', 'to_status' => 'COLD_CALL', 'details' => ['cold_call_reason' => 'NO_BUDGET'], 'by_user_id' => $this->exec->id]);

        Activity::forceCreate(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'a', 'starts_at' => '2026-12-02 10:00:00', 'status' => 'COMPLETED', 'owner_id' => $this->exec->id]);
        Activity::forceCreate(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'b', 'starts_at' => '2026-12-10 10:00:00', 'status' => 'PLANNED', 'owner_id' => $this->exec->id]);
        Event::forceCreate(['company' => 'HWPL', 'name' => 'Urology CME', 'type' => array_key_first(LookupList::EventType->defaults()) ?? 'CME', 'starts_on' => '2026-12-12', 'ends_on' => '2026-12-12', 'city' => 'Hyderabad', 'cost' => 90000]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_the_catalogue_follows_the_role(): void
    {
        $codes = fn (User $u) => array_column($this->as($u)->get('/reports')->viewData('page')['props']['reports'], 'code');
        $exec = $codes($this->exec);
        $this->assertNotContains('R06', $exec, 'team and national only');
        $this->assertNotContains('R05', $exec, 'GM: national only');
        $this->assertContains('R10', $exec);
        $this->assertContains('R06', $codes($this->rm));
        $this->assertContains('R05', $codes($this->nsm));
        $this->assertNotContains('R25', $codes($this->nsm), 'incentives: own and team only');
        $this->as($this->exec)->get('/reports/R06')->assertForbidden();
        $this->as($this->exec)->get('/reports/R99')->assertNotFound();
    }

    public function test_reports_run_in_the_users_scope_and_gm_is_for_the_nsm(): void
    {
        $this->as($this->exec)->get('/reports/R10?period=2026-12')->assertInertia(fn (Assert $p) => $p->component('Reports/Show')
            ->has('rows', 1)->where('rows.0.owner', 'Anand')->where('rows.0.nB', 1)->where('rows.0.nD', 1)->where('rows.0.open', 1400000)
            ->where('rows.0.won', 1)->where('rows.0.lost', 1)->where('totals.open', 1400000));
        $this->as($this->nsm)->get('/reports/R10?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 2)->where('totals.open', 3400000));
        $this->as($this->nsm)->get('/reports/R10?period=2026-12&cluster='.$this->hyd->id)->assertInertia(fn (Assert $p) => $p->has('rows', 1));

        $this->as($this->rm)->get('/reports/R06')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.value', 900000)
            ->missing('rows.0.gm')->where('columns', fn ($c) => ! in_array('gm', collect($c)->pluck('key')->all(), true)));
        $this->as($this->nsm)->get('/reports/R06')->assertInertia(fn (Assert $p) => $p->where('rows.0.gm', 300000)->where('rows.0.gmPercent', 33.3));
        $this->as($this->nsm)->get('/reports/R07')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.quote', 'QT-1 v2 · Proforma Invoice'));
    }

    public function test_each_report_counts_right(): void
    {
        $this->as($this->nsm)->get('/reports/R08?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.below', 5.3)
            ->where('rows.0.reason', 'Competitive tender')->where('rows.0.approver', 'Rajiv (NSM)')->has('rows.0.msp'));
        // MSP itself only for the roles that see it [D3]: Finance sees how far below, not the price
        $finance = User::factory()->role(Role::Finance)->create();
        $this->as($finance)->get('/reports/R08?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.below', 5.3)
            ->missing('rows.0.msp')->where('columns', fn ($c) => ! in_array('msp', collect($c)->pluck('key')->all(), true)));
        $this->as($this->nsm)->get('/reports/R09?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.hours', 30)->where('totals.hours', 30));
        $this->as($this->exec)->get('/reports/R15?period=2026-12')->assertInertia(fn (Assert $p) => $p->where('rows.0.source', 'Website enquiry')
            ->where('rows.0.total', 2)->where('rows.0.CONVERTED', 1)->where('rows.0.conversion', 50)->where('totals.total', 3));
        $this->as($this->exec)->get('/reports/R16?period=2026-12')->assertInertia(fn (Assert $p) => $p->where('rows.0.leads', 3)->where('rows.0.converted', 1)->where('rows.0.won', 500000));
        $this->as($this->exec)->get('/reports/R18?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.reason', 'No budget')->where('notes', ['No budget: 1']));
        $this->as($this->exec)->get('/reports/R19?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 2)->where('totals.value', 500000)
            ->where('notes.0', 'Win rate: 50% by count, 62.5% by value (won value in the total).'));
        $this->as($this->exec)->get('/reports/R21?period=2026-12')->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.cost', 90000));
        $this->as($this->exec)->get('/reports/R22?period=2026-12')->assertInertia(fn (Assert $p) => $p->where('rows.0.planned', 2)->where('rows.0.completed', 1)
            ->where('rows.0.overdue', 1)->where('rows.0.done', 50));
        foreach (['R12', 'R17', 'R20'] as $code) {
            $this->as($this->nsm)->get("/reports/{$code}?period=2026-12")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Reports/Show'));
        }
        // last year's period has none of it
        $this->as($this->exec)->get('/reports/R19?period=2025-12')->assertInertia(fn (Assert $p) => $p->has('rows', 0));
    }

    public function test_excel_and_print(): void
    {
        $response = $this->as($this->nsm)->get('/reports/R06/excel');
        $response->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<t xml:space="preserve">PI</t>', $sheet);
        $this->assertStringContainsString('<v>900000</v>', $sheet, 'numbers stay numbers');
        $this->assertStringContainsString('<t xml:space="preserve">GM %</t>', $sheet);
        $zip->close();
        $this->as($this->rm)->get('/reports/R06/excel')->assertOk();

        $this->as($this->exec)->get('/reports/R10/print?period=2026-12&cluster='.$this->hyd->id)->assertOk()
            ->assertSee('R10 · Prospect staging A to F')->assertSee('Cluster Hyderabad')->assertSee('₹14,00,000');
        $this->as($this->exec)->get('/reports/R06/print')->assertForbidden();
    }
}
