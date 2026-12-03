<?php

namespace App\Notifications;

use App\Models\Demo;
use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * Something happened on a demo that this person takes part in (docs/SPEC.md section 11.2):
 * a request for the Demo Approver; the decision for the requester, the engineer,
 * Logistics and Warehouse, and Regulatory for ultrasound.
 */
class DemoUpdate extends Notification
{
    public function __construct(
        public readonly Demo $demo,
        public readonly string $title,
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
        $d = $this->demo->loadMissing('unit:id,serial,model', 'account:id,name');

        return [
            'title' => "{$d->demo_no}: {$this->title}",
            'body' => "{$d->unit->model} {$d->unit->serial} · {$d->account->name} · ".$d->starts_on->format('j M').' – '.$d->ends_on->format('j M Y'),
            'url' => "/demos/{$d->id}",
        ];
    }
}
