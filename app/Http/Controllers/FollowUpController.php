<?php

namespace App\Http\Controllers;

use App\Domain\FollowUps\FollowUpRules;
use App\Domain\Identity\Role;
use App\Models\FollowUpDraft;
use App\Models\Lead;
use App\Models\MessageTemplate;
use App\Models\Opportunity;
use App\Services\FollowUps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Follow-ups (docs/SPEC.md section 14): the drafts made overnight for the person's quiet leads and
 * opportunities. The owner edits and sends, plans or dismisses each; managers see their team's.
 */
class FollowUpController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $manages = in_array($user->role, [Role::Rm, Role::Nsm], true);
        $team = $manages && $request->query('view') === 'team';
        $base = FollowUpDraft::query()->with(['lead:id,contact_name,hospital_name,city', 'opportunity:id,title,account_id', 'opportunity.account:id,name', 'doctor:id,name', 'owner:id,name'])
            ->where('company', $user->company);

        $drafts = $team
            ? $base->where('owner_id', '!=', $user->id)->where('status', FollowUpRules::PENDING)->where($this->inScope($user))->orderBy('created_at')->limit(200)->get()
            : $base->where('owner_id', $user->id)->where(fn ($q) => $q->where('status', FollowUpRules::PENDING)->orWhere('decided_at', '>=', now()->subDays(14)))
                ->orderByRaw("case when status = 'pending' then 0 else 1 end")->orderByDesc('days_quiet')->orderByDesc('decided_at')->limit(200)->get();
        $templates = MessageTemplate::where('company', $user->company)->whereIn('code', ['follow_up_whatsapp', 'follow_up_email'])->where('active', true)->pluck('code')->all();

        return Inertia::render('FollowUps/Index', [
            'view' => $team ? 'team' : 'mine',
            'manages' => $manages,
            'drafts' => $drafts->map(fn (FollowUpDraft $d) => [
                'id' => $d->id, 'kind' => $d->kind, 'kindLabel' => FollowUpRules::KINDS[$d->kind], 'status' => $d->status,
                'subject' => $d->subject, 'message' => $d->message, 'byAi' => $d->by_ai, 'daysQuiet' => $d->days_quiet,
                'about' => $d->opportunity ? $d->opportunity->title.' · '.$d->opportunity->account->name : ($d->lead ? 'Lead · '.$d->lead->contact_name.' · '.($d->lead->hospital_name ?? $d->lead->city) : '—'),
                'href' => $d->opportunity_id ? "/opportunities/{$d->opportunity_id}" : "/leads/{$d->lead_id}",
                'to' => $d->doctor?->name, 'owner' => $d->owner->name,
                'facts' => $d->facts, 'drafted' => $d->created_at->format('j M'),
                'decided' => $d->decided_at?->format('j M'), 'dismissReason' => $d->dismiss_reason,
                'escalated' => $d->escalated_at !== null,
                // a message goes from Healthware's own number or address when its template is approved, else from the person's phone
                'sendsFromHealthware' => in_array('follow_up_'.$d->kind, $templates, true),
            ]),
            'pendingTeam' => $manages ? FollowUpDraft::where('company', $user->company)->where('owner_id', '!=', $user->id)->where('status', FollowUpRules::PENDING)->where($this->inScope($user))->count() : 0,
            'defaultNext' => now()->addDays(7)->toDateString(),
            'today' => now()->toDateString(),
        ]);
    }

    public function send(Request $request, FollowUpDraft $draft, FollowUps $followUps): RedirectResponse
    {
        $data = $request->validate(['subject' => ['nullable', 'string', 'max:150'], 'message' => ['required', 'string', 'max:2000'], 'when' => ['required', 'date_format:Y-m-d']]);
        $result = $followUps->act($request->user(), $draft, $data);
        $status = match (true) {
            in_array($draft->kind, ['call', 'meeting'], true) => 'Planned for '.date('j M', strtotime($data['when'])).'.',
            $result['sent'] => 'Sent from Healthware. Next follow-up planned for '.date('j M', strtotime($data['when'])).'.',
            default => 'Logged. Next follow-up planned for '.date('j M', strtotime($data['when'])).'. Send it from your '.($draft->kind === 'whatsapp' ? 'WhatsApp' : 'email').' now.',
        };

        return back()->with('status', $status)->with('open', $result['open']);
    }

    public function dismiss(Request $request, FollowUpDraft $draft, FollowUps $followUps): RedirectResponse
    {
        $data = $request->validate(['dismiss_reason' => ['nullable', 'string', 'max:250']]);
        $followUps->dismiss($request->user(), $draft, (string) ($data['dismiss_reason'] ?? ''));

        return back()->with('status', 'Dismissed.');
    }

    /**
     * Drafts on leads and opportunities the manager may see (section 3.2).
     */
    private function inScope($user): \Closure
    {
        return fn (Builder $q) => $q->whereIn('opportunity_id', Opportunity::query()->visibleTo($user)->select('opportunities.id'))
            ->orWhereIn('lead_id', Lead::query()->visibleTo($user)->select('leads.id'));
    }
}
