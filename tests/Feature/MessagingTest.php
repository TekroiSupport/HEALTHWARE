<?php

namespace Tests\Feature;

use App\Domain\Identity\Role;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Messaging\CloudWhatsAppSender;
use App\Messaging\WhatsAppSender;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\DoctorConsent;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Notifications\Escalation;
use App\Services\Messenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MessagingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $exec;

    private Doctor $doctor;

    private MessageTemplate $followUp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->role(Role::Admin)->create(['name' => 'Sys Admin', 'email' => 'admin@example.com', 'mobile' => '+919800000001']);
        $this->exec = User::factory()->role(Role::Exec)->create(['email' => 'anand@example.com', 'mobile' => '+919800000002']);
        $this->doctor = Doctor::forceCreate(['company' => 'HWPL', 'name' => 'Dr. Kavitha', 'specialty' => 'UROLOGY', 'mobile' => '+91 98765 43210', 'email' => 'kavitha@example.com']);
        $this->followUp = MessageTemplate::forceCreate([
            'company' => 'HWPL', 'code' => 'quote_follow_up', 'title' => 'Quotation follow-up', 'channel' => 'whatsapp', 'purpose' => 'customer',
            'body' => 'Dear {{doctor}}, following up on quotation {{quote}}. {{exec}}', 'provider_name' => 'quote_follow_up', 'language' => 'en', 'active' => true,
        ]);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession([EnsureTwoFactorPassed::SESSION_KEY => true]);
    }

    private function consent(string $channel, bool $granted): void
    {
        DoctorConsent::create(['doctor_id' => $this->doctor->id, 'channel' => $channel, 'granted' => $granted, 'source' => 'WRITTEN', 'recorded_at' => now()]);
    }

    public function test_a_customer_message_needs_consent_and_an_approved_template_and_is_logged(): void
    {
        $messenger = app(Messenger::class);
        $vars = ['doctor' => 'Dr. Kavitha', 'quote' => 'QT-1187 v2', 'exec' => 'Anand'];
        try {
            $messenger->toDoctor($this->exec, $this->doctor, 'whatsapp', 'quote_follow_up', $vars);
            $this->fail('sent without consent');
        } catch (ValidationException $e) {
            $this->assertSame(['channel'], array_keys($e->errors()));
        }

        $this->consent('whatsapp', true);
        try {
            $messenger->toDoctor($this->exec, $this->doctor, 'whatsapp', 'quote_follow_up', [...$vars, 'quote' => '']);
            $this->fail('sent with a value missing');
        } catch (ValidationException $e) {
            $this->assertSame(['template' => ['Fill in: quote.']], $e->errors());
        }

        // the queue is synchronous in tests: the log driver "sends" it at once
        $m = $messenger->toDoctor($this->exec, $this->doctor, 'whatsapp', 'quote_follow_up', $vars, $this->doctor);
        $m->refresh();
        $this->assertSame('sent', $m->status);
        $this->assertSame('919876543210', $m->address);
        $this->assertSame('Dear Dr. Kavitha, following up on quotation QT-1187 v2. Anand', $m->body);
        $this->assertSame(['Dr. Kavitha', 'QT-1187 v2', 'Anand'], $m->params);
        $this->assertStringStartsWith('log-', $m->provider_ref);
        $this->assertSame([$this->exec->id, 'doctor', $this->doctor->id], [$m->sent_by, $m->recipient_type, $m->recipient_id]);

        // withdrawn consent stops the next one; a switched-off template too
        $this->consent('whatsapp', false);
        $this->expectException(ValidationException::class);
        $messenger->toDoctor($this->exec, $this->doctor, 'whatsapp', 'quote_follow_up', $vars);
    }

    public function test_the_whatsapp_business_driver_and_its_delivery_callbacks(): void
    {
        config(['services.whatsapp.app_secret' => 'app-secret', 'services.whatsapp.verify_token' => 'verify-me']);
        $this->app->instance(WhatsAppSender::class, new CloudWhatsAppSender('https://graph.example.test', 'v21.0', '1234', 'token'));
        Http::fake([
            'graph.example.test/v21.0/1234/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.OK']]])
                ->push(['error' => ['message' => '(#132001) Template name does not exist in the translation']], 400),
        ]);
        $this->consent('whatsapp', true);
        $vars = ['doctor' => 'Dr. Kavitha', 'quote' => 'QT-1', 'exec' => 'Anand'];

        $ok = app(Messenger::class)->toDoctor($this->exec, $this->doctor, 'whatsapp', 'quote_follow_up', $vars)->refresh();
        $this->assertSame(['sent', 'wamid.OK'], [$ok->status, $ok->provider_ref]);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer token') && $r['to'] === '919876543210' && $r['template']['name'] === 'quote_follow_up'
            && $r['template']['components'][0]['parameters'][1] === ['type' => 'text', 'text' => 'QT-1']);

        // refused outright: failed at once, not retried
        $bad = app(Messenger::class)->toDoctor($this->exec, $this->doctor, 'whatsapp', 'quote_follow_up', $vars)->refresh();
        $this->assertSame('failed', $bad->status);
        $this->assertStringContainsString('Template name does not exist', $bad->error);

        // the provider checks the address, then posts signed statuses
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=42')->assertForbidden();
        $this->get('/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=42')->assertOk()->assertSee('42');
        $payload = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.OK', 'status' => 'read', 'timestamp' => (string) now()->timestamp]]]]]]]]);
        $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad'], $payload)->assertForbidden();
        $this->assertSame('sent', $ok->refresh()->status);
        $this->call('POST', '/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'app-secret')], $payload)->assertOk();
        $ok->refresh();
        $this->assertSame('read', $ok->status);
        $this->assertNotNull($ok->delivered_at);
    }

    public function test_notifications_also_go_by_email_and_whatsapp_to_people_who_chose_them(): void
    {
        $notify = fn () => $this->exec->notify(new Escalation('Quotation waiting 24 h', 'QT-1187 v2 · Sunrise', '/approvals'));

        $notify();
        $this->assertSame(0, Message::count());   // nobody asked: in the app only
        $this->assertSame(1, $this->exec->notifications()->count());

        $this->as($this->exec)->get('/my-notifications')->assertInertia(fn (Assert $p) => $p->component('Notifications/Settings')
            ->where('email', ['on' => false, 'address' => 'anand@example.com', 'available' => true])
            ->where('whatsapp.available', false)->has('recent', 1));
        $this->as($this->exec)->put('/my-notifications', ['email' => true, 'whatsapp' => true])->assertSessionHas('status');
        $notify();
        // the WhatsApp staff template is not approved yet: email only
        $this->assertSame(['email'], Message::pluck('channel')->all());
        $email = Message::first();
        $this->assertSame(['sent', 'anand@example.com', 'Quotation waiting 24 h'], [$email->status, $email->address, $email->subject]);
        $this->assertStringContainsString(url('/approvals'), $email->body);

        MessageTemplate::where('code', 'staff_notification')->update(['active' => true]);
        $notify();
        $wa = Message::where('channel', 'whatsapp')->sole();
        $this->assertSame(['919800000002', ['Quotation waiting 24 h', 'QT-1187 v2 · Sunrise', url('/approvals')]], [$wa->address, $wa->params]);

        // no mobile, no WhatsApp
        $this->exec->update(['mobile' => null, 'notify_email' => false, 'notify_whatsapp' => false]);
        $this->as($this->exec)->put('/my-notifications', ['email' => false, 'whatsapp' => true])->assertSessionHasErrors('whatsapp');
        $this->assertFalse($this->exec->refresh()->notify_email);   // nothing saved
    }

    public function test_admin_keeps_the_templates_and_sees_the_log(): void
    {
        $this->as($this->exec)->get('/admin/messages')->assertForbidden();
        $this->as($this->exec)->post('/admin/messages/templates', [])->assertForbidden();

        $this->as($this->admin)->post('/admin/messages/templates', ['code' => 'Bad Code', 'title' => 'X', 'channel' => 'email', 'purpose' => 'customer', 'body' => 'Hi', 'language' => 'en'])
            ->assertSessionHasErrors(['code', 'subject']);
        $this->as($this->admin)->post('/admin/messages/templates', [
            'code' => 'quote_mail', 'title' => 'Quotation by email', 'channel' => 'email', 'purpose' => 'customer',
            'subject' => 'Quotation {{quote}}', 'body' => 'Dear {{doctor}}, please find quotation {{quote}}.', 'language' => 'en',
        ])->assertSessionHas('status');
        $t = MessageTemplate::where('code', 'quote_mail')->sole();
        $this->assertFalse($t->active);

        $this->as($this->admin)->put("/admin/messages/templates/{$t->id}/approval", ['active' => true]);
        $this->assertTrue($t->refresh()->active);
        $this->assertSame($this->admin->id, $t->approved_by);

        // changing the text needs approving again; the code and channel never change
        $this->as($this->admin)->put("/admin/messages/templates/{$t->id}", [
            'code' => 'other', 'title' => 'Quotation by email', 'channel' => 'whatsapp', 'purpose' => 'customer',
            'subject' => 'Quotation {{quote}}', 'body' => 'Dear {{doctor}}, quotation {{quote}} is attached.', 'language' => 'en',
        ])->assertSessionHas('status', 'Quotation by email saved. The text changed, so approve it again.');
        $t->refresh();
        $this->assertSame(['quote_mail', 'email', false, null], [$t->code, $t->channel, $t->active, $t->approved_by]);
        $this->assertSame(['added', 'approved', 'changed'], AuditLog::where('kind', 'Message template')->orderBy('id')->pluck('action')->all());

        // a test goes to the Admin, with the placeholders' names as values
        $this->as($this->admin)->post("/admin/messages/templates/{$t->id}/test")->assertSessionHas('status', 'Test sent to admin@example.com. Its status shows in the log below.');
        $test = Message::sole();
        $this->assertSame(['Quotation [quote]', 'Dear [doctor], quotation [quote] is attached.', 'sent'], [$test->subject, $test->body, $test->status]);

        $this->as($this->admin)->get('/admin/messages?channel=email')->assertInertia(fn (Assert $p) => $p->component('Admin/Messages')->where('tab', 'messages')
            ->where('driver', 'log')->has('templates', 5)->has('log', 1)->where('log.0.to', 'Sys Admin')->where('log.0.statusLabel', 'Sent')
            ->where('counts', ['sent' => 1, 'failed' => 0, 'queued' => 0]));
        $this->as($this->admin)->get('/admin/messages?channel=whatsapp')->assertInertia(fn (Assert $p) => $p->has('log', 0));
        $this->as($this->admin)->get('/admin/messages?q=nobody')->assertInertia(fn (Assert $p) => $p->has('log', 0));
    }

    public function test_dealers_choose_too(): void
    {
        $dealer = User::factory()->role(Role::Dealer)->create(['email' => 'dealer@example.com']);
        $this->as($dealer)->get('/my-notifications')->assertOk();
    }
}
