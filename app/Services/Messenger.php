<?php

namespace App\Services;

use App\Domain\Messaging\MessageRules;
use App\Jobs\SendMessage;
use App\Models\Doctor;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Every email and WhatsApp message goes through here (docs/SPEC.md section 17): it is checked,
 * logged, then sent by the queue (SendMessage). Customers only with consent and an approved
 * template; staff only where they asked for copies of their notifications.
 */
class Messenger
{
    /**
     * A template message to a doctor, from a user.
     *
     * @param  array<string, scalar|null>  $vars
     */
    public function toDoctor(User $by, Doctor $doctor, string $channel, string $templateCode, array $vars, ?Model $related = null): Message
    {
        $template = MessageTemplate::where('company', $by->company)->where('code', $templateCode)->first();
        $consent = (bool) ($doctor->load('consents')->consentNow()[$channel]['granted'] ?? false);
        $address = MessageRules::address($channel, $channel === 'whatsapp' ? $doctor->mobile : $doctor->email);
        $rendered = $template ? MessageRules::render($template->body, $vars) : ['text' => '', 'params' => [], 'missing' => []];
        if ($template?->subject) {
            $rendered['subject'] = MessageRules::render($template->subject, $vars)['text'];
        }
        $problems = MessageRules::customerProblems($channel, $consent, $address, $template?->rule(), $rendered['missing']);
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        return $this->queue($by->company, $channel, $template, 'doctor', $doctor->id, $doctor->name, $address, $rendered, $by, $related);
    }

    /**
     * Copies of an in-app notification by email and WhatsApp, as the person chose.
     *
     * @return list<Message>
     */
    public function toStaff(User $user, string $title, string $body, ?string $url, ?Model $related = null): array
    {
        $whatsApp = MessageTemplate::active($user->company, MessageRules::STAFF_TEMPLATE);
        $link = $url === null ? url('/') : url($url);
        $sent = [];
        foreach (MessageRules::staffChannels((bool) $user->notify_email, (bool) $user->notify_whatsapp, $user->email, $user->mobile, $whatsApp !== null) as $channel) {
            $vars = ['title' => $title, 'body' => $body === '' ? '—' : $body, 'link' => $link];
            $rendered = $channel === 'whatsapp'
                ? MessageRules::render($whatsApp->body, $vars)
                : ['text' => "{$title}\n\n{$body}\n\nOpen in the CRM: {$link}", 'params' => [], 'missing' => [], 'subject' => $title];
            $sent[] = $this->queue($user->company, $channel, $channel === 'whatsapp' ? $whatsApp : null, 'user', $user->id, $user->name,
                MessageRules::address($channel, $channel === 'whatsapp' ? $user->mobile : $user->email), $rendered, null, $related);
        }

        return $sent;
    }

    /**
     * A template sent to the Admin themself, to check it before HWPL uses it. Values are the
     * placeholders' own names.
     */
    public function test(User $admin, MessageTemplate $template): Message
    {
        $address = MessageRules::address($template->channel, $template->channel === 'whatsapp' ? $admin->mobile : $admin->email);
        if ($address === null) {
            throw ValidationException::withMessages(['test' => $template->channel === 'whatsapp' ? 'Your user has no valid mobile number.' : 'Your user has no valid email address.']);
        }
        $names = MessageRules::placeholders($template->body.' '.$template->subject);
        $vars = array_combine($names, array_map(fn ($p) => "[{$p}]", $names)) ?: [];

        $rendered = MessageRules::render($template->body, $vars);
        if ($template->subject) {
            $rendered['subject'] = MessageRules::render($template->subject, $vars)['text'];
        }

        return $this->queue($admin->company, $template->channel, $template, 'user', $admin->id, $admin->name, $address, $rendered, $admin, null);
    }

    /**
     * A delivery status the WhatsApp provider reported.
     */
    public function delivery(string $ref, string $status, ?int $at, ?string $error): void
    {
        $message = Message::where('provider_ref', $ref)->first();
        if ($message === null) {
            return;
        }
        $next = MessageRules::nextStatus($message->status, $status);
        if ($next === $message->status) {
            return;
        }
        $when = $at ? Carbon::createFromTimestamp($at) : now();
        $message->update(['status' => $next, ...match ($next) {
            'delivered' => ['delivered_at' => $when],
            'read' => ['read_at' => $when, 'delivered_at' => $message->delivered_at ?? $when],
            'failed' => ['failed_at' => $when, 'error' => $error],
            default => [],
        }]);
    }

    /**
     * @param  array{text: string, params: list<string>, subject?: string}  $rendered
     */
    private function queue(string $company, string $channel, ?MessageTemplate $template, string $type, int $id, string $name, string $address, array $rendered, ?User $by, ?Model $related): Message
    {
        $message = Message::create([
            'company' => $company, 'channel' => $channel, 'message_template_id' => $template?->id,
            'recipient_type' => $type, 'recipient_id' => $id, 'recipient_name' => mb_substr($name, 0, 150), 'address' => $address,
            'subject' => $rendered['subject'] ?? null,
            'body' => $rendered['text'], 'params' => $channel === 'whatsapp' ? $rendered['params'] : null,
            'sent_by' => $by?->id, 'related_type' => $related?->getMorphClass(), 'related_id' => $related?->getKey(),
        ]);
        SendMessage::dispatch($message->id)->afterCommit();

        return $message;
    }
}
