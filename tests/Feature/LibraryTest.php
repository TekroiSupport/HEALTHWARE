<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\DoctorConsent;
use App\Models\LibraryDownload;
use App\Models\LibraryItem;
use App\Models\LibraryShare;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LibraryTest extends TestCase
{
    use RefreshDatabase;

    private User $support;

    private User $marketing;

    private User $admin;

    private User $exec;

    private User $execPune;

    private User $cae;

    private User $dealer;

    private Doctor $kavitha;

    private Doctor $ruby;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Lookup::seedDefaults();
        Principal::seedDefaults();

        $south = Region::create(['name' => 'South']);
        $west = Region::create(['name' => 'West']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $pune = Cluster::create(['region_id' => $west->id, 'name' => 'Pune']);
        $nsm = User::factory()->role(Role::Nsm)->create();
        $rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id]);
        $rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $rm->id, 'name' => 'Anand Rao']);
        $this->exec->clusters()->attach($hyd);
        $this->execPune = User::factory()->role(Role::Exec)->create(['manager_id' => $nsm->id]);
        $this->execPune->clusters()->attach($pune);
        $this->support = User::factory()->role(Role::Support)->create(['name' => 'Kavya Shah']);
        $this->marketing = User::factory()->role(Role::Marketing)->create();
        $this->admin = User::factory()->role(Role::Admin)->create();
        $this->cae = User::factory()->role(Role::ClinicalApps)->create(['manager_id' => $rm->id]);
        $this->dealer = User::factory()->role(Role::Dealer)->create(['manager_id' => $rm->id, 'dealer_card_code' => 'C07554']);

        $acc = fn (string $n, Cluster $c) => Account::forceCreate(['company' => 'HWPL', 'name' => $n, 'classification' => 'CORPORATE', 'address' => 'x', 'city' => $c->name, 'cluster_id' => $c->id]);
        $this->kavitha = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Kavitha Reddy', 'specialty' => 'UROLOGY', 'mobile' => '+919848012345', 'email' => 'kavitha@example.org']);
        $this->kavitha->accounts()->attach($acc('Sunrise', $hyd), ['is_primary' => true]);
        $this->ruby = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Mehta', 'specialty' => 'UROLOGY', 'mobile' => '+919822000000']);
        $this->ruby->accounts()->attach($acc('Ruby Hall', $pune), ['is_primary' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function add(User $by, string $type, string $title, array $o = [])
    {
        return $this->as($by)->post('/library', [
            'type' => $type, 'title' => $title, 'principal_id' => Principal::where('code', 'RW')->value('id'), 'product' => 'RW_LOGIC_4K',
            'languages' => ['EN', 'HI'], 'version' => 'v1', 'file' => UploadedFile::fake()->create(str_replace(' ', '-', $title).'.pdf', 300, 'application/pdf'), ...$o,
        ]);
    }

    private function item(string $title): LibraryItem
    {
        return LibraryItem::where('title', $title)->sole();
    }

    private function titles(User $u, string $query = ''): array
    {
        return array_column($this->as($u)->get('/library'.$query)->viewData('page')['props']['items'], 'title');
    }

    public function test_the_library_is_kept_by_admin_marketing_and_sales_support(): void
    {
        $this->add($this->support, 'BROCHURE', 'Logic 4K brochure')->assertRedirect()->assertSessionHasNoErrors();
        $i = $this->item('Logic 4K brochure');
        $this->assertSame(['BROCHURE', ['EN', 'HI'], 'v1'], [$i->type, $i->languages, $i->current->version]);
        Storage::disk('local')->assertExists($i->current->file_path);
        $this->add($this->admin, 'PRICE_LIST', 'RW price list Nov 2026')->assertSessionHasNoErrors(); // not a sales write: Admin keeps the Library
        $this->add($this->marketing, 'TRAINING', 'Logic 4K training')->assertSessionHasNoErrors();
        $this->add($this->exec, 'BROCHURE', 'Mine')->assertForbidden();
        $this->add($this->dealer, 'BROCHURE', 'Mine')->assertForbidden();

        // dropdowns, not free text; files only of the known kinds and size
        $this->add($this->support, 'MEMO', 'X')->assertSessionHasErrors('type');
        $this->add($this->support, 'BROCHURE', 'X', ['languages' => ['KLINGON']])->assertSessionHasErrors('languages.0');
        $this->add($this->support, 'BROCHURE', 'X', ['languages' => []])->assertSessionHasErrors('languages');
        $this->add($this->support, 'BROCHURE', 'X', ['file' => UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload')])->assertSessionHasErrors('file');
        config(['crm.library_max_mb' => 1]);
        $this->add($this->support, 'BROCHURE', 'X', ['file' => UploadedFile::fake()->create('big.pdf', 2048, 'application/pdf')])->assertSessionHasErrors('file');

        // a new version: everyone opens it, earlier ones stay listed; a label is used once
        $this->as($this->support)->post("/library/{$i->id}/versions", ['version' => 'V1', 'file' => UploadedFile::fake()->create('b.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors(['version' => 'Version V1 is already there.']);
        $this->as($this->support)->post("/library/{$i->id}/versions", ['version' => 'v2', 'notes' => 'New prices page', 'file' => UploadedFile::fake()->create('b2.pdf', 20, 'application/pdf')])
            ->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/library/{$i->id}/versions", ['version' => 'v3', 'file' => UploadedFile::fake()->create('b3.pdf', 20, 'application/pdf')])->assertForbidden();
        $this->as($this->exec)->get("/library/{$i->id}")->assertInertia(fn (Assert $p) => $p->component('Library/Show')->where('item.version', 'v2')
            ->where('item.versions.0.current', true)->where('item.versions.1.version', 'v1')->where('item.versions.0.notes', 'New prices page')
            ->where('item.languages', 'English, Hindi')->where('item.principal', 'Richard Wolf')->where('canManage', false)->where('canShare', true));

        // retired: gone for everyone but those who keep it
        $this->as($this->exec)->post("/library/{$i->id}/retire")->assertForbidden();
        $this->as($this->support)->post("/library/{$i->id}/retire", ['retire' => true])->assertSessionHasNoErrors();
        $this->assertNotContains('Logic 4K brochure', $this->titles($this->exec));
        $this->as($this->exec)->get("/library/{$i->id}")->assertNotFound();
        $this->assertContains('Logic 4K brochure', $this->titles($this->support));
        $this->as($this->support)->post("/library/{$i->id}/retire", ['retire' => false]);
        $this->assertContains('Logic 4K brochure', $this->titles($this->exec));
    }

    public function test_each_role_sees_its_part_of_the_library(): void
    {
        foreach ([['BROCHURE', 'Brochure'], ['PRICE_LIST', 'Price list with MSP'], ['COMPETITOR_SHEET', 'vs Storz'], ['CLINICAL_PAPER', 'J Urol 2025'],
            ['DEALER_PRICE_LIST', 'Dealer transfer prices'], ['TENDER_TEMPLATE', 'GeM tender template'], ['TRAINING', 'Training deck']] as [$t, $title]) {
            $this->add($this->support, $t, $title);
        }
        $all = ['Brochure', 'Price list with MSP', 'vs Storz', 'J Urol 2025', 'Dealer transfer prices', 'GeM tender template', 'Training deck'];
        $this->assertEqualsCanonicalizing($all, $this->titles($this->support));
        $this->assertEqualsCanonicalizing(['Brochure', 'Price list with MSP', 'vs Storz', 'J Urol 2025', 'GeM tender template', 'Training deck'], $this->titles($this->exec));
        $this->assertEqualsCanonicalizing(['Brochure', 'J Urol 2025', 'Training deck'], $this->titles($this->cae));
        $this->assertEqualsCanonicalizing(['Brochure', 'J Urol 2025', 'Dealer transfer prices', 'Training deck'], $this->titles($this->dealer));

        // and cannot open or pin what they don't see, even by its number
        $price = $this->item('Price list with MSP');
        $this->as($this->dealer)->get("/library/{$price->id}/file")->assertNotFound();
        $this->as($this->dealer)->post("/library/{$price->id}/pin")->assertNotFound();
        $this->as($this->cae)->get("/library/{$price->id}")->assertNotFound();
        $this->as($this->exec)->get('/library/'.$this->item('Dealer transfer prices')->id.'/file')->assertNotFound();
        // dealers reach the Library from their portal, but nothing else of the app
        $this->as($this->dealer)->get('/library')->assertOk();
        $this->as($this->dealer)->get('/library/doctors?q=Kav')->assertForbidden();

        // filters and chips
        $this->assertSame(['vs Storz'], $this->titles($this->exec, '?type=COMPETITOR_SHEET'));
        $this->assertSame(['J Urol 2025'], $this->titles($this->exec, '?q=urol'));
        $this->assertEqualsCanonicalizing(['Brochure', 'J Urol 2025', 'Training deck'], $this->titles($this->cae, '?type=PRICE_LIST'), 'a type the role cannot see is ignored');
        $this->as($this->cae)->get('/library')->assertInertia(fn (Assert $p) => $p->where('chips', fn ($c) => collect($c)->pluck('code')->all() === ['BROCHURE', 'CLINICAL_PAPER', 'TRAINING'])
            ->where('visibleCount', 3)->where('canManage', false)->where('options', null));
    }

    public function test_opening_counts_downloads_and_pins_keep_items_on_the_phone(): void
    {
        $this->add($this->support, 'SPEC_SHEET', 'Logic 4K spec sheet');
        $i = $this->item('Logic 4K spec sheet');
        $this->as($this->exec)->get("/library/{$i->id}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->as($this->cae)->get("/library/{$i->id}/file")->assertOk();
        $this->as($this->exec)->get("/library/{$i->id}/file?offline=1")->assertOk(); // the phone's copy: not counted
        $this->assertSame(2, LibraryDownload::count());
        // an earlier version still opens
        $v1 = $i->current_version_id;
        $this->as($this->support)->post("/library/{$i->id}/versions", ['version' => 'v2', 'file' => UploadedFile::fake()->create('s2.pdf', 20, 'application/pdf')]);
        $this->as($this->exec)->get("/library/{$i->id}/file?version={$v1}")->assertOk();
        $this->as($this->exec)->get("/library/{$i->id}/file?version=999")->assertNotFound();

        $this->as($this->exec)->post("/library/{$i->id}/pin")->assertSessionHasNoErrors();
        $this->as($this->exec)->post("/library/{$i->id}/pin"); // twice is fine
        $current = $i->fresh()->current_version_id;
        $this->as($this->exec)->get('/library')->assertInertia(fn (Assert $p) => $p->where('items.0.pinned', true)->where('items.0.downloads', 3)
            ->where('pins', [['url' => "/library/{$i->id}/file", 'version' => $current]]));
        $this->as($this->cae)->get('/library')->assertInertia(fn (Assert $p) => $p->where('pins', [])->where('items.0.pinned', false));
        $this->as($this->exec)->delete("/library/{$i->id}/pin");
        $this->as($this->exec)->get('/library')->assertInertia(fn (Assert $p) => $p->where('pins', []));
        // pinned items come first
        $this->add($this->support, 'BROCHURE', 'Newer brochure');
        $this->as($this->exec)->post("/library/{$i->id}/pin");
        $this->assertSame('Logic 4K spec sheet', $this->titles($this->exec)[0]);
    }

    public function test_sharing_with_a_doctor_needs_consent_and_the_link_expires(): void
    {
        $this->add($this->support, 'CLINICAL_PAPER', 'BJU Int 2024 · Logic 4K');
        $this->add($this->support, 'PRICE_LIST', 'RW price list');
        $paper = $this->item('BJU Int 2024 · Logic 4K');
        $share = fn (User $u, LibraryItem $i, Doctor $d, string $ch) => $this->as($u)->post("/library/{$i->id}/share", ['doctor_id' => $d->id, 'channel' => $ch]);

        // no consent yet
        $share($this->exec, $paper, $this->kavitha, 'whatsapp')->assertSessionHasErrors(['channel' => 'The doctor has not agreed to WhatsApp. Record their consent first.']);
        $this->as($this->exec)->get('/library/doctors?q=Kav')->assertJson([['name' => 'Dr. Kavitha Reddy', 'whatsapp' => false, 'email' => false, 'sub' => 'Sunrise']]);
        DoctorConsent::create(['doctor_id' => $this->kavitha->id, 'channel' => 'whatsapp', 'granted' => true, 'source' => 'WRITTEN', 'recorded_at' => now()->subDay()]);
        $this->as($this->exec)->get('/library/doctors?q=Kav')->assertJson([['whatsapp' => true, 'email' => false]]);
        $this->as($this->exec)->get('/library/doctors?q=Meh')->assertExactJson([]); // another region's doctor

        $share($this->exec, $this->item('RW price list'), $this->kavitha, 'whatsapp')->assertSessionHasErrors(['item' => 'This kind of item is for Healthware only and is never shared.']);
        $share($this->exec, $paper, $this->kavitha, 'email')->assertSessionHasErrors('channel');
        $share($this->exec, $paper, $this->ruby, 'whatsapp')->assertNotFound();
        $share($this->admin, $paper, $this->kavitha, 'whatsapp')->assertForbidden();
        $share($this->support, $paper, $this->kavitha, 'whatsapp')->assertSessionHasNoErrors(); // Sales Support may share too

        Carbon::setTestNow(now());
        $res = $share($this->exec, $paper, $this->kavitha, 'whatsapp')->assertSessionHasNoErrors();
        $s = LibraryShare::where('shared_by', $this->exec->id)->sole();
        $shared = session('shared');
        $this->assertSame(['Dr. Kavitha Reddy', 'whatsapp'], [$shared['doctor'], $shared['channel']]);
        $this->assertStringStartsWith('https://wa.me/919848012345?text=', $shared['open']);
        $this->assertStringContainsString('/s/'.$s->token, $shared['message']);
        $this->assertSame(now()->addDays(14)->toDateTimeString(), $s->expires_at->toDateTimeString());

        // the doctor opens it without signing in; it counts, against the share
        auth()->logout();
        $this->get('/s/'.$s->token)->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        $this->assertSame(1, LibraryDownload::where('library_share_id', $s->id)->whereNull('user_id')->count());
        $this->get('/s/'.str_repeat('a', 48))->assertNotFound();
        // a new version does not change what was sent
        $this->as($this->support)->post("/library/{$paper->id}/versions", ['version' => 'v2', 'file' => UploadedFile::fake()->create('p2.pdf', 5, 'application/pdf')]);
        $this->assertSame($s->library_version_id, LibraryShare::find($s->id)->library_version_id);
        // the Exec sees their own shares; Sales Support sees all
        $this->as($this->exec)->get("/library/{$paper->id}")->assertInertia(fn (Assert $p) => $p->has('shares', 1)->where('shares.0.opened', 1)->where('shares.0.channel', 'WhatsApp'));
        $this->as($this->support)->get("/library/{$paper->id}")->assertInertia(fn (Assert $p) => $p->has('shares', 2));

        auth()->logout();
        Carbon::setTestNow(now()->addDays(15));
        $this->get('/s/'.$s->token)->assertStatus(410);
        Carbon::setTestNow(now()->subDays(15));
        $this->as($this->support)->post("/library/{$paper->id}/retire", ['retire' => true]);
        auth()->logout();
        $this->get('/s/'.$s->token)->assertStatus(410); // retired: links stop working
    }
}
