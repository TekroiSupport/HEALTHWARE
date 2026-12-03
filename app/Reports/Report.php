<?php

namespace App\Reports;

use App\Domain\Identity\Role;
use App\Domain\Identity\Scope;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Opportunity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * One report of the catalogue (docs/SPEC.md section 16). A report returns plain rows: the screen,
 * the Excel export and the print view all show the same thing.
 */
abstract class Report
{
    /** R01 … R27. */
    abstract public function code(): string;

    abstract public function title(): string;

    /** Who may run it: I own data, T an RM's team, N all (section 16). */
    abstract public function access(): string;

    /** Group on the catalogue page. */
    abstract public function group(): string;

    /** Which filters apply: period, region, cluster, principal, owner. */
    public function filters(): array
    {
        return ['period', 'region', 'cluster', 'principal', 'owner'];
    }

    /** One line on what it shows and how it is counted. */
    abstract public function description(): string;

    /**
     * @return list<array{key: string, label: string, type?: string}> type: text (default), number, money, percent, date
     */
    abstract public function columns(User $user): array;

    /**
     * @return array{rows: list<array<string, mixed>>, totals?: array<string, mixed>, notes?: list<string>}
     */
    abstract public function run(User $user, ReportFilters $f): array;

    public function allows(User $user): bool
    {
        $letter = match ($user->role->scope()) {
            Scope::Own => 'I',
            Scope::Team => 'T',
            Scope::National => 'N',
            Scope::Dealer => '-',
        };

        return $user->role !== Role::Dealer && str_contains($this->access(), $letter);
    }

    /** GM and cost: NSM only (section 16, CLAUDE.md rule 3). */
    public function seesGm(User $user): bool
    {
        return $user->role === Role::Nsm;
    }

    /**
     * Region, Cluster, principal and owner filters on an opportunities query.
     *
     * @param  Builder<Opportunity>  $q
     * @return Builder<Opportunity>
     */
    public function filterOpportunities(Builder $q, ReportFilters $f): Builder
    {
        return $q
            ->when($f->clusterId, fn ($q) => $q->whereIn('opportunities.account_id', Account::where('cluster_id', $f->clusterId)->select('id')))
            ->when($f->regionId && ! $f->clusterId, fn ($q) => $q->whereIn('opportunities.account_id',
                Account::whereIn('cluster_id', Cluster::where('region_id', $f->regionId)->select('id'))->select('id')))
            ->when($f->principalId, fn ($q) => $q->where('opportunities.principal_id', $f->principalId))
            ->when($f->ownerId, fn ($q) => $q->where('opportunities.owner_id', $f->ownerId));
    }

    /**
     * A percentage to one decimal, or null when there is nothing to divide by.
     */
    public static function share(float $part, float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }
}
