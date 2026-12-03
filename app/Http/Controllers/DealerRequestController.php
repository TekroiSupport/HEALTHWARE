<?php

namespace App\Http\Controllers;

use App\Domain\Dealers\DealerRequests;
use App\Domain\Identity\Role;
use App\Domain\Leads\LeadStatus;
use App\Domain\Lookups\LookupList;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\SecondarySale;
use App\Models\ServiceRequest;
use App\Models\ServiceRequestEvent;
use App\Models\User;
use App\Services\DealerReports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Leads to Healthware, secondary sales and service requests (docs/SPEC.md section 12): sent by
 * a dealer from the portal, handled by Healthware (the RM over the dealer, the NSM, Sales Support).
 */
class DealerRequestController extends Controller
{
    public function __construct(private readonly DealerReports $reports) {}

    public function leads(Request $request): Response
    {
        $user = $request->user();
        $products = collect(Lookup::options(LookupList::ProductCategory))->pluck('label', 'code');

        return Inertia::render('Dealer/Leads', [
            'leads' => Lead::where('company', $user->company)->where('referred_by_dealer', $user->dealer_card_code)
                ->with(['owner:id,name', 'account:id,name'])->latest('id')->limit(200)->get()
                ->map(fn (Lead $l) => [
                    'id' => $l->id, 'name' => $l->contact_name, 'hospital' => $l->account?->name ?? $l->hospital_name, 'city' => $l->city,
                    'product' => $products[$l->product_interest] ?? $l->product_interest, 'at' => $l->created_at->format('d M Y'),
                    'owner' => $l->owner?->name,
                    // a dealer sees where its lead stands, not Healthware's working notes
                    'status' => match ($l->status) {
                        LeadStatus::New => 'With Healthware',
                        LeadStatus::Converted => 'Opportunity opened',
                        default => $l->status->label(),
                    },
                ])->values(),
            'options' => ['products' => Lookup::options(LookupList::ProductCategory), 'specialties' => Lookup::options(LookupList::Specialty)],
        ]);
    }

    public function storeLead(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'contact_name' => ['required', 'string', 'max:120'],
            'mobile' => ['nullable', 'string', 'max:20'],
            'specialty' => ['nullable', Lookup::rule(LookupList::Specialty)],
            'hospital_name' => ['required', 'string', 'max:150'],
            'city' => ['required', 'string', 'max:80'],
            'pin' => ['nullable', 'digits:6'],
            'product_interest' => ['required', Lookup::rule(LookupList::ProductCategory)],
            'requirement' => ['nullable', 'string', 'max:2000'],
        ], [], ['contact_name' => 'doctor', 'hospital_name' => 'hospital', 'product_interest' => 'product interest']);
        $this->reports->registerLead($request->user(), $data);

        return back()->with('status', 'Sent to Healthware. The team for that area will take it up.');
    }

    public function sales(Request $request): Response
    {
        $user = $request->user();
        $sales = SecondarySale::query()->visibleTo($user)->with('decider:id,name')->latest('id')->limit(300)->get();

        return Inertia::render('Dealer/SecondarySales', [
            'sales' => $sales->map(fn (SecondarySale $s) => [
                'id' => $s->id, 'ref' => $s->reference(), 'dealer' => $s->dealer_name, 'hospital' => $s->hospital, 'city' => $s->city,
                'item' => $s->item_name, 'itemCode' => $s->item_code, 'quantity' => (float) $s->quantity, 'value' => (float) $s->value,
                'soldOn' => $s->sold_on->format('d M Y'), 'serial' => $s->serial, 'status' => $s->status, 'statusLabel' => DealerRequests::label($s->status),
                'remarks' => $s->remarks, 'decidedBy' => $s->decider?->name,
                'canDecide' => $s->status === DealerRequests::SUBMITTED && $this->reports->mayHandle($user, $s->owner_id),
            ])->values(),
            'isDealer' => $user->role === Role::Dealer,
        ]);
    }

    public function storeSale(Request $request): RedirectResponse
    {
        $this->dealerOnly($request->user());
        $data = $request->validate([
            'hospital' => ['required', 'string', 'max:150'],
            'city' => ['required', 'string', 'max:80'],
            'item_code' => ['required', 'string', 'max:50'],
            'quantity' => ['required', 'numeric', 'max:100000'],
            'value' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'sold_on' => ['required', 'date', 'before_or_equal:today'],
            'serial' => ['nullable', 'string', 'max:36'],
        ], [], ['sold_on' => 'sale date', 'item_code' => 'item']);
        $sale = $this->reports->recordSale($request->user(), $data);

        return back()->with('status', "Secondary sale {$sale->reference()} sent to Healthware for verification.");
    }

    public function decideSale(Request $request, int $sale): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['verify', 'reject'])], 'remarks' => ['nullable', 'string', 'max:500']]);
        $this->reports->decideSale($request->user(), SecondarySale::query()->visibleTo($request->user())->findOrFail($sale), $data['action'], $data['remarks'] ?? null);

        return back()->with('status', $data['action'] === 'verify' ? 'Verified.' : 'Rejected. The dealer will see your remarks.');
    }

    public function services(Request $request): Response
    {
        $user = $request->user();
        $isDealer = $user->role === Role::Dealer;
        $units = [];
        $sapError = null;
        if ($isDealer) {
            try {
                $units = array_map(fn ($u) => ['card' => $u['card'], 'label' => "{$u['serial']} · {$u['name']}"], $this->reports->dealerUnits($user));
            } catch (Throwable) {
                $sapError = 'Your units could not be read from SAP just now: choose the item instead.';
            }
        }

        return Inertia::render('Dealer/ServiceRequests', [
            'requests' => ServiceRequest::query()->visibleTo($user)->with('engineer:id,name')->latest('id')->limit(300)->get()
                ->map(fn (ServiceRequest $r) => $this->serviceRow($r))->values(),
            'isDealer' => $isDealer,
            'units' => $units,
            'sapError' => $sapError,
        ]);
    }

    public function storeService(Request $request): RedirectResponse
    {
        $this->dealerOnly($request->user());
        $data = $request->validate([
            'card' => ['nullable', 'integer'],
            'item_code' => ['nullable', 'string', 'max:50'],
            'hospital' => ['required', 'string', 'max:150'],
            'issue' => ['required', 'string', 'max:2000'],
        ]);
        $sr = $this->reports->raiseService($request->user(), $data);

        return redirect()->route('service-requests.show', $sr->id)->with('status', "Service request {$sr->reference()} raised. Healthware responds within ".config('crm.service_response_hours').' hours.');
    }

    public function showService(Request $request, int $service): Response
    {
        $user = $request->user();
        $r = ServiceRequest::query()->visibleTo($user)->with(['engineer:id,name', 'events.by:id,name', 'events.engineer:id,name'])->findOrFail($service);
        $isDealer = $user->role === Role::Dealer;
        $mayAct = $isDealer || $this->reports->mayHandle($user, $r->owner_id);

        return Inertia::render('Dealer/ServiceRequest', [
            'request' => [
                ...$this->serviceRow($r),
                'history' => $r->events->map(fn (ServiceRequestEvent $e) => [
                    'status' => $e->to_status === null ? null : DealerRequests::label($e->to_status), 'engineer' => $e->engineer?->name,
                    'note' => $e->note, 'by' => $e->by?->name, 'at' => $e->created_at?->format('d M Y, H:i'),
                ])->values(),
            ],
            'moves' => $mayAct ? array_map(fn ($s) => ['value' => $s, 'label' => DealerRequests::label($s)], DealerRequests::serviceMoves($r->status, $isDealer)) : [],
            // who Healthware can assign: its own active people
            'engineers' => $mayAct && ! $isDealer ? User::where('company', $user->company)->where('active', true)
                ->whereIn('role', [Role::ClinicalApps->value, Role::Support->value, Role::Exec->value, Role::Rm->value])->orderBy('name')->limit(300)->get(['id', 'name', 'role'])
                ->map(fn ($u) => ['id' => $u->id, 'label' => "{$u->name} · {$u->role->label()}"])->values() : [],
            'isDealer' => $isDealer,
        ]);
    }

    public function moveService(Request $request, int $service): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', Rule::in([DealerRequests::OPEN, DealerRequests::IN_PROGRESS, DealerRequests::RESOLVED, DealerRequests::CLOSED])],
            'note' => ['nullable', 'string', 'max:2000'],
            'engineer_id' => ['nullable', 'integer'],
        ]);
        $sr = ServiceRequest::query()->visibleTo($request->user())->findOrFail($service);
        $this->reports->moveService($request->user(), $sr, $data['to'], $data['note'] ?? null, isset($data['engineer_id']) ? (int) $data['engineer_id'] : null);

        return back()->with('status', 'Updated: '.DealerRequests::label($data['to']).'.');
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceRow(ServiceRequest $r): array
    {
        return [
            'id' => $r->id, 'ref' => $r->reference(), 'dealer' => $r->dealer_name, 'hospital' => $r->hospital, 'item' => $r->item_name,
            'serial' => $r->serial, 'issue' => $r->issue, 'status' => $r->status, 'statusLabel' => DealerRequests::label($r->status),
            'engineer' => $r->engineer?->name, 'at' => $r->created_at->format('d M Y, H:i'), 'respondBy' => $r->respond_by->format('d M Y, H:i'),
            'overdue' => DealerRequests::overdue($r->status, $r->respond_by->toDateTimeString(), now()->toDateTimeString()),
        ];
    }

    private function dealerOnly(User $user): void
    {
        abort_unless($user->role === Role::Dealer && $user->dealer_card_code !== null, 403, 'Dealers send these from the portal.');
    }
}
