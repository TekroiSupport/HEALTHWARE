<?php

namespace App\Console\Commands;

use App\Services\QueueWorker;
use Illuminate\Console\Command;

/**
 * Every few minutes: postings to SAP left behind by a stopped worker are posted again (docs/SPEC.md section 6).
 */
class SweepQueue extends Command
{
    protected $signature = 'crm:queue-sweep';

    protected $description = 'Start again postings to SAP that were left behind';

    public function handle(QueueWorker $worker): int
    {
        $this->info($worker->sweep().' postings started again.');

        return self::SUCCESS;
    }
}
