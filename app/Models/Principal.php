<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A principal (manufacturer) whose products HWPL sells (docs/SPEC.md section 4.2).
 * Discount bands are added with the Quotations module.
 */
class Principal extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /**
     * The principals of the accepted prototype. Never changes existing rows.
     */
    public static function seedDefaults(string $company = 'HWPL'): int
    {
        $added = 0;
        foreach (['BK' => 'BK', 'DORNIER' => 'Dornier', 'RW' => 'Richard Wolf', 'EMS' => 'EMS', 'WELLEAD' => 'Wellead', 'MICROPORT' => 'MicroPort'] as $code => $name) {
            $added += self::firstOrCreate(['company' => $company, 'code' => $code], ['name' => $name])->wasRecentlyCreated ? 1 : 0;
        }

        return $added;
    }
}
