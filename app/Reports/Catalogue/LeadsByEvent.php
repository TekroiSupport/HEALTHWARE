<?php

namespace App\Reports\Catalogue;

use App\Models\Cluster;
use App\Models\Event;
use App\Models\Lead;
use App\Models\Opportunity;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R17: leads assigned by event, and lead to order per event.
 */
class LeadsByEvent extends LeadReport
{
    public function code(): string
    {
        return 'R17';
    }

    public function title(): string
    {
        return 'Leads by event';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function filters(): array
    {
        return ['period', 'region', 'cluster', 'owner'];
    }

    public function description(): string
    {
        return 'Events held in the period: their leads, how many were assigned, became opportunities and orders, and the cost per lead.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'event', 'label' => 'Event'], ['key' => 'dates', 'label' => 'Dates'], ['key' => 'city', 'label' => 'City'],
            ['key' => 'leads', 'label' => 'Leads', 'type' => 'number'], ['key' => 'assigned', 'label' => 'Assigned', 'type' => 'number'],
            ['key' => 'opportunities', 'label' => 'Opportunities', 'type' => 'number'], ['key' => 'orders', 'label' => 'Orders', 'type' => 'number'],
            ['key' => 'orderValue', 'label' => 'Order value', 'type' => 'money'], ['key' => 'leadToOrder', 'label' => 'Lead to order %', 'type' => 'percent'],
            ['key' => 'costPerLead', 'label' => 'Cost per lead', 'type' => 'money']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $events = Event::where('company', $user->company)->where('starts_on', '<=', $f->to)->where('ends_on', '>=', $f->from)->orderBy('starts_on')->limit(500)->get();
        $leads = Lead::query()->visibleTo($user)->whereIn('event_id', $events->pluck('id'))
            ->when($f->clusterId, fn ($q) => $q->where('leads.cluster_id', $f->clusterId))
            ->when($f->regionId && ! $f->clusterId, fn ($q) => $q->whereIn('leads.cluster_id', Cluster::where('region_id', $f->regionId)->select('id')))
            ->when($f->ownerId, fn ($q) => $q->where('leads.owner_id', $f->ownerId))
            ->get(['leads.id', 'event_id', 'owner_id', 'opportunity_id']);
        $opps = Opportunity::query()->visibleTo($user)->whereIn('event_id', $events->pluck('id'))->get(['id', 'event_id', 'stage', 'expected_value']);

        $rows = $events->map(function (Event $e) use ($leads, $opps) {
            $l = $leads->where('event_id', $e->id);
            $o = $opps->where('event_id', $e->id);
            $won = $o->filter(fn ($x) => $x->stage->isWon());

            return ['event' => $e->name, 'eventId' => $e->id, 'dates' => $e->starts_on->format('d M').($e->ends_on->ne($e->starts_on) ? '–'.$e->ends_on->format('d M') : ''),
                'city' => $e->city, 'leads' => $l->count(), 'assigned' => $l->whereNotNull('owner_id')->count(), 'opportunities' => $o->count(),
                'orders' => $won->count(), 'orderValue' => (float) $won->sum('expected_value'), 'leadToOrder' => Report::share($won->count(), $l->count()),
                'costPerLead' => $e->cost !== null && $l->count() > 0 ? round((float) $e->cost / $l->count(), 2) : null];
        })->values()->all();

        return ['rows' => $rows, 'totals' => ['event' => count($rows).' events', 'leads' => array_sum(array_column($rows, 'leads')),
            'assigned' => array_sum(array_column($rows, 'assigned')), 'opportunities' => array_sum(array_column($rows, 'opportunities')),
            'orders' => array_sum(array_column($rows, 'orders')), 'orderValue' => array_sum(array_column($rows, 'orderValue'))]];
    }
}
