<?php

namespace App\Services;

use App\Domain\Identity\Role;
use App\Domain\Steward\RecordMerge;
use App\Models\Account;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The steward queue (docs/SPEC.md section 23.5): possible duplicates, merged keeping every linked
 * record, or marked different.
 */
class Steward
{
    public function __construct(private readonly Audit $audit) {}

    /** Admin, Sales Support and the NSM keep the masters clean. */
    public static function may(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Support, Role::Nsm], true);
    }

    /**
     * @return list<array{a: int, b: int, reasons: list<string>}>
     */
    public function pairs(string $kind, string $company): array
    {
        $dismissed = DB::table('duplicate_dismissals')->where('kind', $kind)->get(['low_id', 'high_id'])
            ->mapWithKeys(fn ($d) => [RecordMerge::pairKey((int) $d->low_id, (int) $d->high_id) => true])->all();

        if ($kind === 'account') {
            $rows = Account::where('company', $company)->orderBy('id')->limit(20000)->get(['id', 'name', 'city', 'gstin', 'phone'])
                ->map(fn (Account $a) => ['id' => $a->id, 'name' => $a->name, 'city' => $a->city, 'gstin' => $a->gstin, 'phones' => [$a->phone]])->all();

            return RecordMerge::accountPairs($rows, $dismissed);
        }

        $links = DB::table('account_doctor')->get(['doctor_id', 'account_id'])->groupBy('doctor_id')->map(fn ($g) => $g->pluck('account_id')->map(fn ($v) => (int) $v)->all());
        $rows = Doctor::where('company', $company)->orderBy('id')->limit(20000)->get(['id', 'name', 'mobile', 'email'])
            ->map(fn (Doctor $d) => ['id' => $d->id, 'name' => $d->name, 'mobile' => $d->mobile, 'email' => $d->email, 'accounts' => $links[$d->id] ?? []])->all();

        return RecordMerge::doctorPairs($rows, $dismissed);
    }

    /**
     * Merge $mergedId into $keptId: every linked record moves to the kept one, its empty fields are
     * filled, the merged one is removed and what it held is kept with the merge.
     */
    public function merge(User $by, string $kind, int $keptId, int $mergedId, ?string $reason): void
    {
        $model = $kind === 'account' ? Account::class : Doctor::class;

        DB::transaction(function () use ($by, $kind, $model, $keptId, $mergedId, $reason) {
            $kept = $model::where('company', $by->company)->lockForUpdate()->findOrFail($keptId);
            $merged = $model::where('company', $by->company)->lockForUpdate()->findOrFail($mergedId);
            if ($problem = RecordMerge::problem($kind, $kept->getAttributes(), $merged->getAttributes())) {
                throw ValidationException::withMessages(['merge' => $problem]);
            }
            $column = "{$kind}_id";
            $moved = [];
            // the kept doctor's consent stands: the other record's grants must not widen it
            $consentBefore = $kind === 'doctor' ? $kept->load('consents')->consentNow() : [];

            // rows that would collide with the kept record's: the kept one's stay
            foreach (RecordMerge::UNIQUE[$kind] as $table => $others) {
                $q = DB::table($table)->where($column, $mergedId);
                if ($others === []) {
                    if (DB::table($table)->where($column, $keptId)->exists()) {
                        $moved["{$table} (dropped)"] = $q->delete();
                    }

                    continue;
                }
                $keptKeys = DB::table($table)->where($column, $keptId)->get($others)->map(fn ($r) => implode('|', array_map(fn ($o) => (string) $r->{$o}, $others)))->flip();
                foreach ((clone $q)->get() as $row) {
                    if (isset($keptKeys[implode('|', array_map(fn ($o) => (string) $row->{$o}, $others))])) {
                        $del = DB::table($table)->where($column, $mergedId);
                        foreach ($others as $o) {
                            $del->where($o, $row->{$o});
                        }
                        $moved["{$table} (dropped)"] = ($moved["{$table} (dropped)"] ?? 0) + $del->delete();
                    }
                }
            }
            foreach (RecordMerge::REFERENCES[$kind] as $ref) {
                [$table, $col] = explode('.', $ref);
                $n = DB::table($table)->where($col, $mergedId)->update([$col => $keptId]);
                if ($n) {
                    $moved[$table] = $n;
                }
            }
            if ($kind === 'doctor') {
                $n = DB::table('messages')->where('recipient_type', 'doctor')->where('recipient_id', $mergedId)->update(['recipient_id' => $keptId]);
                if ($n) {
                    $moved['messages'] = $n;
                }
            }

            if ($kind === 'doctor') {
                $after = $kept->load('consents')->consentNow();
                foreach ($consentBefore as $channel => $was) {
                    if ($after[$channel]['granted'] !== $was['granted']) {
                        // a new entry, never an edit (the ledger is append-only)
                        $kept->consents()->create(['channel' => $channel, 'granted' => $was['granted'], 'source' => 'OTHER',
                            'remarks' => "Records merged ({$merged->name}): the kept record's consent stands.", 'recorded_by' => $by->id, 'recorded_at' => now()]);
                    }
                }
            }

            $fill = RecordMerge::fill($kind, $kept->getAttributes(), $merged->getAttributes());
            $snapshot = ['record' => $merged->getAttributes(), 'filled' => array_keys($fill), 'moved' => $moved];
            $mergedName = $merged->name;
            $merged->delete();
            if ($fill !== []) {
                $kept->forceFill($fill)->save();
            }
            DB::table('record_merges')->insert([
                'company' => $by->company, 'kind' => $kind, 'kept_id' => $keptId, 'merged_id' => $mergedId, 'merged_name' => mb_substr($mergedName, 0, 150),
                'snapshot' => json_encode($snapshot), 'reason' => $reason ? mb_substr(trim($reason), 0, 250) : null, 'merged_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($by, 'merged', RecordMerge::KINDS[$kind], $kept->name, ['merged' => "{$mergedName} (#{$mergedId})"], ['into' => "{$kept->name} (#{$keptId})"], always: true);
        });
    }

    public function dismiss(User $by, string $kind, int $a, int $b): void
    {
        DB::table('duplicate_dismissals')->insertOrIgnore([
            'kind' => $kind, 'low_id' => min($a, $b), 'high_id' => max($a, $b), 'dismissed_by' => $by->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Where a merged record went, for old links.
     */
    public static function mergedInto(string $kind, int $id): ?int
    {
        $to = DB::table('record_merges')->where('kind', $kind)->where('merged_id', $id)->latest('id')->value('kept_id');

        // a record merged into one that was merged later
        return $to === null ? null : (self::mergedInto($kind, (int) $to) ?? (int) $to);
    }
}
