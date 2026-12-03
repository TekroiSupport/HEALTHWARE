<?php

namespace App\Notifications;

use App\Models\QuoteVersion;
use App\Notifications\Channels\MessagingChannel;
use Illuminate\Notifications\Notification;

/**
 * A quotation version waits for this approver (docs/SPEC.md section 9.3).
 */
class QuoteNeedsApproval extends Notification
{
    public function __construct(public readonly QuoteVersion $version) {}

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
        $v = $this->version->loadMissing('opportunity.account');

        return [
            'title' => "Approval needed: {$v->quote_no} v{$v->version}",
            'body' => "{$v->opportunity->account->name} · {$v->categoryLabel()} · {$v->route_summary}",
            'url' => "/approvals?version={$v->id}",
        ];
    }
}
