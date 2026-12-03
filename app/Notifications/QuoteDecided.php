<?php

namespace App\Notifications;

use App\Models\QuoteVersion;
use App\Models\User;
use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * Tells the Sales Exec what happened to their quotation (docs/SPEC.md section 9.3, step 6).
 */
class QuoteDecided extends Notification
{
    public function __construct(
        public readonly QuoteVersion $version,
        public readonly string $outcome,   // e.g. "approved", "sent back", "rejected", "approved by RM, now with NSM"
        public readonly User $by,
        public readonly ?string $remarks,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', MessagingChannel::class];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $v = $this->version->loadMissing('opportunity.account');

        return [
            'title' => "{$v->quote_no} v{$v->version} {$this->outcome}",
            'body' => trim("{$v->opportunity->account->name} · by {$this->by->name}".($this->remarks ? " · “{$this->remarks}”" : '')),
            'url' => "/quotations/{$v->id}",
        ];
    }
}
