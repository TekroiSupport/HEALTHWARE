<?php

namespace App\Console\Commands;

use App\Services\Reconciler;
use Illuminate\Console\Command;

/**
 * Nightly: the CRM's postings against SAP (docs/SPEC.md section 6).
 */
class Reconcile extends Command
{
    protected $signature = 'crm:reconcile';

    protected $description = 'Check the CRM\'s postings against SAP and list the differences';

    public function handle(Reconciler $reconciler): int
    {
        $run = $reconciler->run();
        $this->line($run->error ?? $run->summary);

        return $run->error === null ? self::SUCCESS : self::FAILURE;
    }
}
