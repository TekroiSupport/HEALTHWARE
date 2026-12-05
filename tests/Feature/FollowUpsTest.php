<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Ai\ClaudeJson;
use App\Ai\ClaudeWriter;
use App\Ai\FollowUpWriter;
use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Cluster;
use App\Models\Doctor;
use App\Models\DoctorConsent;
use App\Models\FollowUpDraft;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Opportunity;
use App\Models\Principal;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Models\User;
use App\Notifications\Escalation;
use App\Notifications\FollowUpsDrafted;
use App\Services\FollowUps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FollowUpsTest extends TestCase
{
    use RefreshDatabase;

    private User $rm;

    private User $exec;

    private User $admin;

    private Opportunity $tower;

    private Lead $lead;

    /** @var list<array{string, array<string, string>}> what the writer was asked */
    public array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:00:00');
        Lookup::seedDefaults();
        Principal::seedDefaults();
        $south = Region::create(['name' => 'South']);
        $hyd = Cluster::create(['region_id' => $south->id, 'name' => 'Hyderabad']);
        $nsm = User::factory()->role(Role::Nsm)->create();
        $this->rm = User::factory()->role(Role::Rm)->create(['manager_id' => $nsm->id, 'name' => 'Meera']);
        $this->rm->regions()->attach($south);
        $this->exec = User::factory()->role(Role::Exec)->create(['manager_id' => $this->rm->id, 'name' => 'Anand']);
        $this->exec->clusters()->attach($hyd);
        $this->admin = User::factory()->role(Role::Admin)->create();
        $account = Account::forceCreate(['company' => 'HWPL', 'name' => 'Sunrise', 'classification' => 'CORPORATE', 'address' => 'x', 'city' => 'Hyderabad', 'cluster_id' => $hyd->id, 'owner_id' => $this->exec->id]);
        $doctor = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Kavitha', 'specialty' => 'UROLOGY', 'mobile' => '+919876543210', 'email' => 'kavitha@example.com']);
        DoctorConsent::create(['doctor_id' => $doctor->id, 'channel' => 'whatsapp', 'granted' => true, 'source' => 'WRITTEN', 'recorded_at' => now()->subMonth()]);
        $rw = Principal::where('code', 'RW')->value('id');
        $opp = fn (string $title, string $stage, int $ago, ?int $doctorId = null) => Opportunity::forceCreate([
            'company' => 'HWPL', 'title' => $title, 'account_id' => $account->id, 'doctor_id' => $doctorId, 'principal_id' => $rw, 'stage' => $stage,
            'expected_value' => 100000, 'expected_close_on' => '2027-03-31', 'source' => 'WEBSITE', 'owner_id' => $this->exec->id, 'created_at' => now()->subDays($ago),
        ]);
        $this->tower = $opp('Endoscopy tower', 'D', 30, $doctor->id);
        $opp('Early talk', 'A', 10);                       // quiet 10 days, early stages wait 14
        $planned = $opp('Planned', 'C', 30);                 // something planned ahead
        $opp('Won', 'F', 60);                                // closed: never followed up
        Activity::forceCreate(['company' => 'HWPL', 'type' => 'CALL', 'subject' => 'Call', 'starts_at' => now()->addDay(), 'status' => 'PLANNED', 'opportunity_id' => $planned->id, 'owner_id' => $this->exec->id]);
        // the tower's last contact: a demo 9 days ago, with a next action
        Activity::forceCreate(['company' => 'HWPL', 'type' => 'DEMO', 'subject' => 'Demo at Sunrise', 'starts_at' => now()->subDays(9), 'status' => 'COMPLETED', 'completed_at' => now()->subDays(9),
            'outcome' => 'INTERESTED', 'next_action' => 'CALL', 'opportunity_id' => $this->tower->id, 'owner_id' => $this->exec->id]);
        QuoteVersion::create(['opportunity_id' => $this->tower->id, 'quote_no' => 'QT-1187', 'version' => 2, 'category' => 'PI', 'status' => 'ISSUED', 'total_net' => 900000, 'valid_until' => '2027-01-15']);
        $this->lead = Lead::create(['company' => 'HWPL', 'contact_name' => 'Dr. Rao', 'mobile' => '+919000000001', 'specialty' => 'UROLOGY', 'hospital_name' => 'Rao Clinic', 'city' => 'Hyderabad',
            'cluster_id' => $hyd->id, 'product_interest' => 'BK_ULTRASOUND', 'source' => 'WEBSITE', 'status' => 'ASSIGNED', 'owner_id' => $this->exec->id]);
        $this->lead->forceFill(['created_at' => now()->subDays(8)])->save();

        // the AI: writes WhatsApp messages, gives nothing for the rest
        $test = $this;
        $this->app->instance(FollowUpWriter::class, new class($test) implements FollowUpWriter
        {
            public function __construct(private readonly FollowUpsTest $test) {}

            public function write(string $kind, array $facts): ?array
            {
                $this->test->asked[] = [$kind, $facts];

                return $kind === 'whatsapp' ? ['subject' => 'Tower follow-up', 'message' => 'Dear Dr. Kavitha, following up on QT-1187 v2. Anand, Healthware'] : null;
            }

            public function isAi(): bool
            {
                return true;
            }
        });
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    public function test_quiet_records_get_one_draft_each_from_what_the_exec_may_see(): void
    {
        Notification::fake();
        $this->assertSame(['drafted' => 2, 'escalated' => 0], app(FollowUps::class)->run());

        $tower = FollowUpDraft::where('opportunity_id', $this->tower->id)->sole();
        $this->assertSame(['whatsapp', true, 'Tower follow-up', 9], [$tower->kind, $tower->by_ai, $tower->subject, $tower->days_quiet]);
        $this->assertSame('Dr. Kavitha', $tower->doctor->name);
        $this->assertSame([
            'Follow-up type' => 'WhatsApp message', 'Written by' => 'Anand', 'Customer' => 'Dr. Kavitha', 'Hospital' => 'Sunrise', 'City' => 'Hyderabad',
            'Record' => 'Opportunity: Endoscopy tower', 'Stage' => 'Negotiation', 'Product interest' => 'Richard Wolf', 'Expected close' => '31 Mar 2027',
            'Latest quotation' => 'QT-1187 v2 issued, valid until 15 Jan 2027', 'Days without contact' => '9', 'Last interaction' => '6 Dec: Demo at Sunrise (Interested)',
            'Pending action' => 'Call',
        ], $tower->facts);
        $this->assertStringNotContainsString('900000', json_encode($this->asked));   // no amounts, no MSP

        // the lead has no doctor with consent: a call reminder, the standard text since the AI gave none
        $lead = FollowUpDraft::where('lead_id', $this->lead->id)->sole();
        $this->assertSame(['call', false, null], [$lead->kind, $lead->by_ai, $lead->doctor_id]);
        $this->assertSame('Call Dr. Rao', $lead->subject);
        Notification::assertSentTo($this->exec, FollowUpsDrafted::class, fn ($n) => $n->count === 2);

        $this->as($this->exec)->get('/')->assertInertia(fn (Assert $p) => $p->where('followUps', 2));
        $this->as($this->exec)->get('/today')->assertInertia(fn (Assert $p) => $p->where('pack.waiting.followUps', 2));

        // a second night drafts nothing more while these wait
        $this->assertSame(0, app(FollowUps::class)->run()['drafted']);
    }

    public function test_the_exec_sends_from_their_own_whatsapp_or_from_healthware_and_the_next_follow_up_is_planned(): void
    {
        app(FollowUps::class)->run();
        $draft = FollowUpDraft::where('opportunity_id', $this->tower->id)->sole();

        $this->as($this->admin)->post("/follow-ups/{$draft->id}/send", ['message' => 'x', 'when' => '2026-12-22'])->assertForbidden();
        $this->as($this->rm)->post("/follow-ups/{$draft->id}/send", ['message' => 'x', 'when' => '2026-12-22'])->assertSessionHasErrors('draft');
        $this->as($this->exec)->post("/follow-ups/{$draft->id}/send", ['message' => 'Edited text', 'when' => '2026-12-15'])->assertSessionHasErrors('when');

        // no approved template: it opens in the Exec's WhatsApp, and is logged
        $this->as($this->exec)->post("/follow-ups/{$draft->id}/send", ['message' => 'Edited text', 'when' => '2026-12-22'])
            ->assertSessionHas('open', 'https://wa.me/919876543210?text=Edited%20text')
            ->assertSessionHas('status', 'Logged. Next follow-up planned for 22 Dec. Send it from your WhatsApp now.');
        $draft->refresh();
        $this->assertSame(['sent', 'Edited text', null], [$draft->status, $draft->message, $draft->message_id]);
        $done = Activity::find($draft->activity_id);
        $this->assertSame(['COMPLETED', 'FOLLOW_UP', 'WhatsApp message: Tower follow-up', 'Edited text'], [$done->status, $done->type, $done->subject, $done->remarks]);
        $next = Activity::find($draft->next_activity_id);
        $this->assertSame(['PLANNED', '2026-12-22 10:00'], [$next->status, $next->starts_at->format('Y-m-d H:i')]);
        $this->as($this->exec)->post("/follow-ups/{$draft->id}/send", ['message' => 'Again', 'when' => '2026-12-22'])->assertSessionHasErrors('draft');

        // with the template approved it goes from Healthware's number, through the message log
        MessageTemplate::where('code', 'follow_up_whatsapp')->update(['active' => true]);
        $again = FollowUpDraft::create(['company' => 'HWPL', 'opportunity_id' => $this->tower->id, 'owner_id' => $this->exec->id, 'doctor_id' => $this->tower->doctor_id,
            'kind' => 'whatsapp', 'subject' => 'S', 'message' => 'M', 'facts' => [], 'days_quiet' => 9]);
        $this->as($this->exec)->post("/follow-ups/{$again->id}/send", ['message' => 'From Healthware', 'when' => '2026-12-29'])
            ->assertSessionHas('status', 'Sent from Healthware. Next follow-up planned for 29 Dec.')->assertSessionMissing('open');
        $m = Message::sole();
        $this->assertSame(['sent', "Message from Anand, Healthware:\nFrom Healthware"], [$m->status, $m->body]);
        $this->assertSame($m->id, $again->refresh()->message_id);

        // consent withdrawn: nothing is sent or logged
        DoctorConsent::create(['doctor_id' => $this->tower->doctor_id, 'channel' => 'whatsapp', 'granted' => false, 'source' => 'WRITTEN', 'recorded_at' => now()]);
        $third = FollowUpDraft::create(['company' => 'HWPL', 'opportunity_id' => $this->tower->id, 'owner_id' => $this->exec->id, 'doctor_id' => $this->tower->doctor_id,
            'kind' => 'whatsapp', 'subject' => 'S', 'message' => 'M', 'facts' => [], 'days_quiet' => 9]);
        $this->as($this->exec)->post("/follow-ups/{$third->id}/send", ['message' => 'M', 'when' => '2026-12-29'])->assertSessionHasErrors('channel');
        $this->assertSame('pending', $third->refresh()->status);
    }

    public function test_a_call_is_planned_and_a_dismissal_needs_a_reason(): void
    {
        app(FollowUps::class)->run();
        $call = FollowUpDraft::where('lead_id', $this->lead->id)->sole();
        $this->as($this->exec)->post("/follow-ups/{$call->id}/send", ['subject' => 'Call Dr. Rao', 'message' => 'Ask about the budget', 'when' => '2026-12-15'])
            ->assertSessionHas('status', 'Planned for 15 Dec.');
        $a = Activity::find($call->refresh()->activity_id);
        $this->assertSame(['CALL', 'PLANNED', $this->lead->id, 'Ask about the budget'], [$a->type, $a->status, $a->lead_id, $a->remarks]);

        $tower = FollowUpDraft::where('opportunity_id', $this->tower->id)->sole();
        $this->as($this->exec)->post("/follow-ups/{$tower->id}/dismiss", ['dismiss_reason' => ''])->assertSessionHasErrors('dismiss_reason');
        $this->as($this->exec)->post("/follow-ups/{$tower->id}/dismiss", ['dismiss_reason' => 'Met her at the CME'])->assertSessionHas('status', 'Dismissed.');
        $this->assertSame(['dismissed', 'Met her at the CME'], [$tower->refresh()->status, $tower->dismiss_reason]);

        $this->as($this->exec)->get('/follow-ups')->assertInertia(fn (Assert $p) => $p->component('FollowUps/Index')->where('view', 'mine')->where('manages', false)
            ->has('drafts', 2)->where('drafts', fn ($d) => collect($d)->pluck('status')->sort()->values()->all() === ['dismissed', 'sent']
                && collect($d)->firstWhere('status', 'dismissed')['dismissReason'] === 'Met her at the CME'));
    }

    public function test_drafts_left_waiting_go_to_the_manager_once(): void
    {
        app(FollowUps::class)->run();
        Notification::fake();
        $this->travel(1)->days();
        $this->assertSame(0, app(FollowUps::class)->escalate(now()));
        $this->travel(1)->days();
        $this->assertSame(2, app(FollowUps::class)->escalate(now()));
        Notification::assertSentTo($this->rm, Escalation::class, fn ($n) => $n->body === 'Anand (2)' && $n->url === '/follow-ups?view=team');
        $this->assertSame(0, app(FollowUps::class)->escalate(now()));

        $this->as($this->rm)->get('/follow-ups?view=team')->assertInertia(fn (Assert $p) => $p->where('view', 'team')->where('manages', true)->where('pendingTeam', 2)
            ->has('drafts', 2)->where('drafts.0.owner', 'Anand')->where('drafts.0.escalated', true));
        // an Exec has no team view
        $this->as($this->exec)->get('/follow-ups?view=team')->assertInertia(fn (Assert $p) => $p->where('view', 'mine'));
    }

    public function test_the_claude_writer_falls_back_when_the_ai_cannot_be_reached(): void
    {
        $client = new AnthropicClient(apiKey: 'test', baseUrl: 'http://127.0.0.1:9', requestOptions: ['timeout' => 2.0, 'maxRetries' => 0]);
        $writer = new ClaudeWriter(new ClaudeJson($client, 'claude-opus-5-5'));
        $this->assertTrue($writer->isAi());
        $this->assertNull($writer->write('whatsapp', ['Customer' => 'Dr. K']));
    }
}
