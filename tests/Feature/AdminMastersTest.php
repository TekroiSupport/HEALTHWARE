<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\AuditLog;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\SapItem;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminMastersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $this->admin = User::factory()->role(Role::Admin)->create(['name' => 'Sys Admin']);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_only_admin(): void
    {
        $nsm = User::factory()->role(Role::Nsm)->create();
        foreach (['/admin/bands', '/admin/approvals', '/admin/catalog', '/admin/settings'] as $url) {
            $this->as($nsm)->get($url)->assertForbidden();
            $this->as($this->admin)->get($url)->assertOk();
        }
        $this->as($nsm)->put('/admin/settings/quote_valid_days', ['value' => 1])->assertForbidden();
    }

    public function test_discount_bands_per_principal(): void
    {
        $bk = Principal::where('code', 'BK')->sole();
        $this->as($this->admin)->get('/admin/bands')->assertInertia(fn (Assert $p) => $p->component('Admin/Bands')
            ->where('principals', fn ($ps) => collect($ps)->firstWhere('name', 'Richard Wolf')['rule'] === 'up to 15% → Sales Exec; up to 30% → Regional Manager; above → Sales Support'
                && collect($ps)->firstWhere('name', 'BK')['rule'] === 'no bands: discounted quotations are blocked')
            ->where('mspLimit', 5));

        $this->as($this->admin)->put("/admin/bands/{$bk->id}", ['bands' => [['upTo' => 10, 'approver' => null], ['upTo' => 10, 'approver' => 'RM']]])
            ->assertSessionHasErrors(['bands' => 'Band 2: limits go up, each above the one before, up to 100%.']);
        $this->as($this->admin)->put("/admin/bands/{$bk->id}", ['bands' => [['upTo' => 10, 'approver' => 'DEALER']]])->assertSessionHasErrors('bands.0.approver');
        $this->as($this->admin)->put("/admin/bands/{$bk->id}", ['bands' => [['upTo' => null, 'approver' => 'NSM']]])->assertSessionHasErrors('bands.0.approver');
        $this->as($this->admin)->put("/admin/bands/{$bk->id}", ['bands' => [['upTo' => 10, 'approver' => null], ['upTo' => 25, 'approver' => 'RM'], ['upTo' => null, 'approver' => 'SUPPORT']]])
            ->assertSessionHasNoErrors();
        $this->assertSame([[10.0, null], [25.0, Role::Rm], [null, Role::Support]], $bk->bands()->get()->map(fn ($b) => [$b->up_to_percent === null ? null : (float) $b->up_to_percent, $b->approver_role])->all());
        $log = AuditLog::sole();
        $this->assertSame(['Discount bands', 'BK', 'no bands: discounted quotations are blocked', 'up to 10% → Sales Exec; up to 25% → Regional Manager; above → Sales Support'],
            [$log->kind, $log->target_label, $log->old['bands'], $log->new['bands']]);
    }

    public function test_the_matrix_follows_the_settings(): void
    {
        $this->as($this->admin)->put('/admin/settings/rm_msp_limit_percent', ['value' => '8'])->assertSessionHasNoErrors();
        $this->as($this->admin)->put('/admin/settings/tender_nsm_above', ['value' => '25000000'])->assertSessionHasNoErrors();
        $this->as($this->admin)->get('/admin/approvals')->assertInertia(fn (Assert $p) => $p->component('Admin/Matrix')
            ->where('rows', fn ($r) => collect($r)->contains('rule', 'A line more than 8% below MSP [D4]') && collect($r)->contains('rule', 'Above ₹2.5 Cr')));
    }

    public function test_the_catalog_shows_sap_prices_and_keeps_the_crms_fields(): void
    {
        SapItem::create(['item_code' => 'RW-4K', 'company' => 'HWPL', 'name' => 'ENDOCAM Logic 4K', 'principal_code' => 'RW', 'mrp' => 2000000, 'msp' => 1600000, 'gst_rate' => 5, 'product' => 'RW_LOGIC_4K']);
        SapItem::create(['item_code' => 'BK-X12', 'company' => 'HWPL', 'name' => 'X12C4 transducer', 'principal_code' => 'BK', 'mrp' => 900000, 'msp' => null]);
        $this->as($this->admin)->get('/admin/catalog')->assertInertia(fn (Assert $p) => $p->component('Admin/Catalog')->has('items', 2)
            ->where('items.1.gap', 20)->where('items.0.msp', null)->where('counts', ['noMsp' => 1, 'noGst' => 1, 'noProduct' => 1]));
        $this->as($this->admin)->get('/admin/catalog?only=no_msp')->assertInertia(fn (Assert $p) => $p->has('items', 1)->where('items.0.code', 'BK-X12'));
        $this->as($this->admin)->get('/admin/catalog?principal=RW')->assertInertia(fn (Assert $p) => $p->has('items', 1));
        $this->as($this->admin)->get('/admin/catalog?q=X12C4')->assertInertia(fn (Assert $p) => $p->has('items', 1));

        $this->as($this->admin)->put('/admin/catalog/BK-X12', ['gst_rate' => 12])->assertSessionHasErrors('gst_rate');
        $this->as($this->admin)->put('/admin/catalog/BK-X12', ['gst_rate' => 5, 'product' => 'MAGIC'])->assertSessionHasErrors('product');
        $this->as($this->admin)->put('/admin/catalog/BK-X12', ['gst_rate' => 5, 'product' => 'BK_ULTRASOUND', 'msp' => 1, 'mrp' => 1])->assertSessionHasNoErrors();
        $item = SapItem::find('BK-X12');
        $this->assertSame([5, 'BK_ULTRASOUND', null, '900000.00'], [$item->gst_rate, $item->product, $item->msp, (string) $item->mrp], 'MRP and MSP stay SAP\'s');
        $this->assertSame(['Product', 'BK-X12 · X12C4 transducer'], [AuditLog::sole()->kind, AuditLog::sole()->target_label]);
        $this->as($this->admin)->put('/admin/catalog/NOPE', ['gst_rate' => 5])->assertNotFound();
    }

    public function test_settings_override_the_defaults_and_are_audited(): void
    {
        $this->assertSame(30, config('crm.quote_valid_days'));
        $this->as($this->admin)->put('/admin/settings/quote_valid_days', ['value' => 'thirty'])->assertSessionHasErrors(['value' => 'A whole number.']);
        $this->as($this->admin)->put('/admin/settings/quote_valid_days', ['value' => '45'])->assertSessionHasNoErrors();
        $this->assertSame(45, config('crm.quote_valid_days'));
        $this->as($this->admin)->put('/admin/settings/tender_reminder_days', ['value' => '5,1'])->assertSessionHasNoErrors();
        $this->as($this->admin)->put('/admin/settings/travel_rate_per_km', ['value' => '6.5'])->assertSessionHasNoErrors();
        $this->as($this->admin)->put('/admin/settings/sap_db_password', ['value' => 'x'])->assertNotFound();

        // the next request (a new process) reads them back from the database
        config(['crm.quote_valid_days' => 30, 'crm.tender_reminder_days' => [3, 1, 0], 'crm.travel_rate_per_km' => null]);
        Cache::flush();
        Settings::apply();
        $this->assertSame([45, [5, 1], 6.5], [config('crm.quote_valid_days'), config('crm.tender_reminder_days'), config('crm.travel_rate_per_km')]);

        $this->as($this->admin)->get('/admin/settings')->assertInertia(fn (Assert $p) => $p->component('Admin/Settings')
            ->where('settings', fn ($s) => collect($s)->firstWhere('key', 'quote_valid_days')['value'] === '45' && collect($s)->firstWhere('key', 'quote_valid_days')['default'] === '30'
                && collect($s)->firstWhere('key', 'quote_valid_days')['changed'] && ! collect($s)->firstWhere('key', 'library_max_mb')['changed']
                && collect($s)->firstWhere('key', 'tender_reminder_days')['value'] === '5,1'));
        $log = AuditLog::where('target_label', 'Quotation valid for')->sole();
        $this->assertSame([30, 45], [$log->old['value'], $log->new['value']]);

        // back to the default
        $this->as($this->admin)->put('/admin/settings/quote_valid_days', ['reset' => true])->assertSessionHasNoErrors();
        $this->assertSame(30, config('crm.quote_valid_days'));
        $this->assertSame('reset to default', AuditLog::latest('id')->first()->action);
        Cache::flush();
        config(['crm.quote_valid_days' => 30]);
        Settings::apply();
        $this->assertSame(30, config('crm.quote_valid_days'));
    }
}
