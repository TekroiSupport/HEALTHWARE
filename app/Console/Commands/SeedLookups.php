<?php

namespace App\Console\Commands;

use App\Models\Lookup;
use App\Models\Principal;
use Illuminate\Console\Command;

/**
 * Add the dropdown values defined in the spec (docs/SPEC.md section 4.4).
 * Safe to run on every deploy: existing values, including ones Admin renamed
 * or switched off, are never changed.
 */
class SeedLookups extends Command
{
    protected $signature = 'crm:seed-lookups';

    protected $description = 'Add any missing dropdown values and principals from the spec';

    public function handle(): int
    {
        $added = Lookup::seedDefaults() + Principal::seedDefaults();
        $this->info($added === 0 ? 'All dropdown values are already present.' : "Added {$added} dropdown values.");

        return self::SUCCESS;
    }
}
