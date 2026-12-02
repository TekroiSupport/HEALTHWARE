<?php

namespace App\Models;

use App\Domain\Lookups\LookupList;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * One value of a dropdown list (docs/SPEC.md section 4.4).
 */
#[Fillable(['list', 'code', 'label', 'sort', 'active'])]
class Lookup extends Model
{
    protected function casts(): array
    {
        return ['active' => 'boolean', 'sort' => 'integer'];
    }

    /**
     * Active values of a list for a dropdown, in order.
     *
     * @return list<array{code: string, label: string}>
     */
    public static function options(LookupList $list): array
    {
        return self::query()
            ->where('list', $list->value)
            ->where('active', true)
            ->orderBy('sort')
            ->orderBy('label')
            ->get(['code', 'label'])
            ->map(fn (Lookup $l) => ['code' => $l->code, 'label' => $l->label])
            ->all();
    }

    /**
     * Validation rule: the value must be an active code of the list.
     */
    public static function rule(LookupList $list): In
    {
        return Rule::in(array_column(self::options($list), 'code'));
    }

    /**
     * Add the spec's starting values. Never changes a value that already exists,
     * so labels Admin renamed and values Admin switched off stay as they are.
     *
     * @return int number of values added
     */
    public static function seedDefaults(): int
    {
        $added = 0;

        foreach (LookupList::cases() as $list) {
            $sort = 10;
            foreach ($list->defaults() as $code => $label) {
                $lookup = self::firstOrCreate(
                    ['list' => $list->value, 'code' => $code],
                    ['label' => $label, 'sort' => $sort, 'active' => true],
                );
                $added += $lookup->wasRecentlyCreated ? 1 : 0;
                $sort += 10;
            }
        }

        return $added;
    }
}
