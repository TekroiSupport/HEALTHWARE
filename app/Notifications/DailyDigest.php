<?php

namespace App\Notifications;

use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * The morning summary of the person's day (docs/SPEC.md section 17).
 */
class DailyDigest extends Notification
{
    /**
     * @param  list<string>  $lines
     */
    public function __construct(public readonly string $title, public readonly array $lines) {}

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
        return ['title' => $this->title, 'body' => implode("\n", $this->lines), 'url' => '/'];
    }
}
