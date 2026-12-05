<?php

namespace App\Reports;

use App\Models\Account;
use App\Models\Cluster;
use App\Models\Principal;
use App\Models\User;
use App\Sap\SapSales;

/**
 * A report read from SAP. Scope is the user's (section 3.2): sales by the SAP sales employees of the
 * people in their scope; customers by the accounts they may see. National roles see all of SAP.
 */
abstract class SapReport extends Report
{
    public const SAP_DOWN = 'SAP could not be read just now: try again in a few minutes.';

    /** @var list<string> */
    protected array $notes = [];

    protected function sap(): SapSales
    {
        return app(SapSales::class);
    }

    /**
     * The sales employees to read: null for everyone (national, no person chosen).
     *
     * @return list<int>|null
     */
    protected function salesEmployees(User $user, ReportFilters $f): ?array
    {
        $scope = $user->dataScope();
        if ($f->ownerId === null && $scope->isEverything()) {
            return null;
        }
        $ids = $f->ownerId !== null ? ($scope->allowsOwner($f->ownerId) ? [$f->ownerId] : []) : $scope->ownerIds;
        $people = User::whereIn('id', $ids)->where('active', true)->get(['id', 'name', 'sap_slp_code', 'role']);
        $missing = $people->filter(fn ($u) => $u->sap_slp_code === null && in_array($u->role->value, ['EXEC', 'RM', 'NSM'], true))->pluck('name');
        if ($missing->isNotEmpty()) {
            $this->notes[] = 'No SAP sales employee set for '.$missing->implode(', ').': their sales are not counted.';
        }

        return $people->pluck('sap_slp_code')->filter()->map(fn ($c) => (int) $c)->values()->all();
    }

    /**
     * The SAP manufacturer of the chosen principal: null for all.
     *
     * @return list<int>|null
     */
    protected function firms(ReportFilters $f): ?array
    {
        if ($f->principalId === null) {
            return null;
        }
        $firm = Principal::whereKey($f->principalId)->value('sap_firm_code');
        if ($firm === null) {
            $this->notes[] = 'This principal has no SAP manufacturer set, so nothing can be read for it.';

            return [];
        }

        return [(int) $firm];
    }

    /**
     * The SAP customers in scope: null for every customer (national, no area chosen).
     *
     * @return list<string>|null
     */
    protected function customers(User $user, ReportFilters $f): ?array
    {
        if ($user->dataScope()->isEverything() && $f->regionId === null && $f->clusterId === null && $f->ownerId === null) {
            return null;
        }

        return Account::query()->visibleTo($user)->whereNotNull('sap_card_code')
            ->when($f->clusterId, fn ($q) => $q->where('cluster_id', $f->clusterId))
            ->when($f->regionId && ! $f->clusterId, fn ($q) => $q->whereIn('cluster_id', Cluster::where('region_id', $f->regionId)->select('id')))
            ->when($f->ownerId, fn ($q) => $q->where('owner_id', $f->ownerId))
            ->limit(50000)->pluck('sap_card_code')->unique()->values()->all();
    }

    /**
     * Run the SAP reading, or say SAP is down.
     *
     * @param  callable(): array<string, mixed>  $read
     * @return array<string, mixed>
     */
    protected function guarded(callable $read): array
    {
        try {
            $out = $read();
        } catch (\Throwable) {
            return ['rows' => [], 'notes' => [self::SAP_DOWN]];
        }

        return [...$out, 'notes' => [...$this->notes, ...($out['notes'] ?? [])]];
    }

    /**
     * Sales employee code => CRM name.
     *
     * @return array<int, string>
     */
    protected function people(): array
    {
        return User::whereNotNull('sap_slp_code')->pluck('name', 'sap_slp_code')->all();
    }
}
