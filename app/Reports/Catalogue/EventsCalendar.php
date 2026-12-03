<?php

namespace App\Reports\Catalogue;

use App\Domain\Lookups\LookupList;
use App\Models\Event;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\User;
use App\Reports\Report;
use App\Reports\ReportFilters;

/**
 * R21: the events calendar.
 */
class EventsCalendar extends Report
{
    public function code(): string
    {
        return 'R21';
    }

    public function title(): string
    {
        return 'Events calendar';
    }

    public function access(): string
    {
        return 'ITN';
    }

    public function group(): string
    {
        return 'Leads and events';
    }

    public function filters(): array
    {
        return ['period'];
    }

    public function description(): string
    {
        return 'Events held in the period, with the leads they brought that you can see.';
    }

    public function columns(User $user): array
    {
        return [['key' => 'dates', 'label' => 'Dates'], ['key' => 'event', 'label' => 'Event'], ['key' => 'type', 'label' => 'Type'], ['key' => 'city', 'label' => 'City'],
            ['key' => 'venue', 'label' => 'Venue'], ['key' => 'leads', 'label' => 'Leads', 'type' => 'number'], ['key' => 'cost', 'label' => 'Cost', 'type' => 'money']];
    }

    public function run(User $user, ReportFilters $f): array
    {
        $types = array_column(Lookup::options(LookupList::EventType), 'label', 'code');
        $events = Event::where('company', $user->company)->where('starts_on', '<=', $f->to)->where('ends_on', '>=', $f->from)->orderBy('starts_on')->limit(500)->get();
        $leads = Lead::query()->visibleTo($user)->whereIn('event_id', $events->pluck('id'))->selectRaw('event_id, COUNT(*) AS n')->groupBy('event_id')->pluck('n', 'event_id');

        $rows = $events->map(fn (Event $e) => ['dates' => $e->starts_on->format('d M Y').($e->ends_on->ne($e->starts_on) ? ' – '.$e->ends_on->format('d M Y') : ''),
            'event' => $e->name, 'eventId' => $e->id, 'type' => $types[$e->type] ?? $e->type, 'city' => $e->city, 'venue' => $e->venue,
            'leads' => (int) ($leads[$e->id] ?? 0), 'cost' => $e->cost === null ? null : (float) $e->cost])->values()->all();

        return ['rows' => $rows, 'totals' => ['dates' => count($rows).' events', 'leads' => array_sum(array_column($rows, 'leads')), 'cost' => array_sum(array_column($rows, 'cost'))]];
    }
}
