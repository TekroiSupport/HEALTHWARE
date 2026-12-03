<?php

namespace App\Reports\Catalogue;

use App\Domain\Leads\LeadStatus;
use App\Domain\Lookups\LookupList;
use App\Models\Cluster;
use App\Models\Lead;
use App\Models\LeadHistory;
use App\Models\Lookup;
use App\Models\User;
use App\Reports\ReportFilters;

/**
 * R18: cold calls, with the reason, drilled to each lead.
 */
class ColdCalls extends LeadReport
{
    public function code(): string
    {
        return 'R18';
    }

    public function title(): string
    {
        return 'Cold calls';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function description(): string
    {
        return 'Leads moved to Cold call in the period, with the reason and the follow-up date. The notes count them by reason.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'contact', 'label' => 'Contact'], ['key' => 'hospital', 'label' => 'Hospital'],
            ['key' => 'city', 'label' => 'City'], ['key' => 'owner', 'label' => 'Owner'], ['key' => 'reason', 'label' => 'Reason'], ['key' => 'followUp', 'label' => 'Follow up', 'type' => 'date']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $leadIds = Lead::query()->visibleTo($user)
            ->when($f->clusterId, fn ($q) => $q->where('leads.cluster_id', $f->clusterId))
            ->when($f->regionId && ! $f->clusterId, fn ($q) => $q->whereIn('leads.cluster_id', Cluster::where('region_id', $f->regionId)->select('id')))
            ->when($f->ownerId, fn ($q) => $q->where('leads.owner_id', $f->ownerId))->select('leads.id');
        $reasons = array_column(Lookup::options(LookupList::ColdCallReason), 'label', 'code');
        $moves = LeadHistory::where('to_status', LeadStatus::ColdCall->value)->whereIn('lead_id', $leadIds)
            ->whereBetween('created_at', [$f->from.' 00:00:00', $f->to.' 23:59:59'])
            ->with(['lead.owner:id,name', 'lead.account:id,name'])->orderByDesc('id')->limit(5000)->get();

        $rows = $moves->map(fn ($h) => ['date' => $h->created_at->toDateString(), 'contact' => $h->lead->contact_name, 'leadId' => $h->lead_id,
            'hospital' => $h->lead->account?->name ?? $h->lead->hospital_name, 'city' => $h->lead->city, 'owner' => $h->lead->owner?->name,
            'reason' => $reasons[$h->details['cold_call_reason'] ?? $h->lead->cold_call_reason ?? ''] ?? null,
            'followUp' => $h->details['follow_up_on'] ?? $h->lead->follow_up_on?->toDateString()])->values();

        return ['rows' => $rows->all(), 'totals' => ['date' => $rows->count().' cold calls'],
            'notes' => $rows->countBy(fn ($r) => $r['reason'] ?? 'No reason')->sortDesc()->map(fn ($n, $reason) => "{$reason}: {$n}")->values()->all()];
    }
}
