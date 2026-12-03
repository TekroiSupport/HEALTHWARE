<?php

namespace App\Notifications\Channels;

use App\Models\User;
use App\Services\Messenger;
use Illuminate\Notifications\Notification;

/**
 * Copies of an in-app notification by email and WhatsApp, for people who chose them on
 * "My notifications" (docs/SPEC.md section 17). Uses the notification's title, body and link.
 */
class MessagingChannel
{
    public function __construct(private readonly Messenger $messenger) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! ($notifiable->notify_email || $notifiable->notify_whatsapp) || ! method_exists($notification, 'toArray')) {
            return;
        }
        $data = $notification->toArray($notifiable);
        $this->messenger->toStaff($notifiable, (string) ($data['title'] ?? 'Healthware CRM'), (string) ($data['body'] ?? ''), isset($data['url']) ? (string) $data['url'] : null);
    }
}
