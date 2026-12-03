<?php

namespace Tests\Unit\Domain;

use App\Domain\Messaging\MessageRules;
use PHPUnit\Framework\TestCase;

class MessageRulesTest extends TestCase
{
    public function test_addresses(): void
    {
        $this->assertSame('919876543210', MessageRules::mobile('+91 98765 43210'));
        $this->assertSame('919876543210', MessageRules::mobile('98765-43210'));
        $this->assertSame('919876543210', MessageRules::mobile('09876543210'));
        $this->assertSame('919876543210', MessageRules::mobile('919876543210'));
        $this->assertSame('971501234567', MessageRules::mobile('+971 50 123 4567'));
        $this->assertNull(MessageRules::mobile('+91 12345 67890'));   // not a mobile
        $this->assertNull(MessageRules::mobile('040 2345 6789'));     // a landline
        $this->assertNull(MessageRules::mobile(null));
        $this->assertSame('dr.k@example.com', MessageRules::email(' Dr.K@Example.com '));
        $this->assertNull(MessageRules::email('not an email'));
        $this->assertNull(MessageRules::email(null));
        $this->assertSame('919876543210', MessageRules::address('whatsapp', '9876543210'));
        $this->assertSame('a@b.in', MessageRules::address('email', 'a@b.in'));
    }

    public function test_placeholders_and_render(): void
    {
        $body = "Dear {{doctor}}, your quotation {{ quote }} is ready.\nRegards, {{exec}} ({{doctor}})";
        $this->assertSame(['doctor', 'quote', 'exec'], MessageRules::placeholders($body));
        $r = MessageRules::render($body, ['doctor' => 'Dr. K', 'quote' => "QT-1\n v2", 'exec' => '']);
        $this->assertSame("Dear Dr. K, your quotation QT-1 v2 is ready.\nRegards,  (Dr. K)", $r['text']);
        $this->assertSame(['Dr. K', 'QT-1 v2', ''], $r['params']);
        $this->assertSame(['exec'], $r['missing']);
        $this->assertSame(['text' => 'No placeholders', 'params' => [], 'missing' => []], MessageRules::render('No placeholders', []));
    }

    public function test_template_problems(): void
    {
        $ok = ['code' => 'quote_follow_up', 'channel' => 'whatsapp', 'purpose' => 'customer', 'body' => 'Dear {{doctor}}', 'provider_name' => 'quote_follow_up'];
        $this->assertSame([], MessageRules::templateProblems($ok));
        $this->assertSame(['code', 'channel', 'purpose', 'body'], array_keys(MessageRules::templateProblems(['code' => 'X', 'channel' => 'sms', 'purpose' => 'all', 'body' => ' '])));
        $this->assertArrayHasKey('body', MessageRules::templateProblems([...$ok, 'body' => 'Dear {{Doctor Name}}']));
        $this->assertArrayHasKey('provider_name', MessageRules::templateProblems([...$ok, 'provider_name' => 'Quote Follow-up']));
        $this->assertArrayHasKey('subject', MessageRules::templateProblems([...$ok, 'channel' => 'email', 'subject' => '']));
        $this->assertSame([], MessageRules::templateProblems([...$ok, 'channel' => 'email', 'subject' => 'Your quotation', 'provider_name' => null]));
        $staff = ['code' => 'staff_notification', 'channel' => 'whatsapp', 'purpose' => 'staff', 'body' => '{{title}} {{body}} {{link}}', 'provider_name' => 'crm_staff'];
        $this->assertSame([], MessageRules::templateProblems($staff));
        $this->assertArrayHasKey('body', MessageRules::templateProblems([...$staff, 'body' => '{{title}} {{doctor}}']));
    }

    public function test_customer_problems(): void
    {
        $t = ['channel' => 'whatsapp', 'purpose' => 'customer', 'active' => true];
        $this->assertSame([], MessageRules::customerProblems('whatsapp', true, '919876543210', $t));
        $this->assertSame(['channel' => 'The doctor has not agreed to WhatsApp. Record their consent first.'], MessageRules::customerProblems('whatsapp', false, '919876543210', $t));
        $this->assertSame(['channel' => 'The doctor has no valid mobile number.'], MessageRules::customerProblems('whatsapp', true, null, $t));
        $this->assertSame(['channel' => 'The doctor has no valid email address.'], MessageRules::customerProblems('email', true, null, [...$t, 'channel' => 'email']));
        $this->assertSame(['template' => 'That message template is not approved for use.'], MessageRules::customerProblems('whatsapp', true, '91', null));
        $this->assertSame(['template' => 'That message template is not approved for use.'], MessageRules::customerProblems('whatsapp', true, '91', [...$t, 'active' => false]));
        $this->assertSame(['template' => 'That template is not for Email messages to customers.'], MessageRules::customerProblems('email', true, 'a@b.in', $t));
        $this->assertSame(['template' => 'That template is not for WhatsApp messages to customers.'], MessageRules::customerProblems('whatsapp', true, '91', [...$t, 'purpose' => 'staff']));
        $this->assertSame(['template' => 'Fill in: quote, exec.'], MessageRules::customerProblems('whatsapp', true, '91', $t, ['quote', 'exec']));
    }

    public function test_staff_channels(): void
    {
        $this->assertSame(['email', 'whatsapp'], MessageRules::staffChannels(true, true, 'a@b.in', '9876543210', true));
        $this->assertSame(['email'], MessageRules::staffChannels(true, true, 'a@b.in', '9876543210', false));   // WhatsApp template not approved
        $this->assertSame(['whatsapp'], MessageRules::staffChannels(true, true, 'bad', '9876543210', true));
        $this->assertSame([], MessageRules::staffChannels(false, true, 'a@b.in', null, true));
        $this->assertSame([], MessageRules::staffChannels(false, false, 'a@b.in', '9876543210', true));
    }

    public function test_status_only_moves_forward(): void
    {
        $this->assertSame('sent', MessageRules::nextStatus('queued', 'sent'));
        $this->assertSame('delivered', MessageRules::nextStatus('sent', 'delivered'));
        $this->assertSame('read', MessageRules::nextStatus('delivered', 'read'));
        $this->assertSame('read', MessageRules::nextStatus('read', 'delivered'));      // callbacks can arrive out of order
        $this->assertSame('failed', MessageRules::nextStatus('sent', 'failed'));
        $this->assertSame('delivered', MessageRules::nextStatus('delivered', 'failed'));
        $this->assertSame('failed', MessageRules::nextStatus('failed', 'sent'));
        $this->assertSame('delivered', MessageRules::nextStatus('failed', 'delivered'));  // it did arrive after all
        $this->assertSame('sent', MessageRules::nextStatus('sent', 'deleted'));
    }

    public function test_callbacks(): void
    {
        $body = '{"entry":[]}';
        $sig = 'sha256='.hash_hmac('sha256', $body, 'secret');
        $this->assertTrue(MessageRules::validSignature($body, $sig, 'secret'));
        $this->assertFalse(MessageRules::validSignature($body.' ', $sig, 'secret'));
        $this->assertFalse(MessageRules::validSignature($body, $sig, null));
        $this->assertFalse(MessageRules::validSignature($body, null, 'secret'));
        $this->assertFalse(MessageRules::validSignature($body, substr($sig, 7), 'secret'));

        $payload = ['entry' => [['changes' => [['value' => ['statuses' => [
            ['id' => 'wamid.1', 'status' => 'delivered', 'timestamp' => '1764750000'],
            ['id' => 'wamid.2', 'status' => 'failed', 'timestamp' => '1764750001', 'errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'error_data' => ['details' => 'Not on WhatsApp']]]],
            ['id' => 'wamid.3', 'status' => 'deleted'],
            ['status' => 'read'],
        ]]], ['value' => ['messages' => [['id' => 'in.1']]]]]]]];
        $this->assertSame([
            ['ref' => 'wamid.1', 'status' => 'delivered', 'at' => 1764750000, 'error' => null],
            ['ref' => 'wamid.2', 'status' => 'failed', 'at' => 1764750001, 'error' => 'Message undeliverable Not on WhatsApp'],
        ], MessageRules::statusUpdates($payload));
        $this->assertSame([], MessageRules::statusUpdates([]));
    }
}
