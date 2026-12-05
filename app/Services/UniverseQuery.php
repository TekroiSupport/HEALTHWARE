<?php

namespace App\Services;

use App\Domain\Lookups\LookupList;
use App\Models\Account;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\User;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Universe's filters (docs/SPEC.md section 23.2; prototype "Universe"). Options in a group are
 * alternatives (OR); groups combine with AND. Values are only ever compared, never written into SQL.
 */
final class UniverseQuery
{
    /** Procedure options as code => monthly minimum (prototype: "≥ 20 resections", "≥ 50 PCNL"). */
    public const PROCEDURE_OPTIONS = ['LIVER_RESECTION' => 20, 'PANCREAS_RESECTION' => 10, 'PCNL' => 50, 'URS' => 30, 'TURP' => 30];

    public const GROUPS = ['specialty', 'procedure', 'ots', 'installed', 'class', 'beds', 'status', 'source', 'fit'];

    /**
     * The filter groups with their options, for the screen.
     *
     * @return list<array{key: string, label: string, options: list<array{value: string, label: string}>}>
     */
    public static function groups(): array
    {
        $label = fn (LookupList $l) => array_column(Lookup::options($l), 'label', 'code');
        $proc = $label(LookupList::Procedure);
        $opt = fn (array $map) => array_map(fn ($v, $l) => ['value' => (string) $v, 'label' => $l], array_keys($map), $map);

        return [
            ['key' => 'specialty', 'label' => 'Specialty', 'options' => $opt(array_diff_key($label(LookupList::Specialty), ['OTHER' => 1]))],
            ['key' => 'procedure', 'label' => 'Procedures / mo', 'options' => $opt(array_combine(array_keys(self::PROCEDURE_OPTIONS),
                array_map(fn ($c, $m) => '≥ '.$m.' '.($proc[$c] ?? $c), array_keys(self::PROCEDURE_OPTIONS), self::PROCEDURE_OPTIONS)))],
            ['key' => 'ots', 'label' => 'OT count', 'options' => $opt(['3' => '≥ 3', '6' => '≥ 6'])],
            ['key' => 'installed', 'label' => 'Installed', 'options' => $opt([
                'NONE:IOUS' => 'No IOUS', 'COMPETITOR:IOUS' => 'Competitor IOUS', 'COMPETITOR:ULTRASOUND' => 'Competitor ultrasound',
                'COMPETITOR:LITHOTRIPTER' => 'Competitor lithotripter',
                ...Principal::orderBy('name')->get(['id', 'name'])->mapWithKeys(fn ($p) => ["OWNER:{$p->id}" => "{$p->name} owner"])->all(),
            ])],
            ['key' => 'class', 'label' => 'Classification', 'options' => $opt($label(LookupList::AccountClassification))],
            ['key' => 'beds', 'label' => 'Beds', 'options' => $opt(['300+' => '≥ 300', '100-299' => '100–299', '0-99' => '< 100'])],
            ['key' => 'status', 'label' => 'Status', 'options' => $opt(['CUSTOMER' => 'Customer', 'PROSPECT' => 'Prospect'])],
            ['key' => 'source', 'label' => 'Source', 'options' => $opt(['SAP' => 'SAP BP', 'VERIFIED' => 'Field profiling · verified', 'NOT_VERIFIED' => 'Not verified'])],
            ['key' => 'fit', 'label' => 'Fit', 'options' => $opt(['PROSPECT' => 'Prospect', 'WATCH' => 'Watch list'])],
        ];
    }

    /**
     * Keep only known options: what the request asked for, cleaned.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, list<string>>
     */
    public static function clean(array $in): array
    {
        $known = [];
        foreach (self::groups() as $g) {
            $known[$g['key']] = array_column($g['options'], 'value');
        }
        $out = [];
        foreach (self::GROUPS as $key) {
            $values = array_values(array_intersect(array_map('strval', (array) ($in[$key] ?? [])), $known[$key]));
            if ($values !== []) {
                $out[$key] = $values;
            }
        }

        return $out;
    }

    /**
     * Hospitals the user may see, filtered, with the fit for the principal; best fit first.
     *
     * @param  array<string, list<string>>  $f  cleaned
     * @param  array{prospect_at: int, watch_at: int}|null  $bands
     * @return Builder<Account>
     */
    public function query(User $user, array $f, ?int $principalId, ?string $search, ?array $bands): Builder
    {
        $q = Account::query()->visibleTo($user)
            ->leftJoin('account_fit_scores as fit', fn ($j) => $j->on('fit.account_id', '=', 'accounts.id')->where('fit.principal_id', '=', $principalId ?? 0))
            ->select('accounts.*', 'fit.score as fit_score', 'fit.reasons as fit_reasons');

        if ($search !== null && $search !== '') {
            $q->where(fn ($w) => $w->where('accounts.name', 'like', Like::contains($search))->orWhere('accounts.city', 'like', Like::escape($search).'%'));
        }
        if (isset($f['specialty'])) {
            $q->whereHas('departments', fn ($d) => $d->whereIn('specialty', $f['specialty']));
        }
        if (isset($f['procedure'])) {
            $q->whereHas('procedures', fn ($p) => $p->where(function ($any) use ($f) {
                foreach ($f['procedure'] as $code) {
                    $any->orWhere(fn ($one) => $one->where('procedure', $code)->where('per_month', '>=', self::PROCEDURE_OPTIONS[$code]));
                }
            }));
        }
        if (isset($f['ots'])) {
            $q->where('accounts.ots', '>=', min(array_map('intval', $f['ots'])));
        }
        if (isset($f['installed'])) {
            $q->where(function ($any) use ($f) {
                foreach ($f['installed'] as $opt) {
                    [$kind, $what] = explode(':', $opt, 2);
                    $any->orWhere(fn ($one) => match ($kind) {
                        'NONE' => $one->whereDoesntHave('installs', fn ($i) => $i->where('category', $what)),
                        'COMPETITOR' => $one->whereHas('installs', fn ($i) => $i->where('category', $what)->whereNull('principal_id')),
                        'OWNER' => $one->whereHas('installs', fn ($i) => $i->where('principal_id', (int) $what)),
                    });
                }
            });
        }
        if (isset($f['class'])) {
            $q->whereIn('accounts.classification', $f['class']);
        }
        if (isset($f['beds'])) {
            $q->where(function ($any) use ($f) {
                foreach ($f['beds'] as $band) {
                    $any->orWhere(fn ($one) => match ($band) {
                        '300+' => $one->where('accounts.beds', '>=', 300),
                        '100-299' => $one->whereBetween('accounts.beds', [100, 299]),
                        '0-99' => $one->where('accounts.beds', '<', 100),
                    });
                }
            });
        }
        if (isset($f['status']) && count($f['status']) === 1) {
            $f['status'][0] === 'CUSTOMER' ? $q->whereNotNull('accounts.sap_card_code') : $q->whereNull('accounts.sap_card_code');
        }
        if (isset($f['source'])) {
            $q->where(function ($any) use ($f) {
                foreach ($f['source'] as $s) {
                    $any->orWhere(fn ($one) => match ($s) {
                        'SAP' => $one->whereNotNull('accounts.sap_card_code'),
                        'VERIFIED' => $one->whereNotNull('accounts.verified_at'),
                        'NOT_VERIFIED' => $one->whereNull('accounts.sap_card_code')->whereNull('accounts.verified_at'),
                    });
                }
            });
        }
        if (isset($f['fit']) && $bands !== null) {
            $q->where(function ($any) use ($f, $bands) {
                foreach ($f['fit'] as $b) {
                    $any->orWhere(fn ($one) => $b === 'PROSPECT'
                        ? $one->where('fit.score', '>=', $bands['prospect_at'])
                        : $one->where('fit.score', '>=', $bands['watch_at'])->where('fit.score', '<', $bands['prospect_at']));
                }
            });
        }

        return $q->orderByRaw('CASE WHEN fit.score IS NULL THEN 1 ELSE 0 END')->orderByDesc('fit.score')->orderBy('accounts.name');
    }
}
