<?php

namespace App\Console\Commands;

use App\Domain\Activities\ActivityRules;
use App\Domain\Demos\DemoFlow;
use App\Domain\Identity\Role;
use App\Domain\Leads\LeadStatus;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Demo;
use App\Models\Lead;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Notifications\Escalation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Escalations (docs/SPEC.md sections 7.1 and 9.4, decision D8). Runs hourly; each
 * item is escalated once per wait.
 *
 * - A lead assigned 24 hours ago that its Sales Exec has not acted on: their RM is told.
 * - A quotation waiting 24 hours at one approval step: the NSM is told (or, when it
 *   waits for the NSM, the NSM is reminded).
 * - A demo request or extension waiting 24 hours for the Demo Approver: the NSM is told.
 */
class SendEscalations extends Command
{
    protected $signature = 'crm:send-escalations';

    protected $description = 'Escalate leads and approvals that have waited too long';

    private const HOURS = 24;

    public function handle(): int
    {
        $leads = $this->leads();
        $quotes = $this->quotes();
        $demos = $this->demos();
        $this->info("Escalated {$leads} lead(s), {$quotes} quotation(s) and {$demos} demo request(s).");

        return self::SUCCESS;
    }

    private function leads(): int
    {
        $count = 0;
        Lead::where('status', LeadStatus::Assigned->value)
            ->whereNotNull('owner_id')
            ->whereNull('escalated_at')
            ->where('assigned_at', '<=', now()->subHours(self::HOURS))
            ->with('owner.manager')
            ->limit(500)->get()
            ->each(function (Lead $lead) use (&$count) {
                $rm = $lead->owner?->manager;
                if (Lead::whereKey($lead->id)->whereNull('escalated_at')->update(['escalated_at' => now()]) !== 1 || $rm === null) {
                    return;
                }
                $rm->notify(new Escalation(
                    "Not yet contacted: {$lead->contact_name}",
                    "Assigned to {$lead->owner->name} ".$lead->assigned_at->diffForHumans().'. Reassign it or ask them to call.',
                    "/leads/{$lead->id}",
                ));
                $count++;
            });

        return $count;
    }

    private function quotes(): int
    {
        $count = 0;
        QuoteVersion::where('status', QuoteWorkflow::PENDING)
            ->whereNull('escalated_at')
            ->with(['opportunity.account:id,name', 'approvals' => fn ($q) => $q->latest('id')])
            ->limit(500)->get()
            ->each(function (QuoteVersion $v) use (&$count) {
                $since = $v->approvals->first()?->created_at ?? $v->submitted_at;
                if ($since === null || ! ActivityRules::escalationDue($since->format('Y-m-d H:i:s'), null, now()->format('Y-m-d H:i:s'), self::HOURS)) {
                    return;
                }
                if (QuoteVersion::whereKey($v->id)->whereNull('escalated_at')->update(['escalated_at' => now()]) !== 1) {
                    return;
                }
                $nsms = User::where('company', $v->opportunity->company)->where('role', Role::Nsm->value)->where('active', true)->get();
                Notification::send($nsms, new Escalation(
                    "Waiting over 24 h: {$v->quote_no} v{$v->version}",
                    "{$v->opportunity->account->name} · {$v->statusLabel()} since ".$since->diffForHumans(),
                    "/quotations/{$v->id}",
                ));
                $count++;
            });

        return $count;
    }

    private function demos(): int
    {
        $count = 0;
        Demo::whereNotNull('waiting_since')
            ->whereNull('escalated_at')
            ->where('waiting_since', '<=', now()->subHours(self::HOURS))
            ->whereIn('status', DemoFlow::HOLDING)
            ->with(['account:id,name', 'unit:id,serial,model'])
            ->limit(500)->get()
            ->each(function (Demo $d) use (&$count) {
                if (Demo::whereKey($d->id)->whereNull('escalated_at')->update(['escalated_at' => now()]) !== 1) {
                    return;
                }
                $nsms = User::where('company', $d->company)->where('role', Role::Nsm->value)->where('active', true)->get();
                Notification::send($nsms, new Escalation(
                    "Waiting over 24 h: demo {$d->demo_no}".($d->extension_to ? ' extension' : ''),
                    "{$d->account->name} · {$d->unit->model} {$d->unit->serial} · waiting for the Demo Approver since ".$d->waiting_since->diffForHumans(),
                    "/demos/{$d->id}",
                ));
                $count++;
            });

        return $count;
    }
}
