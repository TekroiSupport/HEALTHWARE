<?php

namespace App\Http\Controllers;

use App\Domain\Forecast\ForecastMonth;
use App\Domain\Forecast\ForecastStatus;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\User;
use App\Sap\SapCatalog;
use App\Services\Forecasts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Forecast for principal POs (docs/SPEC.md section 10; the accepted prototype's Forecast screen).
 */
class ForecastController extends Controller
{
    private const SHOWN = 400;

    public function __construct(private readonly Forecasts $forecasts) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $tab = $request->query('tab') === 'principal' ? 'principal' : 'lines';
        $whoChoices = $this->whoChoices($user);
        $who = in_array($request->query('who'), $whoChoices, true) ? $request->query('who') : $whoChoices[0];
        $today = now()->toDateString();
        $months = array_map(fn ($n) => ForecastMonth::add(substr($today, 0, 7), $n), [0, 1, 2]);
        $statusFilter = $request->query('status');
        $monthFilter = in_array($request->query('month'), $months, true) ? $request->query('month') : null;

        $all = $this->forecasts->lines($this->forecasts->scopeFor($user, $who), $today);

        $summary = array_map(fn ($m) => ['month' => $m, 'label' => ForecastMonth::label($m), ...ForecastStatus::totals($all->where('month', $m)->values())], $months);
        $props = [
            'tab' => $tab,
            'who' => $who,
            'whoChoices' => $whoChoices,
            'months' => array_map(fn ($m) => ['value' => $m, 'label' => ForecastMonth::label($m)], $months),
            'month' => $monthFilter,
            'status' => $statusFilter,
            'summary' => $summary,
            'totals' => ForecastStatus::totals($all),
            'opportunities' => $all->pluck('opportunityId')->unique()->count(),
            'statuses' => Lookup::options(LookupList::ForecastStatus),
        ];

        if ($tab === 'lines') {
            $shown = $all
                ->when($monthFilter, fn (Collection $c) => $c->where('month', $monthFilter))
                ->when($statusFilter === 'NONE', fn (Collection $c) => $c->whereNull('status'))
                ->when(in_array($statusFilter, ForecastStatus::ALL, true), fn (Collection $c) => $c->where('status', $statusFilter))
                ->sortBy([['month', 'asc'], ['opportunity', 'asc']])->values();
            $props['lines'] = $shown->take(self::SHOWN)->map(fn ($l) => [...$l, 'access' => $this->access($user, $l['ownerId'])])->values();
            $props['moreLines'] = max(0, $shown->count() - self::SHOWN);
        } else {
            $props['principals'] = $this->byPrincipal($all, $months, $user);
        }

        return Inertia::render('Forecast/Index', $props);
    }

    public function setStatus(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'opportunity_id' => ['required', 'integer'],
            'item_code' => ['required', 'string', 'max:50'],
            'status' => ['required', Rule::in(ForecastStatus::ALL)],
            'reason' => ['nullable', 'string', 'max:250'],
        ]);
        $o = Opportunity::query()->visibleTo($request->user())->findOrFail($data['opportunity_id']);
        $this->forecasts->setStatus($request->user(), $o, $data['item_code'], $data['status'], $data['reason'] ?? null);

        return back()->with('status', 'Forecast status saved.');
    }

    /**
     * The opportunity page's forecast block: its document, month and lines with their statuses.
     *
     * @return array<string, mixed>|null
     */
    public static function forOpportunity(User $user, Opportunity $o): ?array
    {
        $f = app(Forecasts::class);
        $lines = $f->lines(Opportunity::whereKey($o->id), now()->toDateString());
        if ($lines->isEmpty()) {
            return null;
        }
        $access = ForecastStatus::access($user->role, $o->owner_id === $user->id, $user->dataScope()->allowsOwner($o->owner_id));

        return [
            'month' => ForecastMonth::label($lines[0]['month']),
            'document' => $lines[0]['document'],
            'lines' => $lines->map(fn ($l) => [...$l, 'access' => $access])->values(),
            'totals' => ForecastStatus::totals($lines),
            'statuses' => Lookup::options(LookupList::ForecastStatus),
        ];
    }

    /**
     * Principal order forecast: by principal, item and month. Purchase and the NSM also see it
     * netted against free stock and open principal POs, read live from SAP.
     *
     * @param  Collection<int, array<string, mixed>>  $all
     * @param  list<string>  $months
     * @return list<array<string, mixed>>
     */
    private function byPrincipal(Collection $all, array $months, User $user): array
    {
        $netting = $user->hasRole(Role::Purchase) || $user->role === Role::Nsm;
        $sap = app(SapCatalog::class);
        $stock = null;
        $stockError = null;
        if ($netting && $sap->configured() && $all->isNotEmpty()) {
            try {
                $stock = $sap->stockAndOrders($all->pluck('itemCode')->unique()->values()->all(), (array) config('crm.stock_warehouses'));
            } catch (Throwable $e) {
                report($e);
                $stockError = 'SAP stock could not be read just now.';
            }
        }

        return $all->groupBy('principal')->sortKeys()->map(function (Collection $lines, string $principal) use ($months, $stock, $netting, $stockError) {
            $items = $lines->groupBy('itemCode')->map(function (Collection $l, string $code) use ($months, $stock) {
                $byMonth = array_map(fn ($m) => ForecastStatus::totals($l->where('month', $m)->values()), $months);
                $all = ForecastStatus::totals($l);
                $row = [
                    'itemCode' => $code, 'item' => $l->first()['item'], 'partNumber' => $l->first()['partNumber'],
                    'months' => array_map(fn ($t) => ['commitQty' => $t['commitQty'], 'bestCaseQty' => $t['bestCaseQty'], 'commit' => $t['commit']], $byMonth),
                    'commitQty' => $all['commitQty'], 'bestCaseQty' => $all['bestCaseQty'], 'commit' => $all['commit'], 'bestCase' => $all['bestCase'],
                ];
                if ($stock !== null) {
                    $s = $stock[$code] ?? ['available' => 0.0, 'onOrder' => 0.0];
                    $row += ['available' => $s['available'], 'onOrder' => $s['onOrder'], 'toOrder' => ForecastStatus::toOrder($all['commitQty'], $s['available'], $s['onOrder'])];
                }

                return $row;
            })->sortByDesc('commit')->values();
            $t = ForecastStatus::totals($lines);

            return [
                'principal' => $principal, 'commit' => $t['commit'], 'bestCase' => $t['bestCase'],
                'items' => $items, 'netting' => $netting && $stock !== null, 'stockError' => $stockError,
            ];
        })->values()->all();
    }

    /**
     * @return list<string>
     */
    private function whoChoices(User $user): array
    {
        return match (true) {
            $user->dataScope()->isEverything() => ['all', 'mine'],
            count($user->dataScope()->ownerIds) > 1 => ['team', 'mine'],
            default => ['mine'],
        };
    }

    private function access(User $user, ?int $ownerId): ?string
    {
        return ForecastStatus::access($user->role, $ownerId === $user->id, $user->dataScope()->allowsOwner($ownerId));
    }
}
