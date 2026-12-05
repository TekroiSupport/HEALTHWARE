<?php

namespace App\Jobs;

use App\Messaging\MessageFailed;
use App\Messaging\WhatsAppSender;
use App\Models\Doctor;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Sends one logged message (docs/SPEC.md section 17) and records the outcome. Tried three times;
 * a message the provider refuses outright is not tried again.
 */
class SendMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly int $messageId) {}

    public function handle(WhatsAppSender $whatsApp): void
    {
        $m = Message::with('template')->find($this->messageId);
        if ($m === null || $m->status !== 'queued') {
            return;
        }
        // consent and the template are checked again now: either may have changed since it was queued
        if (($why = $this->noLongerAllowed($m)) !== null) {
            $m->update(['status' => 'failed', 'failed_at' => now(), 'error' => $why]);

            return;
        }

        try {
            $ref = $m->channel === 'whatsapp'
                ? $whatsApp->send($m->address, (string) $m->template?->provider_name, (string) ($m->template?->language ?? 'en'), $m->params ?? [])
                : $this->email($m);
        } catch (MessageFailed $e) {
            if ($e->permanent) {
                $this->fail($e);

                return;
            }
            throw $e;
        }
        $m->update(['status' => 'sent', 'sent_at' => now(), 'provider_ref' => $ref, 'error' => null]);
    }

    public function failed(?Throwable $e): void
    {
        Message::whereKey($this->messageId)->where('status', 'queued')
            ->update(['status' => 'failed', 'failed_at' => now(), 'error' => mb_substr($e?->getMessage() ?? 'Not sent.', 0, 300)]);
    }

    private function noLongerAllowed(Message $m): ?string
    {
        // to a customer: the template still approved, and consent still there (a test to an Admin may use an unapproved template)
        if ($m->recipient_type === 'doctor') {
            if ($m->template !== null && ! $m->template->active) {
                return 'Not sent: the template was switched off before it went.';
            }
            $doctor = Doctor::with('consents')->find($m->recipient_id);
            if ($doctor === null || ! ($doctor->consentNow()[$m->channel]['granted'] ?? false)) {
                return 'Not sent: the doctor\'s consent for this channel was withdrawn before it went.';
            }
        }

        return null;
    }

    private function email(Message $m): ?string
    {
        // the "log" and "array" mailers keep the email on the server: in production it would never arrive
        if (app()->isProduction() && in_array(config('mail.default'), ['log', 'array'], true)) {
            throw new MessageFailed('Not sent: email is not set up on the server (MAIL_MAILER).', permanent: true);
        }
        try {
            Mail::raw($m->body, fn ($mail) => $mail->to($m->address, $m->recipient_name)->subject($m->subject ?? 'Healthware'));
        } catch (Throwable $e) {
            throw new MessageFailed('Email could not be sent: '.$e->getMessage());
        }

        return null;
    }
}
