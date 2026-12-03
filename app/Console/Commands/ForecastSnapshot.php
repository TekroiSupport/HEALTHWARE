<?php

namespace App\Console\Commands;

use App\Services\Forecasts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Freeze the forecast when a month begins, for forecast vs actual (docs/SPEC.md section 10).
 * Scheduled on the 1st; a month is taken once and never changed.
 */
class ForecastSnapshot extends Command
{
    protected $signature = 'crm:forecast-snapshot {--month= : The month that began, Y-m (default: this month)}';

    protected $description = 'Take the monthly locked snapshot of the forecast';

    public function handle(Forecasts $forecasts): int
    {
        $month = (string) ($this->option('month') ?: now()->format('Y-m'));
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('--month must look like 2027-01.');

            return self::FAILURE;
        }

        foreach (DB::table('users')->distinct()->pluck('company') as $company) {
            $n = $forecasts->snapshot((string) $company, $month);
            $this->info($n < 0 ? "{$company} {$month}: already taken; it is never changed." : "{$company} {$month}: saved {$n} forecast lines.");
        }

        return self::SUCCESS;
    }
}
