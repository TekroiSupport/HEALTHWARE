<?php

namespace App\Http\Controllers;

use App\Domain\Accounts\IndianState;
use App\Domain\Leads\LeadFlow;
use App\Domain\Orders\OrderRules;
use App\Models\CustomerRequest;
use App\Models\Opportunity;
use App\Models\OrderRequest;
use App\Models\User;
use App\Sap\SapCatalog;
use App\Services\Orders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Customer PO, customer creation request, credit hold and sales order (docs/SPEC.md sections 8.2, 13).
 */
class OrderController extends Controller
{
    public function __construct(private readonly Orders $orders) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $finance = $this->orders->mayDecide($user);
        $rows = OrderRequest::query()->visibleTo($user)->with(['opportunity:id,title', 'account:id,name', 'job', 'creator:id,name'])
            ->latest('id')->limit(200)->get();

        return Inertia::render('Orders/Index', [
            'orders' => $rows->map(fn (OrderRequest $r) => $this->row($r))->values(),
            'isFinance' => $finance,
            'customerRequests' => $finance ? CustomerRequest::where('status', CustomerRequest::PENDING)->whereHas('account', fn ($q) => $q->where('company', $request->user()->company))->with(['account:id,name,city', 'creator:id,name'])
                ->oldest('id')->limit(100)->get()->map(fn (CustomerRequest $c) => [
                    'id' => $c->id, 'account' => $c->account->name.' · '.$c->account->city, 'by' => $c->creator->name,
                    'at' => $c->created_at->format('d M Y'),
                    'order' => OrderRequest::where('account_id', $c->account_id)->where('status', OrderRules::CUSTOMER_PENDING)->value('id'),
                ])->values() : [],
        ]);
    }

    public function create(Request $request, int $opportunity): Response
    {
        $user = $request->user();
        $o = $this->workable($user, $opportunity);
        $sapError = null;
        $needsCustomer = false;
        try {
            $needsCustomer = $this->orders->needsCustomer($o->account);
        } catch (ValidationException $e) {
            $sapError = Orders::SAP_DOWN;
        }
        $pending = $this->orders->pendingCustomerRequest($o->account);

        return Inertia::render('Orders/Create', [
            'opportunity' => ['id' => $o->id, 'title' => $o->title, 'account' => $o->account->name, 'channel' => $o->channel],
            'existing' => $this->orders->live($o)?->id,
            'proformas' => $this->orders->proformas($o)->map(fn ($v) => [
                'id' => $v->id, 'label' => "{$v->quote_no} v{$v->version} · issued {$v->issued_at?->format('d M Y')}",
                'value' => (float) $v->total_net, 'posted' => $this->orders->piJob($v)?->sap_docnum !== null,
            ])->values(),
            'tolerance' => (float) config('crm.po_pi_tolerance_percent'),
            'needsCustomer' => $needsCustomer && $pending === null,
            'customerPending' => $needsCustomer && $pending !== null,
            'sapError' => $sapError,
            'customerDefaults' => $this->customerDefaults($o),
            'options' => $this->customerOptions($needsCustomer && $pending === null),
        ]);
    }

    public function store(Request $request, int $opportunity): RedirectResponse
    {
        $user = $request->user();
        $o = $this->workable($user, $opportunity);
        $data = $request->validate([
            'quote_version_id' => ['required', 'integer'],
            'po_number' => ['required', 'string', 'max:60'],
            'po_date' => ['required', 'date', 'before_or_equal:today'],
            'po_value' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'deliver_by' => ['required', 'date', 'after_or_equal:today'],
            'po_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [], ['po_file' => 'customer PO file', 'deliver_by' => 'delivery date']);
        $customer = $request->has('customer') ? $this->validatedCustomer($request) : null;

        $r = $this->orders->submit($user, $o, $data, $request->file('po_file'), $customer);

        return redirect()->route('orders.show', $r->id)->with('status', match ($r->status) {
            OrderRules::CUSTOMER_PENDING => 'Customer PO recorded. Finance will review the customer details.',
            OrderRules::CREDIT_HOLD => 'Customer PO recorded. It is on credit hold until Finance decides.',
            default => 'Customer PO recorded. The sales order is on its way to SAP.',
        });
    }

    public function show(Request $request, int $order): Response
    {
        $user = $request->user();
        $r = OrderRequest::query()->visibleTo($user)->with(['opportunity.owner:id,name', 'account', 'proforma', 'job', 'creator:id,name', 'decider:id,name'])->findOrFail($order);
        $requests = CustomerRequest::where('account_id', $r->account_id)->with(['creator:id,name', 'decider:id,name', 'job'])->latest('id')->limit(10)->get();
        $pending = $requests->firstWhere('status', CustomerRequest::PENDING);
        $mayWork = $this->mayWork($user, $r->opportunity);
        $canResend = $mayWork && $r->status === OrderRules::CUSTOMER_PENDING && $pending === null;

        return Inertia::render('Orders/Show', [
            'order' => [
                ...$this->row($r),
                'poDate' => $r->po_date->format('d M Y'),
                'deliverBy' => $r->deliver_by->format('d M Y'),
                'proforma' => "{$r->proforma->quote_no} v{$r->proforma->version}",
                'piValue' => (float) $r->proforma->total_net,
                'fileName' => $r->po_file_name,
                'overdue' => $r->overdue ?? [],
                'overdueDays' => (int) config('crm.credit_hold_overdue_days'),
                'remarks' => $r->remarks,
                'decidedBy' => $r->decider?->name,
                'decidedAt' => $r->decided_at?->format('d M Y, H:i'),
                'postingError' => $r->job?->status?->value === 'failed' ? $r->job->error : null,
            ],
            'customerRequests' => $requests->map(fn (CustomerRequest $c) => [
                'id' => $c->id,
                'status' => $c->status,
                'statusLabel' => match ($c->status) {
                    CustomerRequest::PENDING => 'Waiting for Finance', CustomerRequest::APPROVED => 'Approved', default => 'Rejected'
                },
                'gstin' => $c->gstin ?? 'Not registered for GST',
                'pan' => $c->pan,
                'payTerms' => $c->pay_terms_name,
                'bill' => "{$c->bill_street}, {$c->bill_city} {$c->bill_pin}, ".IndianState::name($c->bill_state),
                'ship' => "{$c->ship_street}, {$c->ship_city} {$c->ship_pin}, ".IndianState::name($c->ship_state),
                'gstFile' => $c->gst_file_name,
                'panFile' => $c->pan_file_name,
                'by' => $c->creator->name,
                'at' => $c->created_at->format('d M Y, H:i'),
                'remarks' => $c->remarks,
                'decidedBy' => $c->decider?->name,
                'posted' => $c->job?->status?->value === 'posted',
            ])->values(),
            'canDecide' => $this->orders->mayDecide($user),
            'serials' => SerialController::panel($user, $r),
            'canResend' => $canResend,
            'customerDefaults' => $canResend ? $this->customerDefaults($r->opportunity) : null,
            'options' => $this->customerOptions($canResend),
        ]);
    }

    public function resendCustomer(Request $request, int $order): RedirectResponse
    {
        $user = $request->user();
        $r = OrderRequest::query()->visibleTo($user)->with('opportunity', 'account')->findOrFail($order);
        abort_unless($this->mayWork($user, $r->opportunity), 403);
        $this->orders->resubmitCustomer($user, $r, $this->validatedCustomer($request));

        return back()->with('status', 'Customer details sent to Finance.');
    }

    public function decideCustomer(Request $request, int $customerRequest): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['approve', 'reject'])], 'remarks' => ['nullable', 'string', 'max:500']]);
        $this->orders->decideCustomer($request->user(), CustomerRequest::whereHas('account', fn ($q) => $q->where('company', $request->user()->company))->findOrFail($customerRequest), $data['action'], $data['remarks'] ?? null);

        return back()->with('status', $data['action'] === 'approve' ? 'Approved. The customer is being created in SAP.' : 'Rejected. The Sales Exec will see your remarks.');
    }

    public function decideHold(Request $request, int $order): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['release', 'reject'])], 'remarks' => ['nullable', 'string', 'max:500']]);
        $r = OrderRequest::query()->visibleTo($request->user())->findOrFail($order);
        $this->orders->decideHold($request->user(), $r, $data['action'], $data['remarks'] ?? null);

        return back()->with('status', $data['action'] === 'release' ? 'Released. The sales order is on its way to SAP.' : 'Order rejected.');
    }

    public function poFile(Request $request, int $order): StreamedResponse
    {
        $r = OrderRequest::query()->visibleTo($request->user())->findOrFail($order);

        return Storage::disk('local')->download($r->po_file, $r->po_file_name);
    }

    /**
     * @param  'gst'|'pan'  $kind
     */
    public function customerFile(Request $request, int $customerRequest, string $kind): StreamedResponse
    {
        $c = CustomerRequest::whereHas('account', fn ($q) => $q->where('company', $request->user()->company))->findOrFail($customerRequest);
        abort_unless($this->orders->mayDecide($request->user())
            || OrderRequest::query()->visibleTo($request->user())->where('account_id', $c->account_id)->exists(), 404);
        $path = $kind === 'gst' ? $c->gst_file : $c->pan_file;
        abort_if($path === null, 404);

        return Storage::disk('local')->download($path, $kind === 'gst' ? $c->gst_file_name : $c->pan_file_name);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(OrderRequest $r): array
    {
        return [
            'id' => $r->id,
            'opportunity' => ['id' => $r->opportunity_id, 'title' => $r->opportunity->title],
            'account' => $r->account->name,
            'poNumber' => $r->po_number,
            'poValue' => (float) $r->po_value,
            'status' => $r->orderNumber() !== null ? OrderRules::ORDERED : $r->status,
            'statusLabel' => $r->statusLabel(),
            'orderNumber' => $r->orderNumber(),
            'by' => $r->creator?->name,
            'at' => $r->created_at->format('d M Y'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedCustomer(Request $request): array
    {
        $request->merge(['customer' => [
            ...$request->input('customer', []),
            'gstin' => strtoupper(trim((string) $request->input('customer.gstin'))) ?: null,
            'pan' => strtoupper(trim((string) $request->input('customer.pan'))),
        ]]);
        $terms = $this->paymentTerms();
        $states = array_keys(IndianState::ALL);
        $c = $request->validate([
            'customer.gstin' => ['nullable', 'string', 'size:15'],
            'customer.pan' => ['required', 'string', 'size:10'],
            'customer.pay_terms_code' => ['required', 'integer', Rule::in(array_column($terms, 'code'))],
            'customer.bill_street' => ['required', 'string', 'max:100'],
            'customer.bill_city' => ['required', 'string', 'max:80'],
            'customer.bill_pin' => ['required', 'digits:6'],
            'customer.bill_state' => ['required', Rule::in($states)],
            'customer.ship_same' => ['boolean'],
            'customer.ship_street' => ['exclude_if:customer.ship_same,true', 'required', 'string', 'max:100'],
            'customer.ship_city' => ['exclude_if:customer.ship_same,true', 'required', 'string', 'max:80'],
            'customer.ship_pin' => ['exclude_if:customer.ship_same,true', 'required', 'digits:6'],
            'customer.ship_state' => ['exclude_if:customer.ship_same,true', 'required', Rule::in($states)],
            'customer.gst_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'customer.pan_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [], [
            'customer.pan' => 'PAN', 'customer.gstin' => 'GSTIN', 'customer.pay_terms_code' => 'payment terms',
            'customer.bill_street' => 'billing address', 'customer.bill_city' => 'city', 'customer.bill_pin' => 'PIN', 'customer.bill_state' => 'state',
            'customer.ship_street' => 'shipping address', 'customer.ship_city' => 'city', 'customer.ship_pin' => 'PIN', 'customer.ship_state' => 'state',
            'customer.gst_file' => 'GST certificate', 'customer.pan_file' => 'PAN card',
        ])['customer'];

        return [
            ...$c,
            'pay_terms_name' => collect($terms)->firstWhere('code', (int) $c['pay_terms_code'])['name'],
            'gst_file' => $request->file('customer.gst_file'),
            'pan_file' => $request->file('customer.pan_file'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function customerDefaults(Opportunity $o): array
    {
        $a = $o->account;

        return [
            'gstin' => $a->gstin ?? '', 'pan' => $a->pan ?? ($a->gstin ? substr($a->gstin, 2, 10) : ''),
            'bill_street' => mb_substr(trim($a->address.($a->area ? ", {$a->area}" : '')), 0, 100), 'bill_city' => $a->city, 'bill_pin' => $a->pin ?? '', 'bill_state' => $a->state ?? '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function customerOptions(bool $needed): array
    {
        if (! $needed) {
            return ['terms' => [], 'states' => []];
        }
        try {
            $terms = $this->paymentTerms();
        } catch (Throwable) {
            $terms = [];
        }

        return ['terms' => $terms, 'states' => IndianState::options()];
    }

    /**
     * SAP's payment terms, read at most hourly.
     *
     * @return list<array{code: int, name: string}>
     */
    private function paymentTerms(): array
    {
        return Cache::remember('sap.payment_terms', 3600, fn () => app(SapCatalog::class)->paymentTerms());
    }

    private function mayWork(User $user, Opportunity $o): bool
    {
        return $user->role->maySell() && ($o->owner_id === $user->id || LeadFlow::mayAssign($user->role));
    }

    private function workable(User $user, int $id): Opportunity
    {
        $o = Opportunity::query()->visibleTo($user)->with('account')->findOrFail($id);
        abort_unless($this->mayWork($user, $o), 403, 'Only the owner or their manager records the customer PO.');

        return $o;
    }
}
