<?php

namespace App\Http\Controllers;

use App\Domain\Messaging\MessageRules;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Services\AdminOverview;
use App\Services\Audit;
use App\Services\Messenger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin's Messages tab (docs/SPEC.md sections 17 and 23.8): the templates HWPL approved for email
 * and WhatsApp, and the log of every message sent with its delivery status.
 */
class AdminMessagesController extends Controller
{
    public function __construct(private readonly AdminOverview $frame, private readonly Audit $audit) {}

    public function index(Request $request): Response
    {
        $admin = $request->user();
        $filters = $request->validate([
            'channel' => ['nullable', Rule::in(array_keys(MessageRules::CHANNELS))],
            'status' => ['nullable', Rule::in(array_keys(MessageRules::STATUSES))],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $log = Message::query()->with('template:id,title', 'sender:id,name')->where('company', $admin->company)
            ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('recipient_name', 'like', '%'.addcslashes($v, '%_\\').'%')->orWhere('address', 'like', '%'.addcslashes($v, '%_\\').'%')))
            ->latest('id')->limit(200)->get();
        $counts = Message::where('company', $admin->company)->where('created_at', '>=', now()->subDays(30))
            ->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');

        return Inertia::render('Admin/Messages', [
            ...$this->frame->frame('messages', $admin),
            'driver' => config('services.whatsapp.driver'),
            'templates' => MessageTemplate::with('approver:id,name')->where('company', $admin->company)->orderBy('purpose')->orderBy('title')->get()->map(fn (MessageTemplate $t) => [
                'id' => $t->id, 'code' => $t->code, 'title' => $t->title, 'channel' => $t->channel, 'purpose' => $t->purpose, 'subject' => $t->subject,
                'body' => $t->body, 'providerName' => $t->provider_name, 'language' => $t->language, 'active' => $t->active,
                'approved' => $t->active && $t->approved_at ? 'Approved by '.($t->approver?->name ?? '—').' · '.$t->approved_at->format('d M Y') : null,
                'placeholders' => MessageRules::placeholders($t->body.' '.$t->subject),
            ]),
            'log' => $log->map(fn (Message $m) => [
                'id' => $m->id, 'when' => $m->created_at->format('d M, H:i'), 'channel' => MessageRules::CHANNELS[$m->channel] ?? $m->channel,
                'to' => $m->recipient_name, 'kind' => $m->recipient_type === 'doctor' ? 'Doctor' : 'Staff', 'address' => $m->address,
                'template' => $m->template?->title ?? ($m->channel === 'email' && $m->recipient_type === 'user' ? 'Notification' : '—'),
                'body' => $m->body, 'status' => $m->status, 'statusLabel' => MessageRules::STATUSES[$m->status] ?? $m->status,
                'statusAt' => ($m->read_at ?? $m->delivered_at ?? $m->failed_at ?? $m->sent_at)?->format('d M, H:i'),
                'error' => $m->error, 'by' => $m->sender?->name,
            ]),
            'counts' => ['sent' => (int) (($counts['sent'] ?? 0) + ($counts['delivered'] ?? 0) + ($counts['read'] ?? 0)), 'failed' => (int) ($counts['failed'] ?? 0), 'queued' => (int) ($counts['queued'] ?? 0)],
            'filters' => ['channel' => $filters['channel'] ?? '', 'status' => $filters['status'] ?? '', 'q' => $filters['q'] ?? ''],
            'channels' => MessageRules::CHANNELS, 'purposes' => MessageRules::PURPOSES, 'statuses' => MessageRules::STATUSES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        if (MessageTemplate::where('company', $request->user()->company)->where('code', $data['code'])->exists()) {
            return back()->withErrors(['code' => 'A template with that code exists.']);
        }
        $t = new MessageTemplate([...$data, 'active' => false]);
        $t->company = $request->user()->company;
        $t->save();
        $this->audit->record($request->user(), 'added', 'Message template', $t->title, [], $this->shown($t));

        return back()->with('status', "{$t->title} added. Approve it to use it.");
    }

    public function update(Request $request, MessageTemplate $template): RedirectResponse
    {
        abort_unless($template->company === $request->user()->company, 404);
        $data = $this->validated($request, $template);
        $before = $this->shown($template);
        $changedText = $template->body !== $data['body'] || $template->subject !== $data['subject'] || $template->provider_name !== $data['provider_name'];
        $template->fill($data);
        // a changed message needs approving again
        if ($changedText && $template->active) {
            $template->fill(['active' => false, 'approved_by' => null, 'approved_at' => null]);
        }
        $template->save();
        $this->audit->record($request->user(), 'changed', 'Message template', $template->title, $before, $this->shown($template));

        return back()->with('status', $changedText && ! $template->active && $before['active'] === 'yes' ? "{$template->title} saved. The text changed, so approve it again." : "{$template->title} saved.");
    }

    public function approve(Request $request, MessageTemplate $template): RedirectResponse
    {
        abort_unless($template->company === $request->user()->company, 404);
        $on = $request->validate(['active' => ['required', 'boolean']])['active'];
        $before = $this->shown($template);
        $template->update($on ? ['active' => true, 'approved_by' => $request->user()->id, 'approved_at' => now()] : ['active' => false]);
        $this->audit->record($request->user(), $on ? 'approved' : 'switched off', 'Message template', $template->title, $before, $this->shown($template));

        return back()->with('status', $on ? "{$template->title} approved: it can be sent." : "{$template->title} switched off.");
    }

    public function test(Request $request, MessageTemplate $template, Messenger $messenger): RedirectResponse
    {
        abort_unless($template->company === $request->user()->company, 404);
        $m = $messenger->test($request->user(), $template);

        return back()->with('status', "Test sent to {$m->address}. Its status shows in the log below.");
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?MessageTemplate $current = null): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50'], 'title' => ['required', 'string', 'max:120'],
            'channel' => ['required', 'string'], 'purpose' => ['required', 'string'],
            'subject' => ['nullable', 'string', 'max:200'], 'body' => ['required', 'string', 'max:1024'],
            'provider_name' => ['nullable', 'string', 'max:512'], 'language' => ['required', 'string', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
        ]);
        if ($current) {
            // a template's code and channel are what the app refers to: they do not change
            $data['code'] = $current->code;
            $data['channel'] = $current->channel;
            $data['purpose'] = $current->code === MessageRules::STAFF_TEMPLATE ? 'staff' : $data['purpose'];
        }
        $data['subject'] = $data['channel'] === 'email' ? trim((string) ($data['subject'] ?? '')) : null;
        $data['provider_name'] = $data['channel'] === 'whatsapp' ? trim((string) ($data['provider_name'] ?? '')) : null;
        $problems = MessageRules::templateProblems($data);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        return $data;
    }

    /**
     * @return array<string, string|null>
     */
    private function shown(MessageTemplate $t): array
    {
        return ['title' => $t->title, 'subject' => $t->subject, 'body' => $t->body, 'WhatsApp name' => $t->provider_name, 'language' => $t->language, 'active' => $t->active ? 'yes' : 'no'];
    }
}
