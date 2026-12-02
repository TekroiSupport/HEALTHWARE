<?php

namespace App\Console\Commands;

use App\Domain\Activities\ActivityRules;
use App\Models\Activity;
use App\Notifications\ActivityReminder;
use Illuminate\Console\Command;

/**
 * Reminds people of planned activities starting soon (docs/SPEC.md section 14).
 * Runs every minute from the scheduler; each activity is reminded once.
 */
class SendReminders extends Command
{
    protected $signature = 'crm:send-reminders';

    protected $description = 'Remind owners of activities starting in the next 30 minutes';

    public function handle(): int
    {
        $now = now();
        $sent = 0;

        Activity::where('status', ActivityRules::PLANNED)
            ->whereNull('reminded_at')
            ->whereBetween('starts_at', [$now, $now->copy()->addMinutes(ActivityRules::REMIND_BEFORE_MINUTES)])
            ->with(['owner', 'doctor:id,name', 'lead:id,contact_name,hospital_name,account_id', 'account:id,name', 'opportunity:id,title'])
            ->limit(500)
            ->get()
            ->each(function (Activity $a) use (&$sent) {
                // claim it first, so two schedulers never remind twice
                if (Activity::whereKey($a->id)->whereNull('reminded_at')->update(['reminded_at' => now()]) === 1) {
                    $a->owner->notify(new ActivityReminder($a));
                    $sent++;
                }
            });

        $this->info("Reminded {$sent}.");

        return self::SUCCESS;
    }
}
