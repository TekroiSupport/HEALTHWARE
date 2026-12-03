<?php

namespace App\Notifications;

use App\Models\Lead;
use App\Models\User;
use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * Tells a Sales Exec a lead is now theirs (docs/SPEC.md section 7.1, step 3).
 * In-app for now; email and WhatsApp join when the Messaging module is built.
 */
class LeadAssigned extends Notification
{
    public function __construct(
        public readonly Lead $lead,
        public readonly User $by,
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
        return [
            'title' => "New lead: {$this->lead->contact_name}",
            'body' => trim(($this->lead->hospital() ?? '').' · '.$this->lead->city, ' ·').' · assigned by '.$this->by->name,
            'url' => "/leads/{$this->lead->id}",
        ];
    }
}
