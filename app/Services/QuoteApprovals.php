<?php

namespace App\Services;

use App\Domain\Accounts\IndianState;
use App\Domain\Identity\Role;
use App\Domain\Quotations\ApprovalRoute;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\SapItem;
use App\Models\User;
use App\Notifications\QuoteDecided;
use App\Notifications\QuoteNeedsApproval;
use App\Sap\DocumentType;
use App\Sap\Payloads\SalesQuotationPayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Submitting, approving and issuing quotation versions (docs/SPEC.md sections 9.3 to 9.5).
 */
final class QuoteApprovals
{
    public function __construct(
        private readonly Quotes $quotes,
        private readonly CrmQueue $queue,
    ) {}

    public function submit(User $by, QuoteVersion $v): void
    {
        $v->load('lines');
        $problems = QuoteWorkflow::submitProblems($v->status, $v->lines->count(), $v->blocked_reason, count($this->quotes->missingMspReasons($v)));
        if ($problems !== []) {
            throw ValidationException::withMessages(['submit' => $problems]);
        }

        $next = QuoteWorkflow::afterSubmit($v->steps());

        DB::transaction(function () use ($by, $v, $next) {
            $v->update(['status' => $next['status'], 'pending_role' => $next['step'], 'submitted_at' => now(), 'approved_at' => $next['status'] === QuoteWorkflow::APPROVED ? now() : null]);
            $v->approvals()->create(['step_role' => 'EXEC', 'action' => 'submitted', 'by_user_id' => $by->id]);
        });

        $this->notifyApprovers($v->fresh());
    }

    /**
     * Whether the user may act on the version's current step: the right role, and for the
     * RM step, the RM over the opportunity's owner (section 3.2).
     */
    public function mayDecide(User $user, QuoteVersion $v): bool
    {
        if ($v->status !== QuoteWorkflow::PENDING || $v->pending_role === null || ! $user->role->maySell()) {
            return false;
        }

        return match ($v->pending_role) {
            Role::Rm => $user->role === Role::Rm && $user->dataScope()->allowsOwner($v->opportunity->owner_id),
            Role::Support => $user->hasRole(Role::Support),
            Role::Nsm => $user->role === Role::Nsm,
            default => false,
        };
    }

    /**
     * @param  'approve'|'reject'|'send_back'|'forward'  $action
     */
    public function decide(User $by, QuoteVersion $v, string $action, ?string $remarks): void
    {
        $v->load('opportunity');
        if (! $this->mayDecide($by, $v)) {
            abort(403, 'This quotation is not waiting for you.');
        }
        if (QuoteWorkflow::needsRemarks($action) && trim((string) $remarks) === '') {
            throw ValidationException::withMessages(['remarks' => 'Say why, so the Sales Exec knows what to change.']);
        }
        if ($action === 'forward' && $v->pending_role !== Role::Rm) {
            throw ValidationException::withMessages(['remarks' => 'Only the RM forwards to the NSM.']);
        }

        $step = $v->pending_role;
        $next = QuoteWorkflow::decide($v->steps(), $step, $action);

        DB::transaction(function () use ($by, $v, $action, $remarks, $step, $next) {
            $route = $v->route;
            $route['steps'] = array_map(fn (Role $r) => $r->value, $next['steps']);
            $v->update([
                'status' => $next['status'],
                'pending_role' => $next['step'],
                'route' => $route,
                'route_summary' => ApprovalRoute::describe($next['steps']),
                'approved_at' => $next['status'] === QuoteWorkflow::APPROVED ? now() : null,
                'escalated_at' => null, // a new step starts its own 24 hours
            ]);
            $v->approvals()->create(['step_role' => $step->value, 'action' => $action, 'remarks' => $remarks, 'by_user_id' => $by->id]);
        });

        $v->refresh();
        $who = match ($step) {
            Role::Rm => 'RM', Role::Nsm => 'NSM', default => 'Sales Support'
        };
        $outcome = match (true) {
            $next['status'] === QuoteWorkflow::APPROVED => 'approved',
            $next['status'] === QuoteWorkflow::REJECTED => 'rejected',
            $next['status'] === QuoteWorkflow::SENT_BACK => 'sent back for revision',
            $action === 'forward' => "forwarded by the {$who} to the NSM",
            default => "approved by the {$who}, now with the ".match ($next['step']) {
                Role::Nsm => 'NSM', Role::Rm => 'RM', default => 'Sales Support'
            },
        };

        if ($v->creator !== null) {
            $v->creator->notify(new QuoteDecided($v, $outcome, $by, $remarks));
        }
        $this->notifyApprovers($v);
    }

    /**
     * Issue an approved version: valid for the configured days, earlier issued versions
     * superseded, and the version queued for SAP (with a lead business partner first
     * when the account has no SAP code yet).
     */
    public function issue(User $by, QuoteVersion $v): void
    {
        if ($v->status !== QuoteWorkflow::APPROVED) {
            throw ValidationException::withMessages(['issue' => 'Only an approved version can be issued.']);
        }

        // what SAP needs, checked before anything changes (decisions D22, D24)
        $v->loadMissing('lines', 'opportunity.account', 'opportunity.owner');
        $account = $v->opportunity->account;
        $rates = SapItem::whereIn('item_code', $v->lines->pluck('item_code'))->pluck('gst_rate', 'item_code')->all();
        $problems = app(SapCustomers::class)->problems($account);
        if (! IndianState::exists($account->state) && $problems === []) {
            $problems[] = "Set the state on {$account->name}: SAP needs it for GST.";
        }
        if (($missing = SalesQuotationPayload::itemsWithoutRate($v, $rates)) !== []) {
            $problems[] = 'Sales Support must set the GST rate of '.implode(', ', $missing).'.';
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['issue' => implode(' ', $problems)]);
        }

        DB::transaction(function () use ($by, $v, $account, $rates) {
            QuoteVersion::where('opportunity_id', $v->opportunity_id)->where('id', '!=', $v->id)
                ->whereIn('status', [QuoteWorkflow::ISSUED, QuoteWorkflow::APPROVED])
                ->update(['status' => QuoteWorkflow::SUPERSEDED]);

            $v->update([
                'status' => QuoteWorkflow::ISSUED,
                'issued_at' => now(),
                'issued_by' => $by->id,
                'valid_until' => now()->addDays((int) config('crm.quote_valid_days'))->toDateString(),
            ]);
            $v->approvals()->create(['step_role' => 'EXEC', 'action' => 'issued', 'by_user_id' => $by->id]);

            $parent = app(SapCustomers::class)->jobFor($account, $by, 'issue');

            $finalApproval = $v->approvals()->where('action', 'approve')->latest('id')->value('id');
            $this->queue->add(
                DocumentType::Quotation, 'create', 'quote_version', $v->id, 1,
                SalesQuotationPayload::from($v->fresh(), $account->sap_card_code, $finalApproval, [
                    'state' => $account->state,
                    'companyState' => (string) config('crm.company_state'),
                    'rates' => $rates,
                    'warehouse' => (string) config('crm.quote_warehouse'),
                    'salesPerson' => $v->opportunity->owner?->sap_slp_code,
                ]),
                $by->id, $parent,
            );
        });
    }

    /**
     * Facts for the opportunity's stage gates (section 7.3): issued quotations, and an
     * approved or issued, unexpired Discounted quote or Proforma Invoice.
     *
     * @return array{quotations: int, approvedQuoteOrPi: bool}
     */
    public static function stageFacts(Opportunity $o): array
    {
        $versions = QuoteVersion::where('opportunity_id', $o->id);

        return [
            'quotations' => (clone $versions)->whereIn('category', ['BQ', 'DQ'])
                ->whereIn('status', [QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED, QuoteWorkflow::SUPERSEDED])->count(),
            'approvedQuoteOrPi' => (clone $versions)->whereIn('category', ['DQ', 'PI'])
                ->whereIn('status', [QuoteWorkflow::APPROVED, QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED])
                ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()->toDateString()))
                ->exists(),
        ];
    }

    private function notifyApprovers(QuoteVersion $v): void
    {
        if ($v->status !== QuoteWorkflow::PENDING) {
            return;
        }
        $v->loadMissing('opportunity');
        $candidates = User::where('company', $v->opportunity->company)->where('active', true)
            ->whereIn('role', [Role::Rm->value, Role::Nsm->value, Role::Support->value])->get();

        Notification::send($candidates->filter(fn (User $u) => $this->mayDecide($u, $v))->values(), new QuoteNeedsApproval($v));
    }
}
