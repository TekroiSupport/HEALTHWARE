<?php

namespace App\Notifications;

use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * Something has waited longer than it should (docs/SPEC.md sections 7.1 and 9.4).
 */
class Escalation extends Notification
{
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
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
        return ['title' => $this->title, 'body' => $this->body, 'url' => $this->url];
    }
}
