<?php

namespace App\Jobs;

use App\Services\QueueWorker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Posts one crm_queue job to SAP. Retries are decided by QueueWorker and the
 * job's row, not by Laravel's own retry counter, so this job runs once.
 */
class PostQueueItem implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Longer than a posting can take: a Service Layer login and a request of SAP_SL_TIMEOUT each, and a wait for a session. */
    public int $timeout = 170;

    public function __construct(public readonly int $queueItemId) {}

    public function handle(QueueWorker $worker): void
    {
        $worker->process($this->queueItemId);
    }
}
