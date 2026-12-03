<?php

namespace App\Domain\Messaging;

/**
 * Outbound messages by email and WhatsApp (docs/SPEC.md section 17). Pure rules: addresses,
 * templates, consent, delivery status and the WhatsApp provider's status callbacks.
 */
final class MessageRules
{
    public const CHANNELS = ['email' => 'Email', 'whatsapp' => 'WhatsApp'];

    /** Who a template is for: customers need consent; staff are told about their own work. */
    public const PURPOSES = ['customer' => 'Customers (with consent)', 'staff' => 'Staff notifications'];

    public const STATUSES = ['queued' => 'Waiting to send', 'sent' => 'Sent', 'delivered' => 'Delivered', 'read' => 'Read', 'failed' => 'Failed'];

    /** The template staff notifications use on WhatsApp. */
    public const STAFF_TEMPLATE = 'staff_notification';

    private const RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /**
     * An Indian mobile number as the WhatsApp provider wants it: country code and number, digits
     * only ("919876543210"). Null when it is not a mobile number.
     */
    public static function mobile(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $plus = str_starts_with(trim($raw), '+');
        $digits = preg_replace('/\D/', '', $raw);
        if ($plus) {
            return preg_match('/^91[6-9]\d{9}$/', $digits) ? $digits : (preg_match('/^(?!91)[1-9]\d{7,14}$/', $digits) ? $digits : null);
        }
        if (preg_match('/^0?([6-9]\d{9})$/', $digits, $m)) {
            return '91'.$m[1];
        }

        return preg_match('/^91[6-9]\d{9}$/', $digits) ? $digits : null;
    }

    public static function email(?string $raw): ?string
    {
        $e = trim((string) $raw);

        return $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) ? mb_strtolower($e) : null;
    }

    public static function address(string $channel, ?string $raw): ?string
    {
        return $channel === 'whatsapp' ? self::mobile($raw) : self::email($raw);
    }

    /**
     * The placeholders of a template, in the order they first appear: "{{doctor}}" etc. On
     * WhatsApp they are sent as the template's numbered parameters in this order.
     *
     * @return list<string>
     */
    public static function placeholders(string $body): array
    {
        preg_match_all('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/', $body, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * Fill a template. Values are single-line (WhatsApp refuses new lines in parameters).
     *
     * @param  array<string, scalar|null>  $vars
     * @return array{text: string, params: list<string>, missing: list<string>}
     */
    public static function render(string $body, array $vars): array
    {
        $params = [];
        $missing = [];
        foreach (self::placeholders($body) as $name) {
            $value = trim(preg_replace('/\s+/u', ' ', (string) ($vars[$name] ?? '')));
            if ($value === '') {
                $missing[] = $name;
            }
            $params[] = $value;
        }
        $values = array_combine(self::placeholders($body), $params) ?: [];
        $text = preg_replace_callback('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/', fn ($m) => $values[$m[1]] ?? '', $body);

        return ['text' => $text, 'params' => $params, 'missing' => $missing];
    }

    /**
     * Why a template may not be saved as it is.
     *
     * @param  array{code: string, channel: string, purpose: string, body: string, subject?: ?string, provider_name?: ?string}  $t
     * @return array<string, string>
     */
    public static function templateProblems(array $t): array
    {
        $problems = [];
        if (! preg_match('/^[a-z][a-z0-9_]{2,49}$/', $t['code'])) {
            $problems['code'] = 'Use 3 to 50 lower-case letters, digits and underscores, starting with a letter.';
        }
        if (! isset(self::CHANNELS[$t['channel']])) {
            $problems['channel'] = 'Choose email or WhatsApp.';
        }
        if (! isset(self::PURPOSES[$t['purpose']])) {
            $problems['purpose'] = 'Choose who the template is for.';
        }
        if (trim($t['body']) === '') {
            $problems['body'] = 'Write the message.';
        } elseif (preg_match('/\{\{(?!\s*[a-z][a-z0-9_]*\s*\}\})/', $t['body'])) {
            $problems['body'] = 'Placeholders look like {{doctor}}: lower-case letters, digits and underscores.';
        }
        if ($t['channel'] === 'email' && trim((string) ($t['subject'] ?? '')) === '') {
            $problems['subject'] = 'An email needs a subject.';
        }
        if ($t['channel'] === 'whatsapp' && ! preg_match('/^[a-z0-9_]{1,512}$/', (string) ($t['provider_name'] ?? ''))) {
            $problems['provider_name'] = 'Give the template\'s name as approved in WhatsApp Business (lower-case, digits, underscores).';
        }
        if ($t['purpose'] === 'staff' && $t['code'] === self::STAFF_TEMPLATE && array_diff(self::placeholders($t['body']), ['title', 'body', 'link']) !== []) {
            $problems['body'] = 'Staff notifications can use only {{title}}, {{body}} and {{link}}.';
        }

        return $problems;
    }

    /**
     * Why a message to a customer may not be sent: consent for the channel on file, an address
     * for it, and an active template of that channel meant for customers, with every value filled.
     *
     * @param  array{channel: string, purpose: string, active: bool}|null  $template
     * @param  list<string>  $missing  placeholders left empty
     * @return array<string, string>
     */
    public static function customerProblems(string $channel, bool $consent, ?string $address, ?array $template, array $missing = []): array
    {
        $name = self::CHANNELS[$channel] ?? $channel;
        $problems = [];
        if (! $consent) {
            $problems['channel'] = "The doctor has not agreed to {$name}. Record their consent first.";
        } elseif ($address === null) {
            $problems['channel'] = $channel === 'whatsapp' ? 'The doctor has no valid mobile number.' : 'The doctor has no valid email address.';
        }
        if ($template === null || ! $template['active']) {
            $problems['template'] = 'That message template is not approved for use.';
        } elseif ($template['channel'] !== $channel || $template['purpose'] !== 'customer') {
            $problems['template'] = "That template is not for {$name} messages to customers.";
        } elseif ($missing !== []) {
            $problems['template'] = 'Fill in: '.implode(', ', $missing).'.';
        }

        return $problems;
    }

    /**
     * The channels a staff member's notifications also go to, besides the app: those they chose
     * and have an address for. WhatsApp needs the staff template approved.
     *
     * @return list<string>
     */
    public static function staffChannels(bool $wantsEmail, bool $wantsWhatsApp, ?string $email, ?string $mobile, bool $whatsAppTemplateActive): array
    {
        $out = [];
        if ($wantsEmail && self::email($email) !== null) {
            $out[] = 'email';
        }
        if ($wantsWhatsApp && $whatsAppTemplateActive && self::mobile($mobile) !== null) {
            $out[] = 'whatsapp';
        }

        return $out;
    }

    /**
     * A status the provider reports, applied to the one on file: it only moves forward
     * (sent, delivered, read); "failed" counts unless the message was already delivered.
     */
    public static function nextStatus(string $current, string $reported): string
    {
        if ($reported === 'failed') {
            return in_array($current, ['delivered', 'read'], true) ? $current : 'failed';
        }
        if (! isset(self::RANK[$reported]) || $current === 'failed' && $reported === 'sent') {
            return $current;
        }

        return (self::RANK[$reported] > (self::RANK[$current] ?? -1)) ? $reported : $current;
    }

    /**
     * The WhatsApp provider signs each callback with the app secret (header X-Hub-Signature-256).
     */
    public static function validSignature(string $rawBody, ?string $header, ?string $secret): bool
    {
        if ($secret === null || $secret === '' || $header === null || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $rawBody, $secret), $header);
    }

    /**
     * The delivery statuses in a WhatsApp Business callback.
     *
     * @return list<array{ref: string, status: string, at: ?int, error: ?string}>
     */
    public static function statusUpdates(array $payload): array
    {
        $out = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                foreach ((array) ($change['value']['statuses'] ?? []) as $s) {
                    $status = (string) ($s['status'] ?? '');
                    if (! is_string($s['id'] ?? null) || ! in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
                        continue;
                    }
                    $err = $s['errors'][0] ?? null;
                    $out[] = [
                        'ref' => $s['id'], 'status' => $status,
                        'at' => is_numeric($s['timestamp'] ?? null) ? (int) $s['timestamp'] : null,
                        'error' => $err ? mb_substr(trim(($err['title'] ?? '').' '.($err['error_data']['details'] ?? '')), 0, 250) : null,
                    ];
                }
            }
        }

        return $out;
    }
}
