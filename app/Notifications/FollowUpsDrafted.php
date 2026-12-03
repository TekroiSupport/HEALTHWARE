<?php

namespace App\Notifications;

use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * Follow-ups drafted overnight for the person's quiet leads and opportunities (docs/SPEC.md section 14).
 */
class FollowUpsDrafted extends Notification
{
    public function __construct(public readonly int $count) {}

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
        return [
            'title' => $this->count === 1 ? '1 follow-up drafted for you' : "{$this->count} follow-ups drafted for you",
            'body' => 'Leads and opportunities with no contact for a while. Review, edit and send, or dismiss.',
            'url' => '/follow-ups',
        ];
    }
}
