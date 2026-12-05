<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use App\Domain\Posting\Reconciliation;
use App\Models\QueueItem;
use App\Models\ReconciliationIssue;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Sap\DocumentType;
use App\Services\CrmQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Changes that have not reached SAP yet, and the ones SAP refused, with SAP's
 * own message (docs/SPEC.md section 6). Mandatory for go-live.
 */
class NotYetPostedController extends Controller
{
    private const PAGE_SIZE = 50;

    public function index(Request $request): Response
    {
        $show = in_array($request->query('show'), ['posted', 'check'], true) ? (string) $request->query('show') : 'open';
        if ($show === 'check') {
            return $this->check($request);
        }

        $items = self::visibleTo($request->user())
            ->when(
                $show === 'open',
                fn ($q) => $q->where('status', '!=', QueueStatus::Posted->value)->orderByRaw("CASE WHEN status = 'failed' THEN 0 ELSE 1 END")->orderBy('id'),
                fn ($q) => $q->where('status', QueueStatus::Posted->value)->orderByDesc('posted_at'),
            )
            ->with('user:id,name')
            ->limit(self::PAGE_SIZE)
            ->get()
            ->map(fn (QueueItem $item) => [
                'id' => $item->id,
                'what' => $item->doc_type->label(),
                'record' => $item->record_type.' #'.$item->record_id.($item->record_version > 1 ? ' v'.$item->record_version : ''),
                'by' => $item->user?->name,
                'status' => $item->status->value,
                'statusLabel' => $item->status->label(),
                'attempts' => $item->attempts,
                'error' => $item->error,
                'docNum' => $item->sap_docnum,
                'queuedAt' => $item->created_at->format('d M, H:i'),
                'postedAt' => $item->posted_at?->format('d M, H:i'),
                'nextAttemptAt' => $item->next_attempt_at?->format('H:i'),
            ]);

        return Inertia::render('NotYetPosted/Index', [
            'items' => $items,
            'show' => $show,
            'canRepost' => self::mayRepost($request->user()),
        ]);
    }

    /**
     * The nightly check against SAP (section 6): the last run's differences the person may see,
     * and the last fortnight's runs.
     */
    private function check(Request $request): Response
    {
        $user = $request->user();
        $run = ReconciliationRun::latest('ran_at')->latest('id')->first();
        $visible = self::visibleTo($user)->pluck('id')->flip();
        $everything = $user->dataScope()->isEverything();
        $issues = $run === null ? collect() : $run->issues()->with('item.user:id,name')->orderBy('id')->limit(500)->get()
            ->filter(fn (ReconciliationIssue $i) => $i->queue_item_id === null ? $everything : isset($visible[$i->queue_item_id]))
            ->values()
            ->map(fn (ReconciliationIssue $i) => [
                'id' => $i->id, 'code' => $i->code, 'label' => Reconciliation::LABELS[$i->code] ?? $i->code,
                'what' => DocumentType::from($i->doc_type)->label(),
                'record' => $i->item ? $i->item->record_type.' #'.$i->item->record_id : null,
                'by' => $i->item?->user?->name, 'docNum' => $i->item?->sap_docnum, 'sapKey' => $i->sap_key, 'crmId' => $i->crm_uuid,
                'crmTotal' => $i->crm_total, 'sapTotal' => $i->sap_total, 'detail' => $i->detail,
                'itemId' => $i->queue_item_id, 'failed' => $i->code === Reconciliation::FAILED,
            ]);

        return Inertia::render('NotYetPosted/Index', [
            'items' => [], 'show' => 'check', 'canRepost' => self::mayRepost($user),
            'check' => [
                'run' => $run ? ['ranAt' => $run->ran_at->format('d M, H:i'), 'checked' => $run->checked, 'summary' => $run->summary, 'error' => $run->error, 'differences' => $run->differences] : null,
                'issues' => $issues,
                'history' => ReconciliationRun::latest('ran_at')->latest('id')->limit(14)->get()->map(fn (ReconciliationRun $r) => [
                    'id' => $r->id, 'ranAt' => $r->ran_at->format('d M'), 'checked' => $r->checked, 'differences' => $r->differences, 'error' => $r->error !== null,
                ]),
            ],
        ]);
    }

    public function repost(Request $request, QueueItem $item, CrmQueue $queue): RedirectResponse
    {
        abort_unless(self::mayRepost($request->user()), 403);
        abort_unless(self::visibleTo($request->user())->whereKey($item->id)->exists(), 404);

        if ($item->status !== QueueStatus::Failed) {
            return back()->with('status', 'Only a failed posting can be posted again.');
        }

        $queue->repost($item);

        return back()->with('status', 'Posting again. This list updates when SAP answers.');
    }

    /**
     * Owners see their own team's postings; national roles see everything (section 3.2).
     *
     * @return Builder<QueueItem>
     */
    public static function visibleTo(User $user): Builder
    {
        $scope = $user->dataScope();

        // postings of the user's own company only (a second company, D15, has its own)
        return QueueItem::query()->whereIn('user_id', User::where('company', $user->company)->select('id'))->when(
            ! $scope->isEverything(),
            fn ($q) => $q->whereIn('user_id', $scope->ownerIds),
        );
    }

    /**
     * "The owner fixes the data; Admin or Support re-posts" (section 6).
     */
    public static function mayRepost(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Support], true);
    }
}
