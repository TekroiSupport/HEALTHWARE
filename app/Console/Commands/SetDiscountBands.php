<?php

namespace App\Console\Commands;

use App\Domain\Identity\Role;
use App\Models\Principal;
use Illuminate\Console\Command;

/**
 * Set a principal's discount bands (docs/SPEC.md section 4.3, decision D6), until
 * the Admin screen exists. Each --band is "upto:approver"; leave "upto" empty for
 * the top band; approver is none, RM or SUPPORT (the approvers a discount is routed to).
 *
 *   php artisan crm:set-discount-bands RW --band=15:none --band=30:RM --band=:SUPPORT
 */
class SetDiscountBands extends Command
{
    protected $signature = 'crm:set-discount-bands {principal : Principal code, e.g. RW} {--band=* : upto:approver}';

    protected $description = "Set a principal's discount bands";

    public function handle(): int
    {
        $principal = Principal::where('code', strtoupper((string) $this->argument('principal')))->first();
        if ($principal === null) {
            $this->error('No principal has that code. Codes: '.Principal::orderBy('code')->pluck('code')->join(', ').'.');

            return self::FAILURE;
        }

        $bands = [];
        $last = 0.0;
        foreach ((array) $this->option('band') as $i => $spec) {
            if (! preg_match('/^(\d{1,3}(?:\.\d{1,2})?)?:(none|RM|SUPPORT)$/i', $spec, $m)) {
                $this->error("Band \"{$spec}\" must look like 15:none, 30:RM or :SUPPORT.");

                return self::FAILURE;
            }
            $upTo = ($m[1] ?? '') === '' ? null : (float) $m[1];
            $isLast = $i === count((array) $this->option('band')) - 1;
            if ($upTo === null && ! $isLast) {
                $this->error('Only the last band may have no upper limit.');

                return self::FAILURE;
            }
            if ($upTo !== null && ($upTo <= $last || $upTo > 100)) {
                $this->error('Band limits must go up, between 0 and 100.');

                return self::FAILURE;
            }
            $last = $upTo ?? $last;
            $bands[] = ['upTo' => $upTo, 'approver' => strtolower($m[2]) === 'none' ? null : Role::from(strtoupper($m[2]))];
        }

        if ($bands === []) {
            $this->error('Give at least one --band.');

            return self::FAILURE;
        }

        $principal->setBands($bands);
        $this->info("{$principal->name}: ".collect($bands)->map(fn ($b) => ($b['upTo'] === null ? 'above' : "up to {$b['upTo']}%").' → '.($b['approver']?->label() ?? 'Sales Exec'))->join('; '));

        return self::SUCCESS;
    }
}
