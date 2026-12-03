<?php

namespace App\Http\Controllers;

use App\Domain\Activities\ActivityRules;
use App\Domain\Identity\Role;
use App\Domain\Leads\LeadFlow;
use App\Domain\Leads\LeadStatus;
use App\Domain\Lookups\LookupList;
use App\Domain\Opportunities\RoboticGate;
use App\Domain\Opportunities\Stage;
use App\Domain\Opportunities\StageGate;
use App\Domain\Quotations\QuoteCategory;
use App\Models\Account;
use App\Models\Doctor;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\Opportunity;
use App\Models\OpportunityHistory;
use App\Models\Principal;
use App\Models\QuoteVersion;
use App\Models\ToumaiProgramme;
use App\Models\User;
use App\Services\Opportunities;
use App\Services\Orders;
use App\Services\Robotics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Opportunities, stages A to F (docs/SPEC.md sections 7.3 and 7.5; board from the accepted prototype).
 */
class OpportunityController extends Controller
{
    private const CARDS_PER_STAGE = 8;

    private const PAGE_SIZE = 40;

    public function __construct(private readonly Opportunities $opportunities) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $view = $request->query('view') === 'list' ? 'list' : 'board';
        $mine = $request->boolean('mine');
        $stage = Stage::tryFrom((string) $request->query('stage'));
        $robotic = $request->query('pipeline') === 'robotic';
        $base = Opportunity::query()->visibleTo($user)->when($mine, fn (Builder $q) => $q->where('owner_id', $user->id))
            ->where('pipeline', $robotic ? 'robotic' : 'standard');
        $open = $robotic ? Stage::openRobotic() : Stage::open();
        $labels = $this->labels();

        $totals = (clone $base)->toBase()->selectRaw(
            "COUNT(*) AS total,
             SUM(CASE WHEN stage IN ('A','B','C','D','C1','C2','C3','C4') THEN 1 ELSE 0 END) AS open_count,
             SUM(CASE WHEN stage IN ('A','B','C','D','C1','C2','C3','C4') THEN expected_value ELSE 0 END) AS open_value,
             SUM(CASE stage WHEN 'A' THEN expected_value * 0.1 WHEN 'B' THEN expected_value * 0.3
                 WHEN 'C' THEN expected_value * 0.5 WHEN 'D' THEN expected_value * 0.7 ELSE 0 END) AS weighted"
        )->first();
        if ($robotic) {
            // robotic: weighted by each opportunity's own probability [D9]
            $totals->weighted = (clone $base)->whereIn('stage', array_map(fn ($s) => $s->value, $open))->with('robotic')->limit(2000)->get()
                ->sum(fn (Opportunity $o) => $o->weightedValue());
        }

        $card = fn (Opportunity $o) => [
            'id' => $o->id,
            'title' => $o->title,
            'account' => $o->account->name,
            'owner' => $o->owner?->name,
            'value' => (float) $o->expected_value,
            'closeOn' => $o->expected_close_on->format('M Y'),
            'stage' => $o->stage->value,
            'stageLabel' => $o->stage->label(),
            'principal' => $o->principal->name,
            'source' => $labels['source'][$o->source] ?? $o->source,
            'ageDays' => (int) $o->created_at->diffInDays(now()),
            // prototype: "No activity 30 d" on open opportunities
            'inactive' => $o->stage->isOpen()
                && Carbon::parse($o->last_activity_at ?? $o->created_at)->lt(now()->subDays(ActivityRules::INACTIVE_DAYS)),
        ];

        $props = [
            'view' => $view,
            'mine' => $mine,
            'pipeline' => $robotic ? 'robotic' : 'standard',
            'totals' => [
                'total' => (int) $totals->total,
                'open' => (int) $totals->open_count,
                'openValue' => (float) $totals->open_value,
                'weighted' => (float) $totals->weighted,
            ],
            'canCreate' => $user->role->maySell(),
        ];

        if ($view === 'board') {
            $columns = [];
            foreach ([...$open, $robotic ? Stage::C5 : Stage::F, Stage::E] as $s) {
                $q = (clone $base)->where('stage', $s->value);
                $columns[] = [
                    'stage' => $s->value,
                    'label' => $s->label(),
                    'count' => (clone $q)->count(),
                    'value' => (float) (clone $q)->sum('expected_value'),
                    'cards' => $q->with(['account:id,name', 'owner:id,name', 'principal:id,name'])
                        ->withMax(['activities as last_activity_at' => fn ($q) => $q->where('status', 'COMPLETED')], 'starts_at')
                        ->orderByDesc('expected_value')->limit(self::CARDS_PER_STAGE)->get()->map($card),
                    'next' => match ($s) {
                        Stage::A => 'B', Stage::B => 'C', Stage::C => 'D', Stage::D => 'F',
                        Stage::C1 => 'C2', Stage::C2 => 'C3', Stage::C3 => 'C4', Stage::C4 => 'C5', default => null
                    },
                ];
            }

            return Inertia::render('Opportunities/Index', $props + ['columns' => $columns]);
        }

        $list = (clone $base)
            ->when($stage, fn (Builder $q) => $q->where('stage', $stage->value))
            ->with(['account:id,name', 'owner:id,name', 'principal:id,name'])
            ->withMax(['activities as last_activity_at' => fn ($q) => $q->where('status', 'COMPLETED')], 'starts_at')
            ->orderByDesc('expected_value')
            ->paginate(self::PAGE_SIZE)->withQueryString()
            ->through($card);

        return Inertia::render('Opportunities/Index', $props + ['list' => $list, 'stage' => $stage?->value]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $lead = null;
        $labels = $this->labels();

        if ($request->filled('lead')) {
            $lead = Lead::query()->visibleTo($user)->findOrFail($request->integer('lead'));
            if ($lead->status !== LeadStatus::Qualified) {
                return redirect()->route('leads.show', $lead)->with('status', 'Only a qualified lead can become an opportunity.');
            }
        }

        $accountId = $request->integer('account') ?: $lead?->account_id;

        return Inertia::render('Opportunities/Form', [
            'opportunity' => null,
            'lead' => $lead === null ? null : [
                'id' => $lead->id,
                'name' => $lead->contact_name,
                'hospital' => $lead->hospital(),
                'city' => $lead->city,
                'pin' => $lead->pin,
                'hasAccount' => $lead->account_id !== null,
                'product' => $lead->product_interest,
                'source' => $labels['source'][$lead->source] ?? $lead->source,
            ],
            'defaults' => [
                'account_id' => $accountId,
                'contact_name' => $lead?->contact_name,
                'lines' => $lead === null ? [] : [['product' => $lead->product_interest, 'description' => '', 'quantity' => 1, 'unit_value' => null]],
                'title' => $lead === null ? '' : ($labels['product'][$lead->product_interest] ?? ''),
            ],
            'options' => $this->options($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $lead = null;
        if ($request->filled('lead_id')) {
            $lead = Lead::query()->visibleTo($user)->findOrFail($request->integer('lead_id'));
            abort_unless($lead->status === LeadStatus::Qualified, 422, 'Only a qualified lead can become an opportunity.');
            abort_unless($lead->owner_id === $user->id || LeadFlow::mayAssign($user->role), 403);
        }

        [$data, $lines] = $this->validated($request, null, $lead === null);
        $o = $this->opportunities->create($user, $data, $lines, $lead);

        $where = "stage {$o->stage->value}";

        return redirect()->route('opportunities.show', $o)->with('status', $lead ? "Lead converted. The opportunity is at {$where}." : "Opportunity created at {$where}.");
    }

    public function show(Request $request, int $opportunity): Response
    {
        $user = $request->user();
        $o = $this->visible($request, $opportunity)->load(['account.cluster.region:id,name', 'doctor:id,name', 'principal:id,name', 'owner:id,name', 'lines', 'history.by:id,name', 'lead:id,contact_name']);
        $labels = $this->labels();
        $mayWork = $this->mayWork($user, $o);
        // the robotic advance is read from SAP only when C5 is the next step
        $facts = $this->opportunities->facts($o, ['withAdvance' => $o->stage === Stage::C4 && $mayWork]);

        return Inertia::render('Opportunities/Show', [
            'activities' => ActivityController::panel($request->user(), 'opportunity_id', $o->id),
            'demos' => DemoController::forOpportunity($user, $o->id),
            'canRequestDemo' => $mayWork && $o->stage->isOpen(),
            'forecast' => ForecastController::forOpportunity($user, $o),
            'order' => $this->orderPanel($o, $mayWork),
            'dealer' => $o->channel === 'dealer' ? DealerOrderController::forOpportunity($user, $o, $mayWork) : null,
            'opportunity' => [
                'id' => $o->id,
                'title' => $o->title,
                'account' => ['id' => $o->account->id, 'name' => $o->account->name, 'place' => $o->account->city.' · '.$o->account->cluster->region->name.' · '.$o->account->cluster->name],
                'contact' => $o->contact(),
                'doctorId' => $o->doctor_id,
                'principal' => $o->principal->name,
                'channel' => $o->channel,
                'pipeline' => $o->pipeline,
                'stage' => $o->stage->value,
                'stageLabel' => $o->stage->label(),
                'value' => (float) $o->expected_value,
                'weighted' => $o->weightedValue(),
                'closeOn' => $o->expected_close_on->format('d M Y'),
                'source' => $labels['source'][$o->source] ?? $o->source,
                'lead' => $o->lead ? ['id' => $o->lead->id, 'name' => $o->lead->contact_name] : null,
                'owner' => $o->owner?->name,
                'lossReason' => $labels['loss'][$o->loss_reason] ?? null,
                'competitor' => $labels['competitor'][$o->competitor] ?? $o->competitor,
                'remarks' => $o->remarks,
                'lines' => $o->lines->map(fn ($l) => [
                    'product' => $labels['product'][$l->product] ?? $l->product,
                    'description' => $l->description,
                    'quantity' => (float) $l->quantity,
                    'unitValue' => $l->unit_value === null ? null : (float) $l->unit_value,
                ]),
                'history' => $o->history->sortByDesc('id')->values()->map(fn (OpportunityHistory $h) => [
                    'at' => $h->created_at->format('d M Y, H:i'),
                    'by' => $h->by?->name ?? 'System',
                    'text' => $this->describe($h, $labels),
                    'remarks' => $h->remarks,
                ]),
            ],
            // each possible move with what is still missing for it
            'moves' => $mayWork ? array_map(fn (Stage $s) => [
                'stage' => $s->value,
                'label' => $s->label(),
                'missing' => $s === Stage::E ? [] : StageGate::missing($s, $facts),
                'reopen' => ! $o->stage->isOpen(),
            ], StageGate::choices($o->stage, $user->role, $o->isRobotic())) : [],
            'robotic' => $o->isRobotic() ? $this->roboticPanel($o, $mayWork, $facts) : null,
            'options' => [
                'lossReasons' => Lookup::options(LookupList::LossReason),
                'competitors' => Lookup::options(LookupList::Competitor),
            ],
            'canEdit' => $mayWork && $o->stage->isOpen(),
            'quotes' => QuoteVersion::where('opportunity_id', $o->id)->orderByDesc('version')->get()
                ->map(fn ($v) => ['id' => $v->id, 'label' => "{$v->quote_no} v{$v->version}", 'category' => $v->categoryLabel(),
                    'status' => $v->statusLabel(), 'value' => (float) $v->total_net, 'route' => $v->route_summary]),
            'newQuoteCategories' => $mayWork && $o->stage->isOpen()
                && ! QuoteVersion::where('opportunity_id', $o->id)->whereIn('status', ['DRAFT', 'SENT_BACK', 'PENDING'])->exists()
                ? array_map(fn ($c) => ['value' => $c->value, 'label' => $c->label()], QuoteCategory::allowedNext(
                    QuoteVersion::where('opportunity_id', $o->id)->where('category', 'DQ')->whereIn('status', ['APPROVED', 'ISSUED', 'ACCEPTED'])->exists()))
                : [],
        ]);
    }

    public function edit(Request $request, int $opportunity): Response
    {
        $o = $this->visible($request, $opportunity)->load('lines');
        abort_unless($this->mayWork($request->user(), $o) && $o->stage->isOpen(), 403);

        return Inertia::render('Opportunities/Form', [
            'opportunity' => ['id' => $o->id, 'stage' => $o->stage->value],
            'lead' => null,
            'defaults' => [
                ...$o->only(['title', 'account_id', 'doctor_id', 'contact_name', 'principal_id', 'channel', 'remarks']),
                'expected_value' => (float) $o->expected_value,
                'expected_close_on' => $o->expected_close_on->toDateString(),
                'lines' => $o->lines->map(fn ($l) => ['product' => $l->product, 'description' => $l->description, 'quantity' => (float) $l->quantity, 'unit_value' => $l->unit_value === null ? null : (float) $l->unit_value]),
            ],
            'options' => $this->options($request->user()),
        ]);
    }

    public function update(Request $request, int $opportunity): RedirectResponse
    {
        $o = $this->visible($request, $opportunity);
        abort_unless($this->mayWork($request->user(), $o), 403);

        [$data, $lines] = $this->validated($request, $o, false);
        unset($data['account_id']); // the account does not change once the opportunity exists
        $this->opportunities->update($request->user(), $o, $data, $lines);

        return redirect()->route('opportunities.show', $o)->with('status', 'Opportunity saved.');
    }

    public function saveRobotic(Request $request, int $opportunity): RedirectResponse
    {
        $user = $request->user();
        $o = $this->visible($request, $opportunity)->load('robotic', 'account');
        abort_unless($o->isRobotic() && $this->mayWork($user, $o) && $o->stage->isOpen(), 403);
        $date = ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'];
        $data = $request->validate([
            'country' => ['required', 'string', 'max:60'],
            'city' => ['required', 'string', 'max:80'],
            'city_type' => ['nullable', Lookup::rule(LookupList::CityType)],
            'hotspot' => ['nullable', 'boolean'],
            'leader_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('company', $user->company)->where('active', true)],
            'surgeon_discussion_on' => $date,
            'surgeon_discussion_note' => ['nullable', 'required_with:surgeon_discussion_on', 'string', 'max:500'],
            'user_name' => ['nullable', 'string', 'max:120'],
            'influencer' => ['nullable', 'string', 'max:120'],
            'gatekeeper' => ['nullable', 'string', 'max:120'],
            'decision_maker' => ['nullable', 'string', 'max:120'],
            'competition' => ['nullable', 'array', 'max:10'],
            'competition.*' => [Lookup::rule(LookupList::RoboticCompetitor)],
            'risk_appetite' => ['nullable', Lookup::rule(LookupList::RatingLmh)],
            'financial_capability' => ['nullable', Lookup::rule(LookupList::RatingLmh)],
            'conviction_on' => $date,
            'conviction_kind' => ['nullable', 'required_with:conviction_on', Rule::in(array_keys(RoboticGate::CONVICTION))],
            'doi' => ['nullable', Lookup::rule(LookupList::DoiCurve)],
            'conviction_confirmed' => ['boolean'],
            'nego_surgeon_on' => $date,
            'nego_purchase_on' => $date,
            'nego_finance_on' => $date,
            'probability' => ['nullable', 'integer', 'min:1', 'max:100'],
            'purchase_month' => ['nullable', 'date_format:Y-m'],
        ], ['surgeon_discussion_note.required_with' => 'Say what was discussed.', 'conviction_kind.required_with' => 'Say whether it was a demo, case video or CoE visit.']);
        // only the Sales Exec who owns it confirms the surgeon is convinced (C3)
        if (($data['conviction_confirmed'] ?? false) && $o->robotic?->conviction_confirmed_at === null && $o->owner_id !== $user->id) {
            return back()->withErrors(['conviction_confirmed' => 'Only the Sales Exec who owns the opportunity confirms this.']);
        }
        app(Robotics::class)->save($user, $o, $data);

        return back()->with('status', 'Robotic details saved.');
    }

    /**
     * R11, the robotic opportunity report C1 to C5 (section 16), in the user's scope.
     */
    public function roboticReport(Request $request): Response|StreamedResponse
    {
        $user = $request->user();
        $labels = [
            'cityType' => array_column(Lookup::options(LookupList::CityType), 'label', 'code'),
            'competitor' => array_column(Lookup::options(LookupList::RoboticCompetitor), 'label', 'code'),
            'rating' => array_column(Lookup::options(LookupList::RatingLmh), 'label', 'code'),
            'doi' => array_column(Lookup::options(LookupList::DoiCurve), 'label', 'code'),
            'class' => array_column(Lookup::options(LookupList::AccountClassification), 'label', 'code'),
        ];
        $rows = Opportunity::query()->visibleTo($user)->where('pipeline', 'robotic')
            ->with(['account.cluster.region', 'owner:id,name', 'principal:id,name', 'robotic.leader:id,name', 'doctor:id,name'])
            ->orderBy('stage')->orderByDesc('expected_value')->limit(1000)->get()
            ->map(function (Opportunity $o) use ($labels) {
                $r = $o->robotic;

                return [
                    'id' => $o->id, 'title' => $o->title, 'system' => $o->principal->name, 'account' => $o->account->name, 'hcp' => $o->contact(),
                    'country' => $r?->country, 'city' => $r?->city, 'cityType' => $labels['cityType'][$r?->city_type] ?? null,
                    'hotspot' => $r?->hotspot === null ? null : ($r->hotspot ? 'Yes' : 'No'),
                    'region' => $o->account->cluster->region->name, 'cluster' => $o->account->cluster->name, 'leader' => $r?->leader?->name,
                    'competition' => implode(', ', array_map(fn ($c) => $labels['competitor'][$c] ?? $c, $r?->competition ?? [])),
                    'accountType' => $labels['class'][$o->account->classification] ?? $o->account->classification,
                    'doi' => $labels['doi'][$r?->doi] ?? null, 'riskAppetite' => $labels['rating'][$r?->risk_appetite] ?? null,
                    'financialCapability' => $labels['rating'][$r?->financial_capability] ?? null,
                    'stage' => $o->stage->value, 'stageLabel' => $o->stage->label(),
                    'probability' => $o->stage->isOpen() ? ($r?->probability ?? RoboticGate::defaultProbability($o->stage)) : ($o->stage->isWon() ? 100 : 0),
                    'month' => $r?->purchase_month, 'value' => (float) $o->expected_value, 'weighted' => round($o->weightedValue(), 2),
                    'user' => $r?->user_name, 'influencer' => $r?->influencer, 'gatekeeper' => $r?->gatekeeper, 'decisionMaker' => $r?->decision_maker,
                    'owner' => $o->owner?->name, 'remarks' => $o->remarks,
                ];
            });

        if ($request->query('format') === 'csv') {
            $columns = ['id' => 'Opportunity', 'title' => 'Title', 'system' => 'Product / system', 'account' => 'Account', 'hcp' => 'HCP', 'country' => 'Country',
                'city' => 'City', 'cityType' => 'City type', 'hotspot' => 'Hotspot', 'region' => 'Region', 'cluster' => 'Cluster', 'leader' => 'Leader',
                'competition' => 'Competition', 'accountType' => 'Account type', 'doi' => 'DoI curve', 'riskAppetite' => 'Risk appetite',
                'financialCapability' => 'Financial capability', 'stage' => 'Stage', 'probability' => 'Probability %', 'month' => 'Month of purchase',
                'value' => 'Value', 'weighted' => 'Weighted', 'user' => 'User', 'influencer' => 'Influencer', 'gatekeeper' => 'Gatekeeper',
                'decisionMaker' => 'Decision maker', 'owner' => 'Owner', 'remarks' => 'Remarks'];

            return response()->streamDownload(function () use ($rows, $columns) {
                $out = fopen('php://output', 'w');
                fputcsv($out, array_values($columns), escape: '');
                foreach ($rows as $row) {
                    // a leading = + - @ would run as a formula in a spreadsheet
                    fputcsv($out, array_map(fn ($k) => preg_replace('/^([=+\-@])/', "'$1", (string) ($row[$k] ?? '')), array_keys($columns)), escape: '');
                }
                fclose($out);
            }, 'robotic-report-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
        }

        return Inertia::render('Opportunities/RoboticReport', [
            'rows' => $rows->values(),
            'totals' => [
                'count' => $rows->count(),
                'open' => (float) $rows->filter(fn ($r) => in_array($r['stage'], ['C1', 'C2', 'C3', 'C4'], true))->sum('value'),
                'weighted' => (float) $rows->filter(fn ($r) => in_array($r['stage'], ['C1', 'C2', 'C3', 'C4'], true))->sum('weighted'),
                'byStage' => collect(['C1', 'C2', 'C3', 'C4', 'C5', 'E'])->map(fn ($s) => ['stage' => $s, 'label' => Stage::from($s)->label(),
                    'count' => $rows->where('stage', $s)->count(), 'value' => (float) $rows->where('stage', $s)->sum('value')])->values(),
            ],
        ]);
    }

    public function move(Request $request, int $opportunity): RedirectResponse
    {
        $o = $this->visible($request, $opportunity);
        abort_unless($this->mayWork($request->user(), $o), 403);

        $data = $request->validate([
            'stage' => ['required', Rule::enum(Stage::class)],
            'loss_reason' => ['nullable', Lookup::rule(LookupList::LossReason)],
            'competitor' => ['nullable', Lookup::rule(LookupList::Competitor)],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'reopen_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $to = Stage::from($data['stage']);
        $this->opportunities->move($request->user(), $o, $to, $data);

        return back()->with('status', "Opportunity moved to {$to->value} {$to->label()}.");
    }

    /**
     * The customer PO and sales order (section 13), for the opportunity screen.
     *
     * @return array<string, mixed>
     */
    private function orderPanel(Opportunity $o, bool $mayWork): array
    {
        $orders = app(Orders::class);
        $r = $orders->live($o);

        return [
            'current' => $r === null ? null : [
                'id' => $r->id, 'poNumber' => $r->po_number, 'poValue' => (float) $r->po_value,
                'statusLabel' => $r->statusLabel(), 'orderNumber' => $r->orderNumber(),
            ],
            'canRecord' => $r === null && $mayWork && $o->stage->isOpen() && $o->channel !== 'dealer' && $orders->proformas($o)->isNotEmpty(),
            'dealer' => $o->channel === 'dealer',
        ];
    }

    private function mayWork(User $user, Opportunity $o): bool
    {
        return $user->role->maySell() && ($o->owner_id === $user->id || LeadFlow::mayAssign($user->role));
    }

    private function visible(Request $request, int $id): Opportunity
    {
        return Opportunity::query()->visibleTo($request->user())->findOrFail($id);
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function validated(Request $request, ?Opportunity $existing, bool $needsSource): array
    {
        $user = $request->user();
        $accountId = $existing?->account_id ?? $request->integer('account_id');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'account_id' => [$existing ? 'nullable' : 'required', 'integer', function ($attr, $value, $fail) use ($user, $existing) {
                if ($existing === null && ! Account::query()->visibleTo($user)->whereKey($value)->exists()) {
                    $fail('Choose an account you can see.');
                }
            }],
            'doctor_id' => ['nullable', 'integer', function ($attr, $value, $fail) use ($accountId) {
                if (! Doctor::whereKey($value)->whereHas('accounts', fn ($q) => $q->whereKey($accountId))->exists()) {
                    $fail('Choose a doctor at this account.');
                }
            }],
            'contact_name' => ['nullable', 'required_without:doctor_id', 'string', 'max:120'],
            'principal_id' => ['required', 'integer', Rule::exists('principals', 'id')->where('company', $user->company)->where('active', true)],
            'channel' => ['required', Rule::in(['direct', 'dealer'])],
            'expected_value' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'expected_close_on' => ['required', 'date_format:Y-m-d', $existing ? 'nullable' : 'after_or_equal:today'],
            'source' => [$needsSource ? 'required' : 'nullable', Lookup::rule(LookupList::LeadSource)],
            'remarks' => ['nullable', 'string', 'max:2000'],
            // robotic systems start at C1 with their C1 fields (section 7.4); the pipeline is chosen once
            'pipeline' => ['nullable', Rule::in(['standard', 'robotic'])],
            'robotic.country' => ['exclude_unless:pipeline,robotic', 'required', 'string', 'max:60'],
            'robotic.city_type' => ['exclude_unless:pipeline,robotic', 'required', Lookup::rule(LookupList::CityType)],
            'robotic.hotspot' => ['exclude_unless:pipeline,robotic', 'required', 'boolean'],
            'robotic.leader_id' => ['exclude_unless:pipeline,robotic', 'required', 'integer', Rule::exists('users', 'id')->where('company', $user->company)->where('active', true)],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product' => ['required', Lookup::rule(LookupList::ProductCategory)],
            'lines.*.description' => ['required', 'string', 'max:200'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'lines.*.unit_value' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ], [
            'contact_name.required_without' => 'Choose a doctor at the account, or type the contact\'s name.',
            'robotic.city_type.required' => 'Choose the city type.',
            'robotic.hotspot.required' => 'Say whether the city is a hotspot.',
            'robotic.leader_id.required' => 'Choose the leader.',
            'lines.required' => 'Add at least one BOM line.',
            'lines.min' => 'Add at least one BOM line.',
            'lines.*.description.required' => 'Describe each line.',
            'lines.*.quantity.gt' => 'Quantity must be more than 0.',
        ]);

        $lines = $data['lines'];
        unset($data['lines']);
        $robotic = $existing === null && ($data['pipeline'] ?? 'standard') === 'robotic' ? ($data['robotic'] ?? []) : null;
        unset($data['pipeline'], $data['robotic']);
        if ($existing === null) {
            $data['robotic'] = $robotic;
        }
        if (! $needsSource) {
            unset($data['source']);
        }

        return [$data, $lines];
    }

    /**
     * @param  array<string, array<string, string>>  $labels
     */
    private function describe(OpportunityHistory $h, array $labels): string
    {
        $d = $h->details ?? [];

        return match ($h->kind) {
            'created' => 'Opportunity created at '.($h->to_stage ?? 'A').' '.Stage::from($h->to_stage ?? 'A')->label().' ('.($labels['source'][$d['source'] ?? ''] ?? '—').')'.(isset($d['lead_id']) ? ', from a lead' : ''),
            'order' => "Customer PO {$d['po_number']} recorded",
            'robotic' => 'Robotic details updated',
            'bom' => 'BOM changed: '.count($d['before'] ?? []).' → '.count($d['after'] ?? []).' lines',
            default => $h->from_stage.' '.Stage::from($h->from_stage)->label().' → '.$h->to_stage.' '.Stage::from($h->to_stage)->label()
                .(isset($d['loss_reason']) ? ' · '.($labels['loss'][$d['loss_reason']] ?? $d['loss_reason']) : '')
                .(isset($d['competitor']) ? ' · '.($labels['competitor'][$d['competitor']] ?? $d['competitor']) : ''),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function options(User $user): array
    {
        $accounts = Account::query()->visibleTo($user)->orderBy('name')->limit(500)->with('doctors:id,name')->get(['id', 'name', 'city']);

        return [
            'accounts' => $accounts->map(fn (Account $a) => [
                'id' => $a->id,
                'label' => "{$a->name} · {$a->city}",
                'doctors' => $a->doctors->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values(),
            ]),
            'principals' => Principal::where('company', $user->company)->where('active', true)->orderBy('name')->get(['id', 'name']),
            'products' => Lookup::options(LookupList::ProductCategory),
            'sources' => Lookup::options(LookupList::LeadSource),
            'cityTypes' => Lookup::options(LookupList::CityType),
            'leaders' => $this->leaders($user),
        ];
    }

    /**
     * Who can lead a robotic deal: the company's sales people.
     *
     * @return list<array{id: int, name: string}>
     */
    private function leaders(User $user): array
    {
        return User::where('company', $user->company)->where('active', true)->whereIn('role', [Role::Exec->value, Role::Rm->value, Role::Nsm->value])
            ->orderBy('name')->limit(500)->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all();
    }

    /**
     * The robotic tab (section 7.4).
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private function roboticPanel(Opportunity $o, bool $mayWork, array $facts): array
    {
        $o->loadMissing('robotic.leader', 'robotic.confirmer');
        $r = $o->robotic;
        $date = fn ($d) => $d?->toDateString();

        return [
            'fields' => [
                'country' => $r?->country, 'city' => $r?->city, 'city_type' => $r?->city_type, 'hotspot' => $r?->hotspot, 'leader_id' => $r?->leader_id,
                'surgeon_discussion_on' => $date($r?->surgeon_discussion_on), 'surgeon_discussion_note' => $r?->surgeon_discussion_note,
                'user_name' => $r?->user_name, 'influencer' => $r?->influencer, 'gatekeeper' => $r?->gatekeeper, 'decision_maker' => $r?->decision_maker,
                'competition' => $r?->competition ?? [], 'risk_appetite' => $r?->risk_appetite, 'financial_capability' => $r?->financial_capability,
                'conviction_on' => $date($r?->conviction_on), 'conviction_kind' => $r?->conviction_kind, 'doi' => $r?->doi,
                'conviction_confirmed' => $r?->conviction_confirmed_at !== null,
                'nego_surgeon_on' => $date($r?->nego_surgeon_on), 'nego_purchase_on' => $date($r?->nego_purchase_on), 'nego_finance_on' => $date($r?->nego_finance_on),
                'probability' => $r?->probability, 'purchase_month' => $r?->purchase_month,
            ],
            'confirmedBy' => $r?->confirmer?->name,
            'programme' => ToumaiProgramme::where('opportunity_id', $o->id)->value('id'),
            'accountType' => Lookup::where('list', LookupList::AccountClassification->value)->where('code', $o->account->classification)->value('label') ?? $o->account->classification,
            'region' => $o->account->cluster->region->name.' · '.$o->account->cluster->name,
            'advanceReceipts' => $o->stage === Stage::C4 && $mayWork ? app(Robotics::class)->advance($o)['receipts'] : [],
            'canEdit' => $mayWork && $o->stage->isOpen(),
            'options' => [
                'cityTypes' => Lookup::options(LookupList::CityType),
                'competitors' => Lookup::options(LookupList::RoboticCompetitor),
                'ratings' => Lookup::options(LookupList::RatingLmh),
                'doi' => Lookup::options(LookupList::DoiCurve),
                'conviction' => array_map(fn ($code, $label) => ['code' => $code, 'label' => $label], array_keys(RoboticGate::CONVICTION), RoboticGate::CONVICTION),
                'leaders' => $mayWork ? $this->leaders(request()->user()) : [],
            ],
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function labels(): array
    {
        $map = fn (LookupList $l) => array_column(Lookup::options($l), 'label', 'code');

        return [
            'source' => $map(LookupList::LeadSource),
            'product' => $map(LookupList::ProductCategory),
            'loss' => $map(LookupList::LossReason),
            'competitor' => $map(LookupList::Competitor),
        ];
    }
}
