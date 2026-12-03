<?php

namespace App\Console\Commands;

use App\Services\FitScores;
use Illuminate\Console\Command;

/**
 * Work out every hospital's fit for every principal again (docs/SPEC.md section 23.2). Runs each
 * night; a profile edit or a new rule updates its own scores at once.
 */
class ScoreUniverse extends Command
{
    protected $signature = 'crm:fit-scores {--principal= : Only this principal (id)}';

    protected $description = 'Score every hospital in the Universe for each principal\'s fit rule';

    public function handle(FitScores $fits): int
    {
        $n = $fits->forPrincipal($this->option('principal') ? (int) $this->option('principal') : null);
        $this->info("{$n} fit scores worked out.");

        return self::SUCCESS;
    }
}
