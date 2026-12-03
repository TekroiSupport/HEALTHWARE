<?php

namespace App\Reports\Catalogue;

use App\Models\Cluster;
use App\Models\Lead;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lead reports start from the leads the user may see, with the area and person filters.
 */
abstract class LeadReport extends Report
{
    public function filters(): array
    {
        return ['period', 'region', 'cluster', 'owner'];
    }

    public function group(): string
    {
        return 'Leads and events';
    }

    /**
     * Leads created in the period.
     *
     * @return Builder<Lead>
     */
    protected function leads(User $user, ReportFilters $f): Builder
    {
        return Lead::query()->visibleTo($user)
            ->whereBetween('leads.created_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->when($f->clusterId, fn ($q) => $q->where('leads.cluster_id', $f->clusterId))
            ->when($f->regionId && ! $f->clusterId, fn ($q) => $q->whereIn('leads.cluster_id', Cluster::where('region_id', $f->regionId)->select('id')))
            ->when($f->ownerId, fn ($q) => $q->where('leads.owner_id', $f->ownerId));
    }
}
