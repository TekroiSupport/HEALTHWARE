<?php

namespace App\Notifications;

use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * A week plan was submitted (to the manager), or approved or returned (to its owner)
 * (docs/SPEC.md section 14).
 */
class VisitPlanUpdate extends Notification
{
    public function __construct(
        public readonly int $planId,
        public readonly string $title,
        public readonly string $body,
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
        return ['title' => $this->title, 'body' => $this->body, 'url' => "/visit-plans/{$this->planId}"];
    }
}
