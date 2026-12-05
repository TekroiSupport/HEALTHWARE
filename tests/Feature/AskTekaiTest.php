<?php

namespace Tests\Feature;

use App\Ai\AskRouter;
use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Cluster;
use App\Models\Demo;
use App\Models\DemoUnit;
use App\Models\FollowUpDraft;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\User;
use App\Sap\SapSales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class AskTekaiTest extends TestCase
{
    use RefreshDatabase;

    private User $exec;

    private User $rm;

    public bool $sapDown = false;

    /** @var list<string> what the AI was sent */
    public array $routed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $this->rm = User::factory()->role(Role::Rm)->create(['name' => 'Meera']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand', 'sap_slp_code' => 173]);
        $this->exec->clusters()->attach($hyd);
        $acc = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id,
            'owner_id' => $this->exec->id, 'sap_card_code' => 'C07185']);
        $rw = Principal::where('code', 'RW')->value('id');
        $opp = fn (string $title, string $stage, string $close) => Opportunity::forceCreate(['company' => 'HWPL', 'title' => $title, 'account_id' => $acc->id, 'principal_id' => $rw,
            'stage' => $stage, 'expected_value' => 1000000, 'expected_close_on' => $close, 'source' => 'WEBSITE', 'owner_id' => $this->exec->id]);
        $tower = $opp('Tower', 'D', '2026-12-31');
        $opp('Laser', 'A', '2026-11-30');
        $opp('Won', 'F', '2026-10-31');
        QuoteVersion::create(['opportunity_id' => $tower->id, 'quote_no' => 'QT-1', 'version' => 1, 'category' => 'PI', 'status' => 'ISSUED', 'total_net' => 900000, 'valid_until' => '2026-12-20']);
        QuoteVersion::create(['opportunity_id' => $tower->id, 'quote_no' => 'QT-1', 'version' => 2, 'category' => 'DQ', 'status' => 'PENDING', 'total_net' => 850000,
            'lines_below_msp' => 2, 'route_summary' => 'RM → NSM', 'submitted_at' => now()->subHours(3), 'route' => ['steps' => ['RM', 'NSM']]]);
        $act = fn (string $subject, string $at, string $status = 'PLANNED', ?string $done = null, string $type = 'CALL') => Activity::forceCreate(['company' => 'HWPL', 'type' => $type, 'subject' => $subject,
            'starts_at' => $at, 'status' => $status, 'completed_at' => $done, 'account_id' => $acc->id, 'opportunity_id' => $tower->id, 'owner_id' => $this->exec->id]);
        $act('Call Dr. Rao', '2026-12-12 11:00:00');
        $act('Visit Sunrise', '2026-12-15 15:00:00');
        FollowUpDraft::create(['company' => 'HWPL', 'opportunity_id' => $tower->id, 'owner_id' => $this->exec->id, 'kind' => 'call', 'subject' => 'S', 'message' => 'M', 'facts' => [], 'days_quiet' => 9]);
        $unit = DemoUnit::forceCreate(['company' => 'HWPL', 'serial' => 'US-1', 'model' => 'bk5000', 'location' => 'Hyderabad']);
        Demo::forceCreate(['company' => 'HWPL', 'demo_no' => 'DM-7', 'opportunity_id' => $tower->id, 'account_id' => $acc->id, 'unit_id' => $unit->id, 'requested_by' => $this->exec->id,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-03', 'booked_ends_on' => '2026-12-03', 'site' => 'OT 2', 'reason' => 'x', 'status' => 'CLOSED']);
        Demo::forceCreate(['company' => 'HWPL', 'demo_no' => 'DM-6', 'opportunity_id' => $tower->id, 'account_id' => $acc->id, 'unit_id' => $unit->id, 'requested_by' => $this->exec->id,
            'starts_on' => '2026-11-10', 'ends_on' => '2026-11-12', 'booked_ends_on' => '2026-11-12', 'site' => 'OT 2', 'reason' => 'x', 'status' => 'CLOSED']);
        $act('Called after the November demo', '2026-11-14 10:00:00', 'COMPLETED', '2026-11-14 10:30:00');

        $test = $this;
        $this->app->instance(SapSales::class, new class($test) extends SapSales
        {
            public function __construct(private readonly AskTekaiTest $t) {}

            public function openInvoices(?array $cards): array
            {
                if ($this->t->sapDown) {
                    throw new RuntimeException('down');
                }

                return [['card' => 'C07185', 'customer' => 'Sunrise', 'docNum' => 700, 'due' => '2026-08-01', 'balance' => 4500000.0]];
            }

            public function lines(string $kind, string $from, string $to, ?array $slpCodes, ?array $firms, int $limit = 5000): array
            {
                return $kind === 'billed' ? [['docNum' => 1, 'date' => '2026-12-02', 'card' => 'C07185', 'customer' => 'Sunrise', 'item' => 'X', 'name' => 'X', 'firm' => 15, 'slp' => 173,
                    'quantity' => 1.0, 'net' => 1250000.0, 'cost' => 0.0]] : [['docNum' => 2, 'date' => '2026-12-05', 'card' => 'C07185', 'customer' => 'Sunrise', 'item' => 'X', 'name' => 'X',
                        'firm' => 15, 'slp' => 173, 'quantity' => 1.0, 'net' => 250000.0, 'cost' => 0.0]];
            }
        });
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ask(string $q, ?User $who = null): array
    {
        return $this->as($who ?? $this->exec)->getJson('/ask/answer?q='.urlencode($q))->assertOk()->json();
    }

    public function test_each_question_from_the_persons_own_records(): void
    {
        $a = $this->ask('what should I follow up today');
        $this->assertSame(['Follow-ups due', ['1 follow-up draft waiting for you', 'Overdue 3 d: Call Dr. Rao · Sunrise', 'Today 15:00: Visit Sunrise'], '/follow-ups'],
            [$a['title'], $a['lines'], $a['link']['href']]);

        $this->assertSame(['QT-1 v2 · Sunrise · 2 lines below MSP · RM → NSM'], $this->ask('which lines are below MSP')['lines']);
        $this->assertSame(['DM-7 · Sunrise · bk5000 · ended 3 Dec, no follow-up for 12 days'], $this->ask('demos without follow-up')['lines']);
        $this->assertSame(['QT-1 v1 · Sunrise · valid until 20 Dec', '1 quotation waiting for approval'], $this->ask('quotations expiring')['lines']);
        $this->assertSame(['2 open, worth ₹20 L; 1 expected to close this month; 1 past their close date', 'Prospect: 1', 'Negotiation: 1'], $this->ask('how is my pipeline')['lines']);
        $this->assertSame(['Total ₹45 L across 1 customer (SAP, today)', 'Sunrise (C07185) · ₹45 L · oldest 136 days'], $this->ask('AR outstanding')['lines']);
        $this->assertSame(['Net revenue ₹10 L in December so far (SAP invoices less credit notes, before GST)'], $this->ask('revenue this month')['lines']);
        $this->assertSame(['Nothing is waiting for you.'], $this->ask('anything waiting for my approval?')['lines']);

        $help = $this->ask('what is the weather');
        $this->assertSame(['What I can answer', null], [$help['title'], $help['intent']]);
        $this->assertContains('AR outstanding', $help['examples']);
    }

    public function test_sap_down_and_roles_without_access_say_so(): void
    {
        $this->sapDown = true;
        $this->assertSame(['SAP could not be read just now: try again in a few minutes.'], $this->ask('AR outstanding')['lines']);
        $dealer = User::factory()->role(Role::Dealer)->create();
        $this->as($dealer)->getJson('/ask/answer?q=pipeline')->assertForbidden();
        $this->as($this->exec)->getJson('/ask/answer?q=')->assertStatus(422);
    }

    public function test_with_ai_on_it_only_picks_the_question(): void
    {
        $test = $this;
        $this->app->instance(AskRouter::class, new class($test) implements AskRouter
        {
            public function __construct(private readonly AskTekaiTest $t) {}

            public function route(string $question): ?string
            {
                $this->t->routed[] = $question;

                return 'pipeline';
            }
        });
        // a question the word patterns know does not go to the AI
        $this->assertSame('follow_ups', $this->ask('overdue')['intent']);
        $this->assertSame([], $this->routed);
        $a = $this->ask('where do I stand on deals?');
        $this->assertSame(['pipeline', 'Your pipeline'], [$a['intent'], $a['title']]);
        $this->assertSame(['where do I stand on deals?'], $this->routed);   // only the question, no data
    }

    public function test_the_phone_page(): void
    {
        $this->as($this->exec)->get('/ask')->assertInertia(fn (Assert $p) => $p->component('Ask/Index')->has('examples', 8));
    }
}
