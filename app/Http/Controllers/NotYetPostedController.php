<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use App\Models\QueueItem;
use App\Models\User;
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
        $show = $request->query('show') === 'posted' ? 'posted' : 'open';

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

        return QueueItem::query()->when(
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
