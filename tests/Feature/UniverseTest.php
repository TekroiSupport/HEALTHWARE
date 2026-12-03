<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\AccountFitScore;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\FitRule;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\Region;
use App\Models\UniverseSegment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UniverseTest extends TestCase
{
    use RefreshDatabase;

    private User $nsm;

    private User $rm;

    private User $exec;

    private User $execPune;

    private User $admin;

    private Account $sunrise;

    private Account $kims;

    private Account $nursing;

    private Account $ruby;

    private Principal $bk;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $this->bk = Principal::where('code', 'BK')->sole();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        DB::table('pin_cluster_map')->insert(['pin' => '500034', 'cluster_id' => $hyd->id]);
        DB::table('city_cluster_map')->insert(['city' => 'secunderabad', 'cluster_id' => $hyd->id]);

        $this->nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $this->nsm->id]);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($hyd);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $this->nsm->id]);
        $this->execPune->clusters()->attach($pune);
        $this->admin = User::factory()->role(Role::Admin)->create();

        $acc = function (string $name, Cluster $c, array $o = []) {
            $a = Account::forceCreate([...['company' => 'HWPL', 'name' => $name, 'classification' => 'CORPORATE', 'address' => 'x', 'city' => $c->name, 'cluster_id' => $c->id], ...$o]);

            return $a;
        };
        // a customer with HPB and resections, and a KOL: the BK prospect
        $this->sunrise = $acc('Sunrise Multispeciality', $hyd, ['beds' => 250, 'ots' => 4, 'sap_card_code' => 'C30001']);
        $this->sunrise->departments()->create(['specialty' => 'HPB']);
        $this->sunrise->procedures()->createMany([['procedure' => 'LIVER_RESECTION', 'per_month' => 14], ['procedure' => 'PANCREAS_RESECTION', 'per_month' => 8]]);
        $kol = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Kavitha Reddy', 'specialty' => 'HPB', 'kol_level' => 'REGIONAL']);
        $kol->accounts()->attach($this->sunrise, ['is_primary' => true]);
        // a big government hospital with a competitor's IOUS, profiled in the field
        $this->kims = $acc('Gandhi Hospital', $hyd, ['classification' => 'GOVERNMENT', 'beds' => 600, 'ots' => 8, 'source' => 'FIELD', 'verified_at' => now()]);
        $this->kims->departments()->create(['specialty' => 'UROLOGY']);
        $this->kims->installs()->create(['category' => 'IOUS', 'competitor' => 'MINDRAY']);
        // a small nursing home from a bought list
        $this->nursing = $acc('Lotus Nursing Home', $hyd, ['classification' => 'INDIVIDUAL', 'beds' => 40, 'ots' => 1, 'source' => 'BOUGHT_LIST']);
        $this->ruby = $acc('Ruby Hall', $pune, ['beds' => 500, 'ots' => 10]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function names(User $u, string $query = ''): array
    {
        return array_column($this->as($u)->get('/universe?principal='.$this->bk->id.$query)->viewData('page')['props']['rows'], 'name');
    }

    private function bkRule(): void
    {
        $this->as($this->admin)->post("/universe/fit-rules/{$this->bk->id}", ['suggested' => true])->assertSessionHasNoErrors();
    }

    public function test_admin_sets_the_fit_rules_in_versions_and_every_hospital_is_scored(): void
    {
        $this->as($this->exec)->post("/universe/fit-rules/{$this->bk->id}", ['suggested' => true])->assertForbidden();
        $this->as($this->nsm)->post("/universe/fit-rules/{$this->bk->id}", ['suggested' => true])->assertForbidden();
        $this->bkRule();
        $this->bkRule(); // a second "suggested" does nothing once a rule exists
        $this->assertSame(1, FitRule::where('principal_id', $this->bk->id)->count());
        $this->assertSame(4, AccountFitScore::where('principal_id', $this->bk->id)->count());
        $score = fn (Account $a) => AccountFitScore::where(['account_id' => $a->id, 'principal_id' => $this->bk->id])->value('score');
        $this->assertSame([100, 45, 15, 30], [$score($this->sunrise), $score($this->kims), $score($this->nursing), $score($this->ruby)]);

        // a rule with mistakes says what is wrong, all at once
        $this->as($this->admin)->post("/universe/fit-rules/{$this->bk->id}", ['factors' => [
            ['kind' => 'OTS', 'label' => 'OTs', 'weight' => 80, 'params' => ['min' => 0]],
            ['kind' => 'KOL', 'label' => 'KOL', 'weight' => 40, 'params' => []],
        ], 'prospect_at' => 60, 'watch_at' => 40])->assertSessionHasErrors(['factors' => 'Factor 1: give the minimum. The weights add up to 120; the most is 100.']);
        $this->as($this->admin)->post("/universe/fit-rules/{$this->bk->id}", ['factors' => [['kind' => 'SECRET', 'label' => 'x', 'weight' => 5]], 'prospect_at' => 60, 'watch_at' => 40])
            ->assertSessionHasErrors('factors.0.kind');

        // version 2: big hospitals only; parameters are kept to what the kind uses, and unknown codes dropped
        $this->as($this->admin)->post("/universe/fit-rules/{$this->bk->id}", ['factors' => [
            ['kind' => 'BEDS', 'label' => '300 beds or more', 'weight' => 70, 'params' => ['min' => '300', 'specialties' => ['HPB']]],
            ['kind' => 'DEPARTMENT', 'label' => 'Urology', 'weight' => 30, 'params' => ['specialties' => ['UROLOGY', 'MADE_UP']]],
        ], 'prospect_at' => 50, 'watch_at' => 30])->assertSessionHasNoErrors();
        $v2 = FitRule::current($this->bk->id);
        $this->assertSame([2, ['min' => 300], ['specialties' => ['UROLOGY']]], [$v2->version, $v2->factors[0]['params'], $v2->factors[1]['params']]);
        $this->assertSame([0, 100, 0, 70], [$score($this->sunrise), $score($this->kims), $score($this->nursing), $score($this->ruby)]);

        $this->as($this->exec)->get('/universe/fit-rules')->assertInertia(fn (Assert $p) => $p->component('Universe/FitRules')->where('canEdit', false)
            ->where('principals', fn ($ps) => collect($ps)->firstWhere('name', 'BK')['current']['version'] === 2 && collect($ps)->firstWhere('name', 'BK')['history'][0]['version'] === 1));
        // the nightly run scores again (a doctor's KOL status may have changed)
        $this->artisan('crm:fit-scores')->expectsOutputToContain('fit scores worked out')->assertSuccessful();
    }

    public function test_the_universe_lists_the_users_hospitals_by_fit_with_filters_that_combine(): void
    {
        $this->bkRule();
        $this->as($this->exec)->get('/universe?principal='.$this->bk->id)->assertInertia(fn (Assert $p) => $p->component('Universe/Index')
            ->where('counts.hospitals', 3)->where('counts.doctors', 1)->where('counts.matching', 3)
            ->where('rows.0.name', 'Sunrise Multispeciality')->where('rows.0.score', 100)->where('rows.0.band', 'Prospect')
            ->where('rows.0.reasons', ['Department with BK product fit', 'Liver / pancreas resections ≥ 20 / mo', 'OT count ≥ 3', 'KOL on staff', 'No IOUS installed'])
            ->where('rows.0.customer', 'C30001')->where('rows.0.source', 'SAP BP')->where('rows.0.meta', '250 beds · 4 OTs · Liver resection 14 / mo · Pancreas resection 8 / mo · Hyderabad')
            ->where('rows.1.name', 'Gandhi Hospital')->where('rows.1.band', 'Watch list')->where('rows.1.source', 'Field profiling · verified')
            ->where('rows.2.source', 'Bought list · not verified')->where('rows.2.band', 'Low fit')
            ->where('rule.prospectAt', 60)->where('canEditRules', false)->where('canProfile', true));

        // scope: the other region's hospitals never show
        $this->assertSame(['Ruby Hall'], $this->names($this->execPune));
        $this->assertCount(4, $this->names($this->nsm));

        // each group, and groups together (AND), options within a group (OR)
        $this->assertSame(['Sunrise Multispeciality'], $this->names($this->exec, '&specialty[]=HPB'));
        $this->assertSame(['Sunrise Multispeciality', 'Gandhi Hospital'], $this->names($this->exec, '&specialty[]=HPB&specialty[]=UROLOGY'));
        $this->assertSame(['Gandhi Hospital'], $this->names($this->exec, '&installed[]=COMPETITOR:IOUS'));
        $this->assertSame(['Sunrise Multispeciality', 'Lotus Nursing Home'], $this->names($this->exec, '&installed[]=NONE:IOUS'));
        $this->assertSame(['Gandhi Hospital'], $this->names($this->exec, '&class[]=GOVERNMENT'));
        $this->assertSame(['Gandhi Hospital'], $this->names($this->exec, '&beds[]=300%2B'));
        $this->assertSame(['Sunrise Multispeciality', 'Lotus Nursing Home'], $this->names($this->exec, '&beds[]=100-299&beds[]=0-99'));
        $this->assertSame(['Sunrise Multispeciality', 'Gandhi Hospital'], $this->names($this->exec, '&ots[]=3'));
        $this->assertSame(['Gandhi Hospital'], $this->names($this->exec, '&ots[]=6'));
        $this->assertSame(['Sunrise Multispeciality'], $this->names($this->exec, '&status[]=CUSTOMER'));
        $this->assertSame(['Gandhi Hospital', 'Lotus Nursing Home'], $this->names($this->exec, '&status[]=PROSPECT'));
        $this->assertSame(['Lotus Nursing Home'], $this->names($this->exec, '&source[]=NOT_VERIFIED'));
        $this->assertSame(['Sunrise Multispeciality'], $this->names($this->exec, '&fit[]=PROSPECT'));
        $this->assertSame(['Gandhi Hospital'], $this->names($this->exec, '&fit[]=WATCH'));
        $this->assertSame([], $this->names($this->exec, '&procedure[]=LIVER_RESECTION')); // 14 a month, not 20
        $this->assertSame(['Gandhi Hospital'], $this->names($this->exec, '&installed[]=COMPETITOR:IOUS&class[]=GOVERNMENT&ots[]=6'));
        $this->assertSame([], $this->names($this->exec, '&installed[]=COMPETITOR:IOUS&status[]=CUSTOMER'));
        $this->assertSame(['Gandhi Hospital'], $this->names($this->exec, '&q=gandhi'));
        // unknown options are ignored, not trusted
        $this->assertCount(3, $this->names($this->exec, '&class[]=1%3D1&installed[]=OWNER:abc&beds[]=999'));

        // another principal's prospects show as "also fits"
        $this->as($this->admin)->post('/universe/fit-rules/'.Principal::where('code', 'DORNIER')->value('id'), ['factors' => [
            ['kind' => 'BEDS', 'label' => '300 beds', 'weight' => 100, 'params' => ['min' => 300]]], 'prospect_at' => 60, 'watch_at' => 40]);
        $this->as($this->exec)->get('/universe?principal='.$this->bk->id)->assertInertia(fn (Assert $p) => $p->where('rows.1.alsoFits', ['Dornier'])->where('rows.0.alsoFits', []));
    }

    public function test_the_field_keeps_a_hospitals_profile_and_its_scores_follow(): void
    {
        $this->bkRule();
        $score = fn () => AccountFitScore::where(['account_id' => $this->kims->id, 'principal_id' => $this->bk->id])->value('score');
        $this->assertSame(45, $score());

        $this->as($this->exec)->post("/universe/{$this->kims->id}/procedures", ['procedure' => 'LIVER_RESECTION', 'per_month' => 25])->assertSessionHasNoErrors();
        $this->assertSame(70, $score());
        $this->as($this->exec)->post("/universe/{$this->kims->id}/procedures", ['procedure' => 'LIVER_RESECTION', 'per_month' => 0]);
        $this->assertSame(0, $this->kims->procedures()->count());
        $this->as($this->exec)->post("/universe/{$this->kims->id}/procedures", ['procedure' => 'MAGIC', 'per_month' => 5])->assertSessionHasErrors('procedure');

        // the competitor's IOUS goes: no IOUS installed now
        $install = $this->kims->installs()->sole();
        $this->as($this->exec)->delete("/universe/{$this->kims->id}/installs/{$install->id}")->assertSessionHasNoErrors();
        $this->assertSame(60, $score());
        $this->as($this->exec)->post("/universe/{$this->kims->id}/installs", ['category' => 'IOUS'])->assertSessionHasErrors(['principal_id', 'competitor']);
        $this->as($this->exec)->post("/universe/{$this->kims->id}/installs", ['category' => 'IOUS', 'principal_id' => $this->bk->id, 'competitor' => 'MINDRAY', 'year' => 2025])->assertSessionHasNoErrors();
        $this->assertNull($this->kims->installs()->sole()->competitor, 'one of ours is not also a competitor');
        $this->assertSame(45, $score());
        $this->as($this->exec)->get("/universe/{$this->kims->id}")->assertInertia(fn (Assert $p) => $p->component('Universe/Show')
            ->where('account.installs.0.brand', 'BK')->where('account.installs.0.ours', true)
            ->where('fits', fn ($f) => collect($f)->firstWhere('principal', 'BK')['score'] === 45 && collect($f)->firstWhere('principal', 'Dornier')['hasRule'] === false));

        // verified in the field: a bought-list hospital becomes field-profiled
        $this->as($this->exec)->post("/universe/{$this->nursing->id}/verify")->assertSessionHasNoErrors();
        $this->nursing->refresh();
        $this->assertSame(['FIELD', $this->exec->id], [$this->nursing->source, $this->nursing->verified_by]);

        // who may: not Admin (a sales write), not another region
        $this->as($this->admin)->post("/universe/{$this->kims->id}/procedures", ['procedure' => 'PCNL', 'per_month' => 5])->assertForbidden();
        $this->as($this->execPune)->post("/universe/{$this->kims->id}/procedures", ['procedure' => 'PCNL', 'per_month' => 5])->assertNotFound();
        $this->as($this->execPune)->get("/universe/{$this->kims->id}")->assertNotFound();
    }

    public function test_segments_and_a_lead_from_a_row(): void
    {
        $this->as($this->exec)->post('/universe/segments', ['name' => 'Govt with competitor IOUS', 'filters' => ['class' => ['GOVERNMENT'], 'installed' => ['COMPETITOR:IOUS', 'BOGUS']], 'principal_id' => $this->bk->id])
            ->assertSessionHasNoErrors();
        $s = UniverseSegment::sole();
        $this->assertSame(['installed' => ['COMPETITOR:IOUS'], 'class' => ['GOVERNMENT']], $s->filters);
        $this->as($this->exec)->post('/universe/segments', ['name' => 'Everything', 'filters' => []])->assertStatus(422);
        $this->as($this->exec)->get('/universe')->assertInertia(fn (Assert $p) => $p->where('segments.0.name', 'Govt with competitor IOUS'));
        $this->as($this->rm)->get('/universe')->assertInertia(fn (Assert $p) => $p->where('segments', []));
        $this->as($this->rm)->delete("/universe/segments/{$s->id}")->assertNotFound();
        $this->as($this->exec)->delete("/universe/segments/{$s->id}")->assertSessionHasNoErrors();

        // "+ Lead": the lead form opens with the hospital chosen
        $this->as($this->exec)->get("/leads/new?account_id={$this->nursing->id}")->assertInertia(fn (Assert $p) => $p->component('Leads/Form')->where('accountId', $this->nursing->id)
            ->where('options.accounts', fn ($a) => collect($a)->contains('id', $this->nursing->id)));
        $this->as($this->exec)->get("/leads/new?account_id={$this->ruby->id}")->assertInertia(fn (Assert $p) => $p->where('accountId', null));
        // Admin has the Universe in the menu, to set the fit rules
        $this->as($this->admin)->get('/universe')->assertInertia(fn (Assert $p) => $p->where('canEditRules', true)->where('canProfile', false)
            ->where('nav', fn ($n) => collect($n)->contains('key', 'universe')));
    }

    public function test_hospitals_from_a_bought_list_come_in_as_not_verified(): void
    {
        $this->bkRule();
        $csv = tempnam(sys_get_temp_dir(), 'uni');
        $rejected = $csv.'-rejected.csv';
        file_put_contents($csv, implode("\n", [
            'name,classification,address,area,city,state,pin,beds,ots,phone,specialties',
            'Yashoda Hospitals,Corporate,Raj Bhavan Road,Somajiguda,Hyderabad,TS,500034,450,9,04023456789,Urology;Surgical gastroenterology / HPB',
            'Sunrise Multispeciality Hospital,Corporate,x,,Hyderabad,TS,500034,200,3,,',
            'Care Clinic,Clinic,x,,Hyderabad,TS,500034,10,1,,',
            'Faraway Hospital,Corporate,x,,Nowhere,,999999,100,2,,',
            'Yashoda Hospital,Corporate,x,,Hyderabad,TS,500034,300,4,,',
            'Kamineni Hospitals,Trust,x,,Secunderabad,TS,,,,,ENT;Dentistry',
            'Kamineni Hospitals,Trust,x,,Secunderabad,TS,,abc,,,',
            'Apollo Spectra,Corporate,x,,Secunderabad,TS,,120,3,,UROLOGY',
        ]));

        $this->artisan('crm:import-universe', ['file' => $csv])->expectsOutputToContain('2 to add, 6 left out.')->expectsOutputToContain('Nothing saved')->assertSuccessful();
        $this->assertSame(4, Account::count());

        $this->artisan('crm:import-universe', ['file' => $csv, '--apply' => true, '--rejected' => $rejected])->assertSuccessful();
        $yashoda = Account::where('name', 'Yashoda Hospitals')->sole();
        $this->assertSame(['BOUGHT_LIST', null, 450, 9, 'Hyderabad'], [$yashoda->source, $yashoda->verified_at, $yashoda->beds, $yashoda->ots, $yashoda->cluster->name]);
        $this->assertEqualsCanonicalizing(['UROLOGY', 'HPB'], $yashoda->departments()->pluck('specialty')->all());
        $this->assertSame(['Secunderabad', 'Hyderabad'], [Account::where('name', 'Apollo Spectra')->value('city'), Account::where('name', 'Apollo Spectra')->sole()->cluster->name]);
        $this->assertNotNull(AccountFitScore::where('account_id', $yashoda->id)->value('score'), 'scored on arrival');

        $lines = array_map('str_getcsv', file($rejected, FILE_IGNORE_NEW_LINES));
        $reasons = array_column(array_slice($lines, 1), 11, 0);
        $this->assertStringContainsString('Same name in the same city', $reasons['Sunrise Multispeciality Hospital']);
        $this->assertSame('Unknown classification "Clinic".', $reasons['Care Clinic']);
        $this->assertSame('PIN and city are not in the territory list.', $reasons['Faraway Hospital']);
        $this->assertStringContainsString('Looks like row 2', $reasons['Yashoda Hospital']);
        $this->assertSame('Beds and OTs are whole numbers.', $reasons['Kamineni Hospitals']);
        $this->assertSame(5, count($reasons), 'two Kamineni rows left out under one name');
        @unlink($csv);
        @unlink($rejected);
    }
}
