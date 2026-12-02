<?php

namespace App\Models;

use App\Domain\Identity\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A principal (manufacturer) whose products HWPL sells (docs/SPEC.md section 4.2).
 */
class Principal extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    /**
     * @return HasMany<DiscountBand, $this>
     */
    public function bands(): HasMany
    {
        return $this->hasMany(DiscountBand::class)->orderBy('sort');
    }

    /**
     * Bands in the shape ApprovalRoute takes: ascending, null limit last.
     *
     * @return list<array{upTo: float|null, approver: Role|null}>
     */
    public function routingBands(): array
    {
        return $this->bands->map(fn (DiscountBand $b) => [
            'upTo' => $b->up_to_percent === null ? null : (float) $b->up_to_percent,
            'approver' => $b->approver_role,
        ])->values()->all();
    }

    /**
     * Replace the principal's bands.
     *
     * @param  list<array{upTo: float|null, approver: Role|null}>  $bands  ascending
     */
    public function setBands(array $bands): void
    {
        $this->bands()->delete();
        foreach (array_values($bands) as $i => $band) {
            $this->bands()->create(['up_to_percent' => $band['upTo'], 'approver_role' => $band['approver'], 'sort' => $i]);
        }
        $this->unsetRelation('bands');
    }

    /**
     * The principals of the accepted prototype, and the Richard Wolf bands the spec
     * gives as its example (section 4.3). Never changes existing rows.
     */
    public static function seedDefaults(string $company = 'HWPL'): int
    {
        $added = 0;
        foreach (['BK' => 'BK', 'DORNIER' => 'Dornier', 'RW' => 'Richard Wolf', 'EMS' => 'EMS', 'WELLEAD' => 'Wellead', 'MICROPORT' => 'MicroPort'] as $code => $name) {
            $added += self::firstOrCreate(['company' => $company, 'code' => $code], ['name' => $name])->wasRecentlyCreated ? 1 : 0;
        }

        $rw = self::where(['company' => $company, 'code' => 'RW'])->first();
        if ($rw !== null && ! $rw->bands()->exists()) {
            $rw->setBands([
                ['upTo' => 15.0, 'approver' => null],
                ['upTo' => 30.0, 'approver' => Role::Rm],
                ['upTo' => null, 'approver' => Role::Support],
            ]);
        }

        return $added;
    }
}
