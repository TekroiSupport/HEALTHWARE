<?php

namespace App\Services;

use App\Domain\Forecast\ForecastMonth;
use App\Domain\Forecast\ForecastStatus;
use App\Domain\Identity\Role;
use App\Models\Opportunity;
use App\Models\QuoteLine;
use App\Models\QuoteVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The forecast for principal POs (docs/SPEC.md section 10): which lines are in it and
 * for which month, their statuses, and the monthly snapshot.
 */
final class Forecasts
{
    private const OPEN = ['A', 'B', 'C', 'D'];

    /**
     * Forecast lines of the given open opportunities, one per line of each one's forecast document.
     *
     * @param  Builder<Opportunity>  $opportunities
     * @return Collection<int, array<string, mixed>>
     */
    public function lines(Builder $opportunities, string $today): Collection
    {
        $opps = $opportunities->whereIn('stage', self::OPEN)
            ->with(['account:id,name', 'owner:id,name', 'principal:id,name,code'])
            ->limit(3000)->get()->keyBy('id');
        if ($opps->isEmpty()) {
            return collect();
        }

        $chosen = $this->documents($opps->keys()->all(), $today);
        $versions = QuoteVersion::whereIn('id', array_column($chosen, 'document'))->get(['id', 'opportunity_id', 'quote_no', 'version', 'category'])->keyBy('id');
        $statuses = DB::table('forecast_statuses')->whereIn('opportunity_id', array_keys($chosen))->get()
            ->groupBy('opportunity_id')->map(fn ($rows) => $rows->keyBy('item_code'));

        return QuoteLine::whereIn('quote_version_id', array_column($chosen, 'document'))->orderBy('quote_version_id')->orderBy('sort')->get()
            ->map(function (QuoteLine $l) use ($opps, $chosen, $versions, $statuses) {
                $v = $versions[$l->quote_version_id];
                $o = $opps[$v->opportunity_id];
                $c = $chosen[$o->id];
                $s = $statuses[$o->id][$l->item_code] ?? null;

                return [
                    'opportunityId' => $o->id,
                    'opportunity' => $o->title,
                    'accountId' => $o->account_id,
                    'account' => $o->account->name,
                    'ownerId' => $o->owner_id,
                    'owner' => $o->owner?->name,
                    'principalId' => $o->principal_id,
                    'principal' => $o->principal->name,
                    'stage' => $o->stage->value,
                    'month' => $c['month'],
                    'document' => "{$v->quote_no} v{$v->version} · {$c['category']}",
                    'itemCode' => $l->item_code,
                    'item' => $l->name,
                    'partNumber' => $l->part_number,
                    'quantity' => (float) $l->quantity,
                    'value' => (float) $l->net_total,
                    'status' => $s?->status,
                    'overridden' => (bool) ($s?->overridden ?? false),
                ];
            })->values();
    }

    /**
     * Each opportunity's forecast document, by ForecastMonth's rule.
     *
     * @param  list<int>  $opportunityIds
     * @return array<int, array{opportunity: int, document: int, category: string, month: string}>
     */
    public function documents(array $opportunityIds, string $today): array
    {
        $out = [];
        QuoteVersion::whereIn('opportunity_id', $opportunityIds)->whereIn('status', ForecastMonth::LIVE)
            ->get(['id', 'opportunity_id', 'category', 'status', 'version', 'valid_until'])
            ->groupBy('opportunity_id')
            ->each(function ($docs, $oppId) use (&$out, $today) {
                $pick = ForecastMonth::for($docs->map(fn (QuoteVersion $v) => [
                    'id' => $v->id, 'category' => $v->category->value, 'status' => $v->status,
                    'version' => (int) $v->version, 'valid_until' => $v->valid_until?->toDateString(),
                ])->all(), $today);
                if ($pick !== null) {
                    $out[(int) $oppId] = ['opportunity' => (int) $oppId, ...$pick];
                }
            });

        return $out;
    }

    /**
     * Stage D needs a status on every item of the forecast document (section 7.3).
     */
    public function everyLineHasStatus(Opportunity $o): bool
    {
        $doc = $this->documents([$o->id], now()->toDateString())[$o->id] ?? null;
        if ($doc === null) {
            return false;
        }
        $items = QuoteLine::where('quote_version_id', $doc['document'])->distinct()->pluck('item_code');
        $set = DB::table('forecast_statuses')->where('opportunity_id', $o->id)->whereIn('item_code', $items)->count();

        return $items->isNotEmpty() && $set === $items->count();
    }

    /**
     * Set the status of an item. The owner sets it; their RM or the NSM may override it with a reason.
     */
    public function setStatus(User $by, Opportunity $o, string $itemCode, string $status, ?string $reason): void
    {
        $access = ForecastStatus::access($by->role, $o->owner_id === $by->id, $by->dataScope()->allowsOwner($o->owner_id));
        abort_if($access === null, 403);
        if ($access === 'override' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why you are changing the Sales Exec\'s status.']);
        }
        $doc = $this->documents([$o->id], now()->toDateString())[$o->id] ?? null;
        if ($doc === null || ! QuoteLine::where('quote_version_id', $doc['document'])->where('item_code', $itemCode)->exists()) {
            throw ValidationException::withMessages(['item_code' => 'That item is not on the opportunity\'s forecast document.']);
        }

        DB::transaction(function () use ($by, $o, $itemCode, $status, $reason, $access) {
            $old = DB::table('forecast_statuses')->where(['opportunity_id' => $o->id, 'item_code' => $itemCode])->lockForUpdate()->value('status');
            if ($old === $status && $access === 'set') {
                return;
            }
            DB::table('forecast_statuses')->updateOrInsert(['opportunity_id' => $o->id, 'item_code' => $itemCode],
                ['status' => $status, 'overridden' => $access === 'override', 'set_by' => $by->id, 'set_at' => now()]);
            DB::table('forecast_status_events')->insert([
                'opportunity_id' => $o->id, 'item_code' => $itemCode, 'from_status' => $old, 'to_status' => $status,
                'override' => $access === 'override', 'reason' => $reason === null ? null : mb_substr(trim($reason), 0, 250),
                'by_user_id' => $by->id, 'created_at' => now(),
            ]);
        });
    }

    /**
     * Freeze the forecast as it stands when a month begins (section 10). Once per month and company.
     *
     * @return int lines saved, or -1 when the month was already taken
     */
    public function snapshot(string $company, string $month): int
    {
        if (DB::table('forecast_snapshots')->where(['company' => $company, 'taken_for' => $month])->exists()) {
            return -1;
        }
        $lines = $this->lines(Opportunity::where('company', $company), $month.'-01');
        $now = now();
        DB::transaction(function () use ($lines, $company, $month, $now) {
            foreach ($lines->chunk(500) as $chunk) {
                DB::table('forecast_snapshots')->insert($chunk->map(fn ($l) => [
                    'company' => $company, 'taken_for' => $month, 'taken_at' => $now, 'forecast_month' => $l['month'],
                    'opportunity_id' => $l['opportunityId'], 'owner_id' => $l['ownerId'], 'account_id' => $l['accountId'], 'principal_id' => $l['principalId'],
                    'document' => $l['document'], 'item_code' => $l['itemCode'], 'item_name' => mb_substr($l['item'], 0, 200),
                    'quantity' => $l['quantity'], 'value' => $l['value'], 'status' => $l['status'],
                ])->values()->all());
            }
        });

        return $lines->count();
    }

    /**
     * Opportunities a user's forecast covers: their own, their team's, or everything they may see.
     *
     * @return Builder<Opportunity>
     */
    public function scopeFor(User $user, string $who): Builder
    {
        $q = Opportunity::query()->visibleTo($user);
        if ($who === 'mine') {
            $q->where('owner_id', $user->id);
        } elseif ($who === 'team' && ! $user->dataScope()->isEverything()) {
            $q->whereIn('owner_id', $user->dataScope()->ownerIds);
        }

        return $q;
    }

    public static function mayOverride(User $user): bool
    {
        return in_array($user->role, [Role::Rm, Role::Nsm], true);
    }
}
