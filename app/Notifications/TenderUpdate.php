<?php

namespace App\Notifications;

use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * Something on a tender needs someone: a go / no-go to decide, a decision made, a key date coming
 * (docs/SPEC.md section 23.4). Key-date reminders pop up.
 */
class TenderUpdate extends Notification
{
    public function __construct(
        public readonly int $tenderId,
        public readonly string $title,
        public readonly string $body,
        public readonly bool $popup = false,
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
        return ['title' => $this->title, 'body' => $this->body, 'url' => "/tenders/{$this->tenderId}", 'popup' => $this->popup];
    }
}
