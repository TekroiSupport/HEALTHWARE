<?php

namespace App\Http\Controllers;

use App\Domain\Admin\SettingsCatalog;
use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Quotations\DiscountBands;
use App\Domain\Quotations\GstTaxCode;
use App\Models\Lookup;
use App\Models\Principal;
use App\Models\SapItem;
use App\Services\AdminOverview;
use App\Services\Audit;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin, part 2 (docs/SPEC.md section 23.8): discount bands and MSP, the approval matrix, the
 * product catalog and settings. Every change is audited.
 */
class AdminMastersController extends Controller
{
    public function __construct(private readonly AdminOverview $frame, private readonly Audit $audit, private readonly Settings $settings) {}

    public function bands(Request $request): Response
    {
        return Inertia::render('Admin/Bands', [
            ...$this->frame->frame('bands', $request->user()),
            'principals' => Principal::with('bands')->orderBy('name')->get()->map(fn (Principal $p) => [
                'id' => $p->id, 'name' => $p->name,
                'bands' => $p->bands->sortBy('sort')->values()->map(fn ($b) => ['upTo' => $b->up_to_percent === null ? null : (float) $b->up_to_percent, 'approver' => $b->approver_role?->value]),
                'rule' => DiscountBands::describe($this->bandsOf($p)),
            ]),
            'approvers' => [['value' => null, 'label' => 'Sales Exec (no approval)'], ...array_map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()], [Role::Rm, Role::Support])],
            'mspLimit' => (float) config('crm.rm_msp_limit_percent'),
        ]);
    }

    public function saveBands(Request $request, int $principal): RedirectResponse
    {
        $p = Principal::with('bands')->findOrFail($principal);
        $data = $request->validate(['bands' => ['present', 'array', 'max:10'], 'bands.*.upTo' => ['nullable', 'numeric'], 'bands.*.approver' => ['nullable', Rule::in(['RM', 'SUPPORT'])]]);
        $bands = array_map(fn ($b) => ['upTo' => isset($b['upTo']) && $b['upTo'] !== '' ? round((float) $b['upTo'], 2) : null, 'approver' => isset($b['approver']) ? Role::from($b['approver']) : null], $data['bands']);
        $problems = DiscountBands::problems($bands);
        if ($problems !== []) {
            return back()->withErrors(['bands' => implode(' ', $problems)]);
        }
        $before = DiscountBands::describe($this->bandsOf($p));
        $p->setBands($bands);
        $this->audit->record($request->user(), 'changed', 'Discount bands', $p->name, ['bands' => $before], ['bands' => DiscountBands::describe($bands)]);

        return back()->with('status', "{$p->name}: bands saved. Quotations submitted from now are routed by them; those already waiting keep their route.");
    }

    public function matrix(Request $request): Response
    {
        $money = fn (float $v) => '₹'.($v >= 1e7 ? rtrim(rtrim(number_format($v / 1e7, 2), '0'), '.').' Cr' : rtrim(rtrim(number_format($v / 1e5, 2), '0'), '.').' L');
        $limit = (float) config('crm.rm_msp_limit_percent');
        $rows = [
            ['doc' => 'Quotation', 'rule' => 'Discount within a principal\'s band', 'approver' => 'As the band says (Sales Exec, RM or Sales Support)', 'sla' => '24 h, then the NSM is told', 'where' => '/admin/bands'],
            ['doc' => 'Quotation', 'rule' => 'Any line below MSP', 'approver' => 'RM (sees MSP)', 'sla' => '24 h', 'where' => null],
            ['doc' => 'Quotation', 'rule' => "A line more than {$limit}% below MSP [D4]", 'approver' => 'NSM (sees MSP and GM), after the RM', 'sla' => '24 h', 'where' => '/admin/settings'],
            ['doc' => 'Quotation', 'rule' => 'RM asks for more discount', 'approver' => 'NSM (forwarded)', 'sla' => '24 h', 'where' => null],
            ['doc' => 'New customer from a lead', 'rule' => 'Every one (GSTIN, PAN, terms)', 'approver' => 'Finance', 'sla' => '—', 'where' => null],
            ['doc' => 'Sales order', 'rule' => 'An invoice overdue more than '.config('crm.credit_hold_overdue_days').' days [D25]', 'approver' => 'Finance (credit hold)', 'sla' => '—', 'where' => '/admin/settings'],
            ['doc' => 'Dealer order', 'rule' => 'Raised by the dealer [D26]', 'approver' => 'The dealer\'s RM', 'sla' => '—', 'where' => null],
            ['doc' => 'Dealer order', 'rule' => 'A line below MSP, or raised by an RM or the NSM', 'approver' => 'NSM', 'sla' => '—', 'where' => null],
            ['doc' => 'Demo request', 'rule' => 'Every one', 'approver' => 'Demo Approver', 'sla' => '24 h, then the NSM is told', 'where' => null],
            ['doc' => 'Tender go / no-go', 'rule' => 'Estimated value up to '.$money((float) config('crm.tender_nsm_above')), 'approver' => 'RM', 'sla' => '—', 'where' => '/admin/settings'],
            ['doc' => 'Tender go / no-go', 'rule' => 'Above '.$money((float) config('crm.tender_nsm_above')), 'approver' => 'NSM', 'sla' => '—', 'where' => '/admin/settings'],
            ['doc' => 'Week plan', 'rule' => 'Every one, before Monday', 'approver' => 'The owner\'s manager (an RM\'s: the NSM)', 'sla' => 'before the week begins', 'where' => null],
        ];

        return Inertia::render('Admin/Matrix', [...$this->frame->frame('matrix', $request->user()), 'rows' => $rows]);
    }

    public function catalog(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));
        $principal = (string) $request->query('principal', '');
        $only = in_array($request->query('only'), ['no_msp', 'no_gst', 'no_product'], true) ? $request->query('only') : null;
        $page = SapItem::where('company', $request->user()->company)->where('active', true)
            ->when($q !== '', fn ($b) => $b->where(fn ($w) => $w->where('item_code', 'like', '%'.addcslashes($q, '%_\\').'%')->orWhere('name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('part_number', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->when($principal !== '', fn ($b) => $b->where('principal_code', $principal))
            ->when($only === 'no_msp', fn ($b) => $b->whereNull('msp'))
            ->when($only === 'no_gst', fn ($b) => $b->whereNull('gst_rate'))
            ->when($only === 'no_product', fn ($b) => $b->whereNull('product'))
            ->orderBy('principal_code')->orderBy('name')->paginate(50)->withQueryString();
        $base = SapItem::where('company', $request->user()->company)->where('active', true);

        return Inertia::render('Admin/Catalog', [
            ...$this->frame->frame('catalog', $request->user()),
            'items' => collect($page->items())->map(fn (SapItem $i) => [
                'code' => $i->item_code, 'name' => $i->name, 'partNumber' => $i->part_number, 'principal' => $i->principal_code,
                'mrp' => (float) $i->mrp, 'msp' => $i->msp === null ? null : (float) $i->msp,
                'gap' => $i->msp !== null && (float) $i->mrp > 0 ? round(100 * ((float) $i->mrp - (float) $i->msp) / (float) $i->mrp, 1) : null,
                'gst' => $i->gst_rate, 'product' => $i->product,
            ]),
            'pages' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(), 'total' => $page->total()],
            'counts' => ['noMsp' => (clone $base)->whereNull('msp')->count(), 'noGst' => (clone $base)->whereNull('gst_rate')->count(), 'noProduct' => (clone $base)->whereNull('product')->count()],
            'filters' => ['q' => $q, 'principal' => $principal, 'only' => $only],
            'principals' => Principal::orderBy('name')->get(['code', 'name']),
            'options' => ['gst' => GstTaxCode::RATES, 'products' => Lookup::options(LookupList::ProductCategory)],
        ]);
    }

    /** The CRM's own fields of an item: GST rate and product category. MRP and MSP are SAP's. */
    public function updateItem(Request $request, string $item): RedirectResponse
    {
        $i = SapItem::where('company', $request->user()->company)->findOrFail($item);
        $data = $request->validate(['gst_rate' => ['nullable', 'integer', Rule::in(GstTaxCode::RATES)], 'product' => ['nullable', Lookup::rule(LookupList::ProductCategory)]],
            ['gst_rate.in' => 'A GST rate SAP has a tax code for: '.implode('%, ', GstTaxCode::RATES).'%.']);
        $before = ['gst_rate' => $i->gst_rate, 'product' => $i->product];
        $i->update(['gst_rate' => $data['gst_rate'] ?? null, 'product' => $data['product'] ?? null]);
        $this->audit->record($request->user(), 'changed', 'Product', "{$i->item_code} · {$i->name}", $before, ['gst_rate' => $i->gst_rate, 'product' => $i->product]);

        return back()->with('status', "{$i->item_code} saved. New quotation versions use it.");
    }

    public function settings(Request $request): Response
    {
        $saved = DB::table('app_settings')->pluck('updated_at', 'key');

        return Inertia::render('Admin/Settings', [
            ...$this->frame->frame('settings', $request->user()),
            'settings' => collect(SettingsCatalog::all())->map(fn ($d, $key) => [
                'key' => $key, 'label' => $d['label'], 'note' => $d['note'], 'type' => $d['type'],
                'value' => $this->show(config("crm.{$key}")), 'default' => $this->show(Settings::defaultFor($key)), 'changed' => isset($saved[$key]),
            ])->values(),
        ]);
    }

    public function saveSetting(Request $request, string $key): RedirectResponse
    {
        abort_unless(array_key_exists($key, SettingsCatalog::all()), 404);
        if ($request->boolean('reset')) {
            $this->settings->reset($request->user(), $key);

            return back()->with('status', SettingsCatalog::all()[$key]['label'].': back to the default.');
        }
        $this->settings->set($request->user(), $key, $request->input('value'));

        return back()->with('status', SettingsCatalog::all()[$key]['label'].' saved.');
    }

    private function show(mixed $v): ?string
    {
        return match (true) {
            $v === null => null, is_array($v) => implode(',', $v), is_float($v) && $v == (int) $v => (string) (int) $v, default => (string) $v,
        };
    }

    /**
     * @return list<array{upTo: float|null, approver: Role|null}>
     */
    private function bandsOf(Principal $p): array
    {
        return $p->bands->sortBy('sort')->values()->map(fn ($b) => ['upTo' => $b->up_to_percent === null ? null : (float) $b->up_to_percent, 'approver' => $b->approver_role])->all();
    }
}
