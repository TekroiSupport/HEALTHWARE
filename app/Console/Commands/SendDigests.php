<?php

namespace App\Console\Commands;

use App\Services\Digests;
use Illuminate\Console\Command;

/**
 * The daily digest (docs/SPEC.md section 17), each morning at CRM_DIGEST_TIME.
 */
class SendDigests extends Command
{
    protected $signature = 'crm:send-digests';

    protected $description = 'Send each person the summary of their day';

    public function handle(Digests $digests): int
    {
        $this->info($digests->sendAll().' digests sent.');

        return self::SUCCESS;
    }
}
