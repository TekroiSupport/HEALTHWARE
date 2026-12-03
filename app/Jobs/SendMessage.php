<?php

namespace App\Jobs;

use App\Messaging\MessageFailed;
use App\Messaging\WhatsAppSender;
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

    private function email(Message $m): ?string
    {
        try {
            Mail::raw($m->body, fn ($mail) => $mail->to($m->address, $m->recipient_name)->subject($m->subject ?? 'Healthware'));
        } catch (Throwable $e) {
            throw new MessageFailed('Email could not be sent: '.$e->getMessage());
        }

        return null;
    }
}
