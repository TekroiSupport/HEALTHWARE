<?php

namespace App\Console\Commands;

use App\Services\Tenders;
use Illuminate\Console\Command;

/**
 * Reminders before each tender's key dates (docs/SPEC.md section 23.4), once each.
 */
class SendTenderReminders extends Command
{
    protected $signature = 'crm:tender-reminders';

    protected $description = 'Remind tender owners of pre-bid, query close, bid due and opening dates';

    public function handle(Tenders $tenders): int
    {
        $this->info($tenders->sendReminders().' tender reminders sent.');

        return self::SUCCESS;
    }
}
