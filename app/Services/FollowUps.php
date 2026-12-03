<?php

namespace App\Services;

use App\Ai\FollowUpWriter;
use App\Domain\Activities\ActivityRules;
use App\Domain\FollowUps\FollowUpRules;
use App\Domain\Lookups\LookupList;
use App\Domain\Messaging\MessageRules;
use App\Domain\Quotations\QuoteWorkflow;
use App\Models\Activity;
use App\Models\Doctor;
use App\Models\FollowUpDraft;
use App\Models\Lead;
use App\Models\Lookup;
use App\Models\MessageTemplate;
use App\Models\Opportunity;
use App\Models\QuoteVersion;
use App\Models\User;
use App\Notifications\Escalation;
use App\Notifications\FollowUpsDrafted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Implicit follow-up (docs/SPEC.md section 14). Nightly: draft a follow-up for each lead and
 * opportunity that went quiet, and tell the managers of drafts left waiting. By day: the owner
 * sends, plans or dismisses each draft.
 */
class FollowUps
{
    public function __construct(private readonly FollowUpWriter $writer, private readonly Activities $activities, private readonly Messenger $messenger) {}

    /**
     * @return array{drafted: int, escalated: int}
     */
    public function run(?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $days = ['lead' => (int) config('crm.follow_up_days_lead'), 'early' => (int) config('crm.follow_up_days_early'), 'late' => (int) config('crm.follow_up_days_late')];
        $max = (int) config('crm.follow_up_max_per_run');

        $due = $this->dueRecords('opportunity', $today, $days)->concat($this->dueRecords('lead', $today, $days))
            ->sortByDesc('daysQuiet')->take($max);
        $byOwner = [];
        foreach ($due as $d) {
            $this->draft($d['record'], $d['daysQuiet'], $d['last']);
            $byOwner[$d['record']->owner_id] = ($byOwner[$d['record']->owner_id] ?? 0) + 1;
        }
        foreach (User::whereIn('id', array_keys($byOwner))->get() as $owner) {
            $owner->notify(new FollowUpsDrafted($byOwner[$owner->id]));
        }

        return ['drafted' => $due->count(), 'escalated' => $this->escalate($today)];
    }

    /**
     * Drafts waiting longer than the set days go to the owner's manager, once.
     */
    public function escalate(Carbon $today): int
    {
        $limit = (int) config('crm.follow_up_escalate_days');
        $waiting = FollowUpDraft::with('owner.manager')->where('status', FollowUpRules::PENDING)->whereNull('escalated_at')->get()
            ->filter(fn (FollowUpDraft $d) => FollowUpRules::escalate($d->status, (int) $d->created_at->copy()->startOfDay()->diffInDays($today), $limit, false));
        foreach ($waiting->groupBy(fn (FollowUpDraft $d) => $d->owner->manager_id) as $managerId => $drafts) {
            $manager = $drafts->first()->owner->manager;
            if ($manager !== null) {
                $who = $drafts->groupBy('owner_id')->map(fn ($g) => $g->first()->owner->name.' ('.$g->count().')')->implode(', ');
                $manager->notify(new Escalation("Follow-ups not dealt with for {$limit}+ days", $who, '/follow-ups?view=team'));
            }
            FollowUpDraft::whereKey($drafts->pluck('id'))->update(['escalated_at' => now()]);
        }

        return $waiting->count();
    }

    /**
     * Send a message draft (or open it on the owner's phone), or plan a call or meeting. Logs the
     * activity and plans the next follow-up.
     *
     * @param  array{subject?: ?string, message: string, when: string}  $in
     * @return array{draft: FollowUpDraft, open: ?string, sent: bool}
     */
    public function act(User $by, FollowUpDraft $draft, array $in): array
    {
        $problems = FollowUpRules::actionProblems('send', [
            'status' => $draft->status, 'kind' => $draft->kind, 'message' => $in['message'], 'when' => $in['when'],
            'today' => now()->toDateString(), 'isOwner' => $draft->owner_id === $by->id,
        ]);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
        $subject = trim((string) ($in['subject'] ?? '')) ?: $draft->subject;
        $message = trim($in['message']);
        $links = ['lead_id' => $draft->lead_id, 'opportunity_id' => $draft->opportunity_id, 'doctor_id' => $draft->doctor_id];

        if (in_array($draft->kind, ['call', 'meeting'], true)) {
            $planned = $this->activities->plan($by, [
                ...$links, 'type' => $draft->kind === 'call' ? 'CALL' : 'MEETING', 'subject' => mb_substr($subject, 0, 150),
                'starts_at' => $in['when'].' 10:00:00', 'remarks' => $message,
            ]);
            $draft->update(['status' => FollowUpRules::SENT, 'subject' => $subject, 'message' => $message, 'activity_id' => $planned->id, 'decided_at' => now()]);

            return ['draft' => $draft, 'open' => null, 'sent' => false];
        }

        $doctor = $draft->doctor()->with('consents')->first();
        $template = MessageTemplate::active($by->company, 'follow_up_'.$draft->kind);

        return DB::transaction(function () use ($by, $draft, $in, $subject, $message, $links, $doctor, $template) {
            $sent = null;
            $open = null;
            if ($template !== null) {
                $sent = $this->messenger->toDoctor($by, $doctor, $draft->kind, $template->code, ['exec' => $by->name, 'doctor' => $doctor?->name, 'subject' => $subject, 'message' => $message], $draft);
            } else {
                // no approved template: the owner sends it from their own WhatsApp or email, still only with consent
                $this->mustReach($doctor, $draft->kind);
                $open = $draft->kind === 'whatsapp'
                    ? 'https://wa.me/'.MessageRules::mobile($doctor->mobile).'?text='.rawurlencode($message)
                    : 'mailto:'.MessageRules::email($doctor->email).'?subject='.rawurlencode($subject).'&body='.rawurlencode($message);
            }
            $label = FollowUpRules::KINDS[$draft->kind];
            $done = $this->activities->plan($by, [...$links, 'type' => 'FOLLOW_UP', 'subject' => mb_substr("{$label}: {$subject}", 0, 150), 'starts_at' => now()->format('Y-m-d H:i:s'), 'remarks' => $message]);
            $next = $this->activities->plan($by, [...$links, 'type' => 'FOLLOW_UP', 'subject' => mb_substr('Follow up: '.$subject, 0, 150), 'starts_at' => $in['when'].' 10:00:00']);
            $done->update(['status' => ActivityRules::COMPLETED, 'completed_at' => now(), 'next_action' => 'CALL', 'follow_up_on' => $in['when'], 'follow_up_activity_id' => $next->id]);
            $draft->update([
                'status' => FollowUpRules::SENT, 'subject' => $subject, 'message' => $message, 'activity_id' => $done->id, 'next_activity_id' => $next->id,
                'message_id' => $sent?->id, 'decided_at' => now(),
            ]);

            return ['draft' => $draft, 'open' => $open, 'sent' => $sent !== null];
        });
    }

    public function dismiss(User $by, FollowUpDraft $draft, string $reason): void
    {
        $problems = FollowUpRules::actionProblems('dismiss', ['status' => $draft->status, 'kind' => $draft->kind, 'dismissReason' => $reason, 'today' => now()->toDateString(), 'isOwner' => $draft->owner_id === $by->id]);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
        $draft->update(['status' => FollowUpRules::DISMISSED, 'dismiss_reason' => mb_substr(trim($reason), 0, 250), 'decided_at' => now()]);
    }

    /**
     * @param  array{lead: int, early: int, late: int}  $days
     * @return Collection<int, array{record: Lead|Opportunity, daysQuiet: int, last: ?Activity}>
     */
    private function dueRecords(string $kind, Carbon $today, array $days): Collection
    {
        $key = $kind === 'lead' ? 'lead_id' : 'opportunity_id';
        $records = $kind === 'lead'
            ? Lead::whereNotNull('owner_id')->whereIn('status', ['NEW', 'ASSIGNED', 'CONTACTED', 'PROFILED', 'QUALIFIED', 'COLD_CALL'])->get()
            : Opportunity::whereNotNull('owner_id')->whereIn('stage', ['A', 'B', 'C', 'D', 'C1', 'C2', 'C3', 'C4'])->get();
        $ids = $records->pluck('id');
        $lastDone = Activity::whereIn($key, $ids)->where('status', ActivityRules::COMPLETED)
            ->select($key, DB::raw('max(completed_at) as last_at'))->groupBy($key)->pluck('last_at', $key);
        $planned = Activity::whereIn($key, $ids)->where('status', ActivityRules::PLANNED)->where('starts_at', '>=', $today)->distinct()->pluck($key)->flip();
        $pending = FollowUpDraft::whereIn($key, $ids)->where('status', FollowUpRules::PENDING)->pluck($key)->flip();

        return $records->map(function ($r) use ($kind, $key, $today, $days, $lastDone, $planned, $pending) {
            $since = Carbon::parse($lastDone[$r->id] ?? $r->created_at)->startOfDay();
            $quiet = (int) $since->diffInDays($today);
            $status = $kind === 'lead' ? $r->status->value : $r->stage->value;
            if (! FollowUpRules::due(FollowUpRules::idleLimit($kind, $status, $days), $quiet, isset($planned[$r->id]), isset($pending[$r->id]))) {
                return null;
            }

            return ['record' => $r, 'daysQuiet' => $quiet, 'last' => Activity::where($key, $r->id)->where('status', ActivityRules::COMPLETED)->latest('completed_at')->first()];
        })->filter()->values();
    }

    private function draft(Lead|Opportunity $r, int $daysQuiet, ?Activity $last): FollowUpDraft
    {
        $isLead = $r instanceof Lead;
        $r->load($isLead ? ['owner', 'account'] : ['owner', 'account', 'doctor.consents', 'principal']);
        $doctor = $isLead ? null : $r->doctor;
        $consent = $doctor ? $doctor->consentNow() : [];
        $wa = $doctor && ($consent['whatsapp']['granted'] ?? false) && MessageRules::mobile($doctor->mobile) !== null;
        $em = $doctor && ($consent['email']['granted'] ?? false) && MessageRules::email($doctor->email) !== null;
        $quote = $isLead ? null : QuoteVersion::where('opportunity_id', $r->id)->whereIn('status', [QuoteWorkflow::ISSUED, QuoteWorkflow::ACCEPTED])->latest('id')->first();
        $status = $isLead ? $r->status->value : $r->stage->value;
        $kind = FollowUpRules::kind($wa, $em, $quote !== null, $status);

        $labels = fn (LookupList $l) => Lookup::where('list', $l->value)->pluck('label', 'code');
        $previous = FollowUpDraft::where($isLead ? 'lead_id' : 'opportunity_id', $r->id)->where('status', FollowUpRules::SENT)
            ->whereIn('kind', ['whatsapp', 'email'])->latest('decided_at')->limit(3)->get()
            ->map(fn (FollowUpDraft $d) => $d->decided_at->format('j M').': '.mb_substr($d->message, 0, 200))->all();

        $facts = FollowUpRules::facts([
            'kind' => $kind,
            'owner' => $r->owner->name,
            'contact' => $isLead ? $r->contact_name : ($doctor?->name ?? $r->contact_name),
            'hospital' => $isLead ? ($r->account?->name ?? $r->hospital_name) : $r->account->name,
            'city' => $isLead ? $r->city : $r->account->city,
            'record' => $isLead ? 'Lead' : "Opportunity: {$r->title}",
            'stage' => $isLead ? $r->status->label() : $r->stage->label(),
            'product' => $isLead ? ($labels(LookupList::ProductCategory)[$r->product_interest] ?? $r->product_interest) : $r->principal->name,
            'requirement' => $isLead ? $r->requirement : $r->lines()->orderBy('sort')->limit(5)->pluck('description')->implode(', '),
            'expectedClose' => $isLead ? null : $r->expected_close_on->format('j M Y'),
            'quote' => $quote ? "{$quote->quote_no} v{$quote->version} issued".($quote->valid_until ? ', valid until '.$quote->valid_until->format('j M Y') : '') : null,
            'daysQuiet' => $daysQuiet,
            'lastInteraction' => $last ? $last->completed_at->format('j M').': '.$last->subject.($last->outcome ? ' ('.($labels(LookupList::CallOutcome)[$last->outcome] ?? $last->outcome).')' : '') : null,
            'pendingAction' => $last && $last->next_action && $last->next_action !== ActivityRules::NO_NEXT_ACTION ? ($labels(LookupList::NextAction)[$last->next_action] ?? $last->next_action) : null,
            'previous' => $previous,
        ]);

        $written = $this->writer->write($kind, $facts);
        $ai = $written === null ? null : FollowUpRules::cleanAiDraft($written['subject'] ?? null, $written['message'] ?? null, $kind);
        $text = $ai ?? FollowUpRules::standardDraft($kind, $facts);

        return FollowUpDraft::create([
            'company' => $r->company, $isLead ? 'lead_id' : 'opportunity_id' => $r->id, 'owner_id' => $r->owner_id,
            'doctor_id' => in_array($kind, ['whatsapp', 'email'], true) ? $doctor?->id : null, 'kind' => $kind,
            'subject' => $text['subject'], 'message' => $text['message'], 'by_ai' => $ai !== null && $this->writer->isAi(),
            'facts' => $facts, 'days_quiet' => min($daysQuiet, 65535),
        ]);
    }

    private function mustReach(?Doctor $doctor, string $channel): void
    {
        $consent = $doctor ? (bool) ($doctor->consentNow()[$channel]['granted'] ?? false) : false;
        $address = $doctor ? MessageRules::address($channel, $channel === 'whatsapp' ? $doctor->mobile : $doctor->email) : null;
        $problems = MessageRules::customerProblems($channel, $consent, $address, ['channel' => $channel, 'purpose' => 'customer', 'active' => true]);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
    }
}
