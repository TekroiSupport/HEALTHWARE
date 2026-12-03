<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Models\DealerOrder;
use App\Models\Installation;
use App\Models\OrderRequest;
use App\Models\SerialAllocation;
use App\Models\User;
use App\Services\Serials;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Serial traceability: delivered units, their end users and installations (docs/SPEC.md section 12).
 */
class SerialController extends Controller
{
    /** Roles that record installations. */
    private const WORKERS = [Role::Exec, Role::Rm, Role::Nsm, Role::Support];

    /** Roles that give serials to end users: also the dealer, who knows where each unit went. */
    private const ALLOCATORS = [...self::WORKERS, Role::Dealer];

    public function __construct(private readonly Serials $serials) {}

    public function index(Request $request): Response
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 60);

        return Inertia::render('Serials/Index', ['q' => $q, ...$this->serials->trace($request->user(), $q)]);
    }

    /**
     * The serials panel of an order screen.
     *
     * @return array<string, mixed>
     */
    public static function panel(User $user, DealerOrder|OrderRequest $order): array
    {
        if ($order->orderNumber() === null) {
            return ['units' => [], 'sapError' => null, 'ready' => false, 'canWork' => false, 'canInstall' => false, 'endUserLines' => []];
        }
        try {
            $units = app(Serials::class)->forOrder($order);
            $error = null;
        } catch (Throwable) {
            $units = [];
            $error = Serials::SAP_DOWN;
        }

        return [
            'units' => $units,
            'sapError' => $error,
            'ready' => true,
            'canWork' => in_array($user->role, self::ALLOCATORS, true),
            'canInstall' => in_array($user->role, self::WORKERS, true),
            // the end-user PO lines a dealer order serves, by item
            'endUserLines' => $order instanceof DealerOrder ? $order->lines()->with('links.poLine.po')->get()
                ->flatMap(fn ($l) => $l->links->map(fn ($k) => ['id' => $k->poLine->id, 'item' => $l->item_code,
                    'label' => "{$k->poLine->po->reference()} · {$k->poLine->po->organisation} · ".(float) $k->quantity.' linked']))->unique('id')->values()->all() : [],
            'base' => $order instanceof DealerOrder ? "/dealer-orders/{$order->id}" : "/orders/{$order->id}",
        ];
    }

    public function allocate(Request $request, int $order, int $card): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, self::ALLOCATORS, true), 403);
        $data = $request->validate(['end_user_po_line_id' => ['required', 'integer']]);
        $this->serials->allocate($request->user(), DealerOrder::query()->visibleTo($request->user())->findOrFail($order), $card, (int) $data['end_user_po_line_id']);

        return back()->with('status', 'Serial given to the end user.');
    }

    public function unallocate(Request $request, int $allocation): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, self::ALLOCATORS, true), 403);
        $a = SerialAllocation::findOrFail($allocation);
        DealerOrder::query()->visibleTo($request->user())->findOrFail($a->dealer_order_id);
        $this->serials->unallocate($a);

        return back()->with('status', 'Allocation removed.');
    }

    public function installDealer(Request $request, int $order, int $card): RedirectResponse
    {
        return $this->install($request, DealerOrder::query()->visibleTo($request->user())->findOrFail($order), $card);
    }

    public function installDirect(Request $request, int $order, int $card): RedirectResponse
    {
        return $this->install($request, OrderRequest::query()->visibleTo($request->user())->findOrFail($order), $card);
    }

    public function report(Request $request, int $installation): StreamedResponse
    {
        $i = Installation::findOrFail($installation);
        $visible = $i->dealer_order_id !== null
            ? DealerOrder::query()->visibleTo($request->user())->whereKey($i->dealer_order_id)->exists()
            : OrderRequest::query()->visibleTo($request->user())->whereKey($i->order_request_id)->exists();
        abort_unless($visible, 404);

        return Storage::disk('local')->download($i->report_file, $i->report_file_name);
    }

    private function install(Request $request, DealerOrder|OrderRequest $order, int $card): RedirectResponse
    {
        $this->mustWork($request->user());
        $data = $request->validate([
            'installed_on' => ['required', 'date'],
            'location' => ['required', 'string', 'max:254'],
            'report' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ], [], ['report' => 'installation report', 'location' => 'installed at']);
        $i = $this->serials->install($request->user(), $order, $card, $data['installed_on'], $data['location'], $request->file('report'));

        return back()->with('status', "Installation {$i->reference()} recorded. SAP's equipment card is being updated.");
    }

    private function mustWork(User $user): void
    {
        abort_unless(in_array($user->role, self::WORKERS, true), 403);
    }
}
