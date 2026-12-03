<?php

namespace App\Http\Controllers;

use App\Domain\Events\BulkLeadRow;
use App\Domain\Lookups\LookupList;
use App\Models\Event;
use App\Models\Lead;
use App\Models\LeadUpload;
use App\Models\Lookup;
use App\Services\Events;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Marketing events, their calendar and report, and lead upload (docs/SPEC.md section 7.2).
 */
class EventController extends Controller
{
    public function __construct(private readonly Events $events) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $month = Carbon::parse(preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month').'-01' : now()->startOfMonth())->startOfMonth();
        $from = $month->copy()->startOfWeek(Carbon::MONDAY);
        $to = $month->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);
        $types = array_column(Lookup::options(LookupList::EventType), 'label', 'code');

        $events = Event::ofCompany($user->company)
            ->where('starts_on', '<=', $to->toDateString())->where('ends_on', '>=', $from->toDateString())
            ->withCount('leads')->orderBy('starts_on')->limit(300)->get();

        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $ymd = $d->toDateString();
            $days[] = [
                'date' => $ymd, 'day' => $d->day, 'inMonth' => $d->month === $month->month, 'today' => $d->isToday(),
                'events' => $events->filter(fn (Event $e) => $e->starts_on->toDateString() <= $ymd && $e->ends_on->toDateString() >= $ymd)
                    ->map(fn (Event $e) => ['id' => $e->id, 'name' => $e->name])->values(),
            ];
        }

        return Inertia::render('Events/Index', [
            'month' => ['value' => $month->format('Y-m'), 'label' => $month->format('F Y'), 'prev' => $month->copy()->subMonth()->format('Y-m'), 'next' => $month->copy()->addMonth()->format('Y-m')],
            'days' => $days,
            'list' => $events->filter(fn (Event $e) => $e->ends_on->gte($month) && $e->starts_on->lte($month->copy()->endOfMonth()))
                ->map(fn (Event $e) => ['id' => $e->id, 'name' => $e->name, 'type' => $types[$e->type] ?? $e->type, 'dates' => $e->dates(), 'city' => $e->city, 'leads' => $e->leads_count])->values(),
            'canManage' => Events::mayManage($user),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless(Events::mayManage($request->user()), 403);

        return Inertia::render('Events/Form', ['event' => null, 'options' => $this->options()]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Events::mayManage($request->user()), 403);
        $event = Event::create([...$this->validated($request), 'company' => $request->user()->company, 'created_by' => $request->user()->id]);

        return redirect()->route('events.show', $event)->with('status', 'Event saved. Leads can now be tagged to it.');
    }

    public function edit(Request $request, int $event): Response
    {
        abort_unless(Events::mayManage($request->user()), 403);
        $e = $this->find($request, $event);

        return Inertia::render('Events/Form', [
            'event' => [...$e->only(['id', 'name', 'type', 'city', 'venue', 'organiser', 'remarks']), 'starts_on' => $e->starts_on->toDateString(),
                'ends_on' => $e->ends_on->toDateString(), 'products' => $e->products ?? [], 'cost' => $e->cost === null ? null : (float) $e->cost],
            'options' => $this->options(),
        ]);
    }

    public function update(Request $request, int $event): RedirectResponse
    {
        abort_unless(Events::mayManage($request->user()), 403);
        $this->find($request, $event)->update($this->validated($request));

        return redirect()->route('events.show', $event)->with('status', 'Event saved.');
    }

    public function show(Request $request, int $event): Response
    {
        $user = $request->user();
        $e = $this->find($request, $event)->load('creator:id,name');
        $types = array_column(Lookup::options(LookupList::EventType), 'label', 'code');
        $products = array_column(Lookup::options(LookupList::ProductCategory), 'label', 'code');

        return Inertia::render('Events/Show', [
            'event' => [
                'id' => $e->id, 'name' => $e->name, 'type' => $types[$e->type] ?? $e->type, 'typeCode' => $e->type, 'dates' => $e->dates(),
                'city' => $e->city, 'venue' => $e->venue, 'organiser' => $e->organiser, 'remarks' => $e->remarks,
                'products' => array_map(fn ($p) => $products[$p] ?? $p, $e->products ?? []),
                'cost' => $e->cost === null ? null : (float) $e->cost, 'by' => $e->creator?->name,
            ],
            'report' => $this->events->report($e),
            'leads' => Lead::query()->visibleTo($user)->where('event_id', $e->id)->with('owner:id,name')->orderByDesc('created_at')->limit(200)->get()
                ->map(fn (Lead $l) => ['id' => $l->id, 'name' => $l->contact_name, 'hospital' => $l->hospital(), 'city' => $l->city,
                    'status' => $l->status->label(), 'owner' => $l->owner?->name, 'routed' => $l->cluster_id !== null]),
            'uploads' => $e->uploads()->with('uploader:id,name')->orderByDesc('id')->limit(20)->get()
                ->map(fn (LeadUpload $u) => ['id' => $u->id, 'file' => $u->file_name, 'at' => $u->created_at->format('j M Y, H:i'), 'by' => $u->uploader?->name,
                    'rows' => $u->rows, 'saved' => $u->saved, 'unrouted' => $u->unrouted, 'rejected' => $u->rejected]),
            'sources' => Lookup::options(LookupList::LeadSource),
            'defaultSource' => collect(Lookup::options(LookupList::LeadSource))->contains('code', $e->type) ? $e->type : null,
            'canManage' => Events::mayManage($user),
        ]);
    }

    public function upload(Request $request, int $event): RedirectResponse
    {
        abort_unless(Events::mayManage($request->user()), 403);
        $e = $this->find($request, $event);
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
            'source' => ['required', Lookup::rule(LookupList::LeadSource)],
        ], ['file.required' => 'Choose the file.', 'file.mimes' => 'Upload a CSV file (save the sheet as CSV).', 'source.required' => 'Choose the lead source.']);

        $u = $this->events->upload($request->user(), $e, $request->file('file'), $data['source']);

        return back()->with('status', "Saved {$u->saved} of {$u->rows} leads"
            .($u->unrouted ? ", {$u->unrouted} waiting for Sales Ops to route them" : '')
            .($u->rejected ? "; {$u->rejected} rejected: download them, fix and upload again" : '').'.');
    }

    /**
     * The empty lead file, with its columns.
     */
    public function template(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, BulkLeadRow::COLUMNS, escape: '');
            fputcsv($out, ['Dr. Ramesh Kumar', '98480 12345', 'ramesh@example.com', 'Urology', 'Lotus Hospitals', 'Hyderabad', '500034', 'BK ultrasound', 'Met at the stall'], escape: '');
            fclose($out);
        }, 'event-leads.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * An upload's rejected rows, with the reasons, to fix and upload again.
     */
    public function rejected(Request $request, int $event, int $upload): StreamedResponse
    {
        abort_unless(Events::mayManage($request->user()), 403);
        $u = $this->find($request, $event)->uploads()->findOrFail($upload);

        return response()->streamDownload(function () use ($u) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['line', 'name', 'reasons'], escape: '');
            foreach ($u->rejections ?? [] as $r) {
                fputcsv($out, [$r['line'], $r['name'], implode(' ', $r['reasons'])], escape: '');
            }
            fclose($out);
        }, "rejected-rows-{$u->id}.csv", ['Content-Type' => 'text/csv']);
    }

    private function find(Request $request, int $id): Event
    {
        return Event::ofCompany($request->user()->company)->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Lookup::rule(LookupList::EventType)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'city' => ['required', 'string', 'max:80'],
            'venue' => ['nullable', 'string', 'max:150'],
            'organiser' => ['nullable', 'string', 'max:150'],
            'products' => ['nullable', 'array', 'max:20'],
            'products.*' => [Lookup::rule(LookupList::ProductCategory)],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ], ['ends_on.after_or_equal' => 'The last day cannot be before the first.']);

        return [...$data, 'products' => array_values($data['products'] ?? [])];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return ['types' => Lookup::options(LookupList::EventType), 'products' => Lookup::options(LookupList::ProductCategory)];
    }
}
