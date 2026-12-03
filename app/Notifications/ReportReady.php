<?php

namespace App\Notifications;

use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * A pushed report is ready (docs/SPEC.md section 16): in the app, with its Excel file.
 */
class ReportReady extends Notification
{
    public function __construct(
        public readonly int $pushId,
        public readonly string $title,
        public readonly string $periodLabel,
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
        return ['title' => $this->title, 'body' => "{$this->periodLabel} · Excel file", 'url' => "/report-pushes/{$this->pushId}"];
    }
}
