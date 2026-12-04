<?php

namespace App\Domain\Digest;

/**
 * The daily digest (docs/SPEC.md section 17; prototype "Daily digest · 07:30 · on"): what the
 * person's day holds and what waits for them, in a few lines. Nothing to say, nothing sent.
 *
 * Pure.
 */
final class DigestRules
{
    /**
     * @param  array{
     *     today: int, firstToday: list<string>, overdue: int, followUps: int, quotesToApprove: int,
     *     plansToReview: int, doneYesterday: int, leadsYesterday: int, quotesDecidedYesterday: int, teamOverdue: ?int
     * }  $c
     * @return array{title: string, lines: list<string>}|null
     */
    public static function compose(string $dayLabel, array $c): ?array
    {
        $n = fn (int $count, string $one, string $many) => $count.' '.($count === 1 ? $one : $many);
        $lines = [];

        if ($c['today'] > 0) {
            $more = $c['today'] - count($c['firstToday']);
            $lines[] = 'Today: '.$n($c['today'], 'activity', 'activities').' — '.implode('; ', $c['firstToday']).($more > 0 ? "; and {$more} more" : '');
        }
        if ($c['overdue'] > 0) {
            $lines[] = 'Overdue: '.$n($c['overdue'], 'activity', 'activities').' to complete or reschedule';
        }
        $waiting = array_filter([
            $c['quotesToApprove'] ? $n($c['quotesToApprove'], 'quotation', 'quotations').' to approve' : null,
            $c['plansToReview'] ? $n($c['plansToReview'], 'week plan', 'week plans').' to review' : null,
            $c['followUps'] ? $n($c['followUps'], 'follow-up draft', 'follow-up drafts').' to review' : null,
        ]);
        if ($waiting !== []) {
            $lines[] = 'Waiting for you: '.implode(', ', $waiting);
        }
        if (($c['teamOverdue'] ?? 0) > 0) {
            $lines[] = 'Your team: '.$n($c['teamOverdue'], 'activity', 'activities').' overdue';
        }
        $yesterday = array_filter([
            $c['doneYesterday'] ? $n($c['doneYesterday'], 'activity', 'activities').' done' : null,
            $c['leadsYesterday'] ? $n($c['leadsYesterday'], 'new lead', 'new leads').' assigned to you' : null,
            $c['quotesDecidedYesterday'] ? $n($c['quotesDecidedYesterday'], 'quotation', 'quotations').' decided' : null,
        ]);
        // yesterday alone is not worth a message
        if ($lines === []) {
            return null;
        }
        if ($yesterday !== []) {
            $lines[] = 'Yesterday: '.implode(', ', $yesterday);
        }

        return ['title' => "Your day · {$dayLabel}", 'lines' => $lines];
    }

    /**
     * The first activities of the day as "10:00 Call: Dr. Rao".
     */
    public static function activityLine(string $time, string $type, string $subject): string
    {
        return trim("{$time} {$type}: ".mb_substr(trim($subject), 0, 60));
    }
}
