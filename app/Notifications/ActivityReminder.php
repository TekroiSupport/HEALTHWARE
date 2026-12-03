<?php

namespace App\Notifications;

use App\Models\Activity;
use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * Pops up shortly before a planned activity (docs/SPEC.md section 14).
 */
class ActivityReminder extends Notification
{
    public function __construct(public readonly Activity $activity) {}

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
        $a = $this->activity;

        return [
            'title' => "At {$a->starts_at->format('H:i')}: {$a->subject}",
            'body' => $a->about(),
            'url' => "/activities/{$a->id}",
            'popup' => true,
        ];
    }
}
