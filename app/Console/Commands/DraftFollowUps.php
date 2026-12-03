<?php

namespace App\Console\Commands;

use App\Services\FollowUps;
use Illuminate\Console\Command;

/**
 * Nightly (docs/SPEC.md section 14): drafts follow-ups for quiet leads and opportunities, and
 * tells managers of drafts left waiting.
 */
class DraftFollowUps extends Command
{
    protected $signature = 'crm:draft-follow-ups';

    protected $description = 'Draft follow-ups for leads and opportunities with no recent activity';

    public function handle(FollowUps $followUps): int
    {
        $r = $followUps->run();
        $this->info("{$r['drafted']} drafted, {$r['escalated']} sent to managers.");

        return self::SUCCESS;
    }
}
