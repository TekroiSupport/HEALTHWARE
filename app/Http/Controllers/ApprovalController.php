<?php

namespace App\Http\Controllers;

use App\Domain\Quotations\LinePrice;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\QuoteLine;
use App\Models\QuoteVersion;
use App\Services\QuoteApprovals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Approvals (docs/SPEC.md section 9.3; screen from the accepted prototype). An approver
 * sees what waits for them with everything needed to decide, including on a phone; a
 * Sales Exec sees their own submissions, read-only.
 */
class ApprovalController extends Controller
{
    private const LIMIT = 50;

    public function __construct(private readonly QuoteApprovals $approvals) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $seesMsp = $user->role->seesMsp();
        $seesMargin = $user->role->seesMargin();

        $waiting = QuoteVersion::query()->visibleTo($user)
            ->where('status', QuoteWorkflow::PENDING)
            ->with(['lines', 'opportunity.account:id,name', 'opportunity.principal:id,name', 'opportunity.owner:id,name', 'creator:id,name'])
            ->orderBy('submitted_at')
            ->limit(200)->get()
            ->filter(fn (QuoteVersion $v) => $this->approvals->mayDecide($user, $v))
            ->take(self::LIMIT)->values();

        $mine = QuoteVersion::query()->visibleTo($user)
            ->where('created_by', $user->id)
            ->whereNotNull('submitted_at')
            ->with(['opportunity.account:id,name', 'approvals' => fn ($q) => $q->latest('id')])
            ->orderByDesc('submitted_at')->limit(30)->get();

        return Inertia::render('Approvals/Index', [
            'waiting' => $waiting->map(fn (QuoteVersion $v) => $this->card($v, $seesMsp, $seesMargin)),
            'mine' => $mine->map(fn (QuoteVersion $v) => [
                'id' => $v->id,
                'label' => "{$v->quote_no} · v{$v->version}",
                'account' => $v->opportunity->account->name,
                'category' => $v->categoryLabel(),
                'status' => $v->statusLabel(),
                'value' => (float) $v->total_net,
                'route' => $v->route_summary,
                'lastRemark' => $v->approvals->first(fn ($a) => $a->remarks !== null)?->remarks,
            ]),
            'focus' => $request->integer('version') ?: null,
        ]);
    }

    public function decide(Request $request, int $version): RedirectResponse
    {
        $v = QuoteVersion::query()->visibleTo($request->user())->findOrFail($version);
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'send_back', 'forward'])],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->approvals->decide($request->user(), $v, $data['action'], $data['remarks'] ?? null);

        $done = ['approve' => 'Approved', 'reject' => 'Rejected', 'send_back' => 'Sent back', 'forward' => 'Forwarded to the NSM'][$data['action']];

        return back()->with('status', "{$done}: {$v->quote_no} v{$v->version}. The Sales Exec has been told.");
    }

    /**
     * Everything an approver needs (section 9.3): customer, opportunity, principal, items,
     * quantity, list price, discount, MSP, proposed price, total, margin (NSM only),
     * reasons, and the previous version for comparison.
     *
     * @return array<string, mixed>
     */
    private function card(QuoteVersion $v, bool $seesMsp, bool $seesMargin): array
    {
        $previous = QuoteVersion::where('opportunity_id', $v->opportunity_id)->where('version', '<', $v->version)
            ->orderByDesc('version')->first(['id', 'version', 'category', 'dq_sequence', 'total_net', 'status']);
        $cost = 0.0;
        $costKnown = true;

        $lines = $v->lines->map(function (QuoteLine $l) use ($seesMsp, $seesMargin, &$cost, &$costKnown) {
            $p = LinePrice::of((float) $l->mrp, (float) $l->discount_percent, (float) $l->quantity);
            $c = $l->getAttribute('cost');
            $c === null ? $costKnown = false : $cost += (float) $c * (float) $l->quantity;

            return [
                'name' => $l->name,
                'partNumber' => $l->part_number,
                'quantity' => (float) $l->quantity,
                'mrp' => (float) $l->mrp,
                'discountPercent' => (float) $l->discount_percent,
                'netUnit' => $p->netUnit,
                'msp' => $seesMsp && $l->msp !== null ? (float) $l->msp : null,
                'belowMspPercent' => $seesMsp ? (float) $l->below_msp_percent : null,
                'mspReason' => $seesMsp ? $l->msp_reason : null,
                'marginPercent' => $seesMargin ? $p->marginPercent($c === null ? null : (float) $c) : null,
            ];
        });

        $net = (float) $v->total_net;

        return [
            'id' => $v->id,
            'label' => "{$v->quote_no} · v{$v->version}",
            'category' => $v->categoryLabel(),
            'status' => $v->statusLabel(),
            'pendingRole' => $v->pending_role?->value,
            'account' => $v->opportunity->account->name,
            'opportunity' => ['id' => $v->opportunity_id, 'title' => $v->opportunity->title],
            'principal' => $v->opportunity->principal->name,
            'owner' => $v->opportunity->owner?->name,
            'submittedAt' => $v->submitted_at?->diffForHumans(),
            'route' => $v->route_summary,
            'totalMrp' => (float) $v->total_mrp,
            'totalNet' => $net,
            'marginPercent' => $seesMargin && $costKnown && $net > 0 ? round(($net - $cost) / $net * 100, 1) : null,
            'remarks' => $v->remarks,
            'lines' => $lines,
            'previous' => $previous === null ? null : [
                'id' => $previous->id,
                'label' => "v{$previous->version} · ".$previous->categoryLabel(),
                'totalNet' => (float) $previous->total_net,
                'status' => $previous->statusLabel(),
            ],
        ];
    }
}
