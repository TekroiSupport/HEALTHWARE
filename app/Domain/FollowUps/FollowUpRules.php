<?php

namespace App\Domain\FollowUps;

/**
 * Implicit follow-up (docs/SPEC.md section 14): which leads and opportunities have gone quiet,
 * what kind of follow-up to draft, the standard draft used when no AI is connected, and what a
 * person may do with a draft. AI drafts text only; a person decides (section 1, rule 7).
 *
 * Pure.
 */
final class FollowUpRules
{
    public const KINDS = ['whatsapp' => 'WhatsApp message', 'email' => 'Email', 'call' => 'Call reminder', 'meeting' => 'Meeting request'];

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const DISMISSED = 'dismissed';

    /** Early stages wait longer before a follow-up is drafted; late stages less. */
    private const EARLY = ['A', 'B', 'C1', 'C2'];

    private const LATE = ['C', 'D', 'C3', 'C4'];

    private const OPEN_LEADS = ['NEW', 'ASSIGNED', 'CONTACTED', 'PROFILED', 'QUALIFIED', 'COLD_CALL'];

    /**
     * Days without activity before a follow-up is drafted, or null when the record is not
     * followed up (closed, won, lost, converted).
     *
     * @param  array{lead: int, early: int, late: int}  $days
     */
    public static function idleLimit(string $kind, string $stageOrStatus, array $days): ?int
    {
        if ($kind === 'lead') {
            return in_array($stageOrStatus, self::OPEN_LEADS, true) ? $days['lead'] : null;
        }

        return match (true) {
            in_array($stageOrStatus, self::EARLY, true) => $days['early'],
            in_array($stageOrStatus, self::LATE, true) => $days['late'],
            default => null,
        };
    }

    /**
     * Whether a draft is due: quiet for at least the limit since the last activity (or since the
     * record was made), with nothing planned ahead and no draft waiting already.
     */
    public static function due(?int $limit, int $daysQuiet, bool $hasPlanned, bool $hasPendingDraft): bool
    {
        return $limit !== null && $daysQuiet >= $limit && ! $hasPlanned && ! $hasPendingDraft;
    }

    /**
     * The kind of follow-up. A message only to a doctor who agreed to that channel and can be
     * reached on it (WhatsApp first); otherwise a call, or a meeting request once a quotation is
     * out or the record is in negotiation.
     */
    public static function kind(bool $whatsApp, bool $email, bool $quoteOut, string $stageOrStatus): string
    {
        if ($whatsApp) {
            return 'whatsapp';
        }
        if ($email) {
            return 'email';
        }

        return $quoteOut || in_array($stageOrStatus, ['D', 'C4'], true) ? 'meeting' : 'call';
    }

    /**
     * The facts a draft is written from: what the person may see anyway (section 17). Never MSP,
     * cost or margin; values only from a quotation already issued to the customer.
     *
     * @param  array<string, mixed>  $c
     * @return array<string, string>
     */
    public static function facts(array $c): array
    {
        $f = [
            'Follow-up type' => self::KINDS[$c['kind']] ?? $c['kind'],
            'Written by' => (string) $c['owner'],
            'Customer' => (string) ($c['contact'] ?? ''),
            'Hospital' => (string) ($c['hospital'] ?? ''),
            'City' => (string) ($c['city'] ?? ''),
            'Record' => (string) $c['record'],
            'Stage' => (string) $c['stage'],
            'Product interest' => (string) ($c['product'] ?? ''),
            'Requirement' => (string) ($c['requirement'] ?? ''),
            'Expected close' => (string) ($c['expectedClose'] ?? ''),
            'Latest quotation' => (string) ($c['quote'] ?? ''),
            'Days without contact' => (string) $c['daysQuiet'],
            'Last interaction' => (string) ($c['lastInteraction'] ?? ''),
            'Pending action' => (string) ($c['pendingAction'] ?? ''),
            'Previous messages' => implode(' | ', array_slice((array) ($c['previous'] ?? []), 0, 3)),
        ];

        return array_filter(array_map(fn ($v) => mb_substr(trim(preg_replace('/\s+/u', ' ', $v)), 0, 400), $f), fn ($v) => $v !== '');
    }

    /**
     * The standard draft, used when no AI is connected or the AI gives nothing usable.
     *
     * @param  array<string, string>  $facts
     * @return array{subject: string, message: string}
     */
    public static function standardDraft(string $kind, array $facts): array
    {
        $who = $facts['Customer'] ?? 'Sir / Madam';
        $about = match (true) {
            isset($facts['Latest quotation']) => 'quotation '.preg_replace('/ issued.*$/', '', $facts['Latest quotation']),
            isset($facts['Product interest']) => 'your interest in '.$facts['Product interest'],
            default => 'our discussion',
        };
        $me = $facts['Written by'] ?? '';

        return match ($kind) {
            'whatsapp' => [
                'subject' => 'Follow-up: '.ucfirst($about),
                'message' => "Dear {$who}, following up on {$about}. Please let me know a convenient time to discuss, or if you need any further information. Regards, {$me}, Healthware",
            ],
            'email' => [
                'subject' => 'Following up: '.ucfirst($about),
                'message' => "Dear {$who},\n\nI am following up on {$about}. Please let me know if you need any further information, or a convenient time to discuss the next steps.\n\nRegards,\n{$me}\nHealthware",
            ],
            'meeting' => [
                'subject' => "Meeting with {$who}",
                'message' => "Ask {$who} for a meeting about {$about}.".(isset($facts['Pending action']) ? " Pending: {$facts['Pending action']}." : ''),
            ],
            default => [
                'subject' => "Call {$who}",
                'message' => "Call {$who} about {$about}".(isset($facts['Last interaction']) ? ". Last time: {$facts['Last interaction']}" : '').'.',
            ],
        };
    }

    /**
     * What an AI returned, made safe to show: trimmed, bounded, and refused when empty.
     *
     * @return array{subject: string, message: string}|null
     */
    public static function cleanAiDraft(mixed $subject, mixed $message, string $kind): ?array
    {
        if (! is_string($subject) || ! is_string($message)) {
            return null;
        }
        $message = trim(str_replace("\r", '', $message));
        $subject = trim(preg_replace('/\s+/u', ' ', $subject));
        $max = $kind === 'whatsapp' ? 700 : 2000;
        if ($message === '' || mb_strlen($message) > $max) {
            return null;
        }

        return ['subject' => mb_substr($subject !== '' ? $subject : 'Follow-up', 0, 150), 'message' => $message];
    }

    /**
     * Why a person may not act on a draft as asked.
     *
     * @param  array{status: string, kind: string, dismissReason?: ?string, message?: ?string, when?: ?string, today: string, isOwner: bool}  $in
     * @return array<string, string>
     */
    public static function actionProblems(string $action, array $in): array
    {
        if (! $in['isOwner']) {
            return ['draft' => 'Only the person it was drafted for can act on it.'];
        }
        if ($in['status'] !== self::PENDING) {
            return ['draft' => 'This draft has been dealt with already.'];
        }
        if ($action === 'dismiss') {
            return trim((string) ($in['dismissReason'] ?? '')) === '' ? ['dismiss_reason' => 'Say why it is not needed.'] : [];
        }
        $out = [];
        if (trim((string) ($in['message'] ?? '')) === '') {
            $out['message'] = 'Write the message.';
        }
        $when = trim((string) ($in['when'] ?? ''));
        if ($when === '') {
            $out['when'] = in_array($in['kind'], ['call', 'meeting'], true) ? 'Choose the day.' : 'Choose the day of the next follow-up.';
        } elseif ($when < $in['today'] || (! in_array($in['kind'], ['call', 'meeting'], true) && $when === $in['today'])) {
            $out['when'] = 'Choose a day after today.';
        }

        return $out;
    }

    /**
     * An ignored draft goes to the owner's manager once, after the set number of days.
     */
    public static function escalate(string $status, int $daysWaiting, int $limit, bool $escalatedAlready): bool
    {
        return $status === self::PENDING && ! $escalatedAlready && $daysWaiting >= $limit;
    }
}
