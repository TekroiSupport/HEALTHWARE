<?php

namespace App\Domain\Tenders;

/**
 * Tenders (docs/SPEC.md section 23.4; prototype "Tenders"): a public tender (GeM, CPPP, a state
 * portal) from capture to result.
 *
 * Captured → Go/no-go with the approver → Go (bid being prepared) or No-go → Bid submitted →
 * Technical bid opened → Financial bid opened → Won or Lost. A buyer may cancel at any point
 * before the result. The Sales Exec recommends go or no-go; the RM decides, the NSM above
 * CRM_TENDER_NSM_ABOVE (₹1 Cr, as in the prototype).
 *
 * Pure.
 */
final class TenderRules
{
    public const CAPTURED = 'CAPTURED';

    public const GO_PENDING = 'GO_PENDING';

    public const GO = 'GO';

    public const NO_GO = 'NO_GO';

    public const SUBMITTED = 'SUBMITTED';

    public const TECHNICAL = 'TECHNICAL';

    public const FINANCIAL = 'FINANCIAL';

    public const WON = 'WON';

    public const LOST = 'LOST';

    public const CANCELLED = 'CANCELLED';

    public const OPEN = [self::CAPTURED, self::GO_PENDING, self::GO, self::SUBMITTED, self::TECHNICAL, self::FINANCIAL];

    /** Key dates, in order, with their labels. */
    public const DATES = [
        'published_on' => 'Published', 'pre_bid_on' => 'Pre-bid meeting', 'query_close_on' => 'Queries close',
        'bid_due_on' => 'Bid due', 'technical_opening_on' => 'Technical opening', 'financial_opening_on' => 'Financial opening',
    ];

    public const COMPLIED = 'COMPLIED';

    public const DEVIATION = 'DEVIATION';

    public const NOT_COMPLIED = 'NOT_COMPLIED';

    public const PENDING = 'PENDING';

    /** A product compliant at least this much is a go on the checklist (prototype: 80%). */
    public const COMPLIANCE_FOR_GO = 80;

    public static function label(string $stage): string
    {
        return match ($stage) {
            self::CAPTURED => 'Captured',
            self::GO_PENDING => 'Go / no-go with approver',
            self::GO => 'Go · preparing bid',
            self::NO_GO => 'No-go',
            self::SUBMITTED => 'Bid submitted',
            self::TECHNICAL => 'Technical bid opened',
            self::FINANCIAL => 'Financial bid opened',
            self::WON => 'Won',
            self::LOST => 'Lost',
            self::CANCELLED => 'Cancelled by buyer',
            default => $stage,
        };
    }

    public static function isOpen(string $stage): bool
    {
        return in_array($stage, self::OPEN, true);
    }

    /** Who decides go / no-go: the RM, or the NSM for a large tender. */
    public static function approverRole(float $estimatedValue, float $nsmAbove): string
    {
        return $estimatedValue > $nsmAbove ? 'NSM' : 'RM';
    }

    /**
     * The compliance matrix in numbers. Complied counts towards the %; a deviation does not.
     *
     * @param  list<string>  $statuses
     * @return array{total: int, complied: int, deviation: int, notComplied: int, pending: int, percent: float|null}
     */
    public static function compliance(array $statuses): array
    {
        $count = fn (string $s) => count(array_filter($statuses, fn ($x) => $x === $s));
        $total = count($statuses);

        return ['total' => $total, 'complied' => $count(self::COMPLIED), 'deviation' => $count(self::DEVIATION),
            'notComplied' => $count(self::NOT_COMPLIED), 'pending' => $count(self::PENDING),
            'percent' => $total > 0 ? round(100 * $count(self::COMPLIED) / $total, 1) : null];
    }

    /**
     * The go / no-go checklist (prototype): what the approver sees next to the recommendation.
     * Eligibility, EMD capacity and a realistic L1 are the Exec's own answers.
     *
     * @param  array{total: int, complied: int, notComplied: int, percent: float|null}  $compliance
     * @return list<array{item: string, ok: bool}>
     */
    public static function checklist(array $compliance, bool $eligible, bool $emdCapacity, bool $l1Realistic): array
    {
        $pct = $compliance['percent'];

        return [
            ['item' => 'Eligibility and turnover met', 'ok' => $eligible],
            ['item' => $compliance['total'] === 0 ? 'Compliance matrix not filled yet'
                : 'Product compliant ≥ '.self::COMPLIANCE_FOR_GO."% · {$compliance['complied']} of {$compliance['total']} = {$pct}%", 'ok' => $pct !== null && $pct >= self::COMPLIANCE_FOR_GO],
            ['item' => $compliance['notComplied'] > 0 ? "{$compliance['notComplied']} ".($compliance['notComplied'] === 1 ? 'clause' : 'clauses').' not complied' : 'No clause marked not complied', 'ok' => $compliance['notComplied'] === 0],
            ['item' => 'EMD and bank guarantee capacity available', 'ok' => $emdCapacity],
            ['item' => 'L1 realistic against the competition', 'ok' => $l1Realistic],
        ];
    }

    /**
     * What moving a tender to the next stage is missing.
     *
     * @param  array{stage: string, bid_due_on: string|null, emd_status: string|null, pending_clauses: int, clauses: int, our_rank: int|null, our_price: float|null, reason: string|null}  $t
     * @return array<string, string>
     */
    public static function moveProblems(string $to, array $t): array
    {
        $from = $t['stage'];
        $allowed = [
            self::GO => [self::SUBMITTED],
            self::SUBMITTED => [self::TECHNICAL],
            self::TECHNICAL => [self::FINANCIAL, self::LOST],
            self::FINANCIAL => [self::WON, self::LOST],
        ][$from] ?? [];
        if ($to === self::CANCELLED) {
            if (! self::isOpen($from)) {
                return ['stage' => 'Only an open tender can be cancelled.'];
            }

            return trim((string) $t['reason']) === '' ? ['reason' => 'Say why the buyer cancelled it.'] : [];
        }
        if (! in_array($to, $allowed, true)) {
            return ['stage' => 'A tender at "'.self::label($from).'" cannot move to "'.self::label($to).'".'];
        }

        $out = [];
        if ($to === self::SUBMITTED) {
            if ($t['bid_due_on'] === null) {
                $out['bid_due_on'] = 'Set the bid due date.';
            }
            if ($t['clauses'] === 0) {
                $out['clauses'] = 'Fill the compliance matrix before submitting.';
            } elseif ($t['pending_clauses'] > 0) {
                $out['clauses'] = "{$t['pending_clauses']} ".($t['pending_clauses'] === 1 ? 'clause has' : 'clauses have').' no answer yet.';
            }
            if (! in_array($t['emd_status'], ['SUBMITTED', 'EXEMPT'], true)) {
                $out['emd'] = 'Record the EMD as submitted, or the exemption.';
            }
        }
        if ($to === self::LOST && $from === self::TECHNICAL && trim((string) $t['reason']) === '') {
            $out['reason'] = 'Say why the technical bid was not qualified.';
        }
        if ($from === self::FINANCIAL) {
            if ($t['our_rank'] === null || $t['our_price'] === null) {
                $out['result'] = 'Record our price and rank from the financial opening.';
            } elseif ($to === self::WON && $t['our_rank'] !== 1) {
                $out['result'] = 'Only L1 wins: our rank is L'.$t['our_rank'].'.';
            }
        }

        return $out;
    }

    /**
     * EMD (earnest money deposit) moves: not issued → submitted → refunded or forfeited; or exempt (MSE / startup).
     */
    public static function emdMoveProblem(string $from, string $to): ?string
    {
        $ok = ['NOT_ISSUED' => ['SUBMITTED', 'EXEMPT'], 'SUBMITTED' => ['REFUNDED', 'FORFEITED'], 'EXEMPT' => ['NOT_ISSUED']][$from] ?? [];

        return in_array($to, $ok, true) ? null : 'The EMD cannot go from '.strtolower(str_replace('_', ' ', $from)).' to '.strtolower(str_replace('_', ' ', $to)).'.';
    }

    /**
     * Reminders due now: for each key date not yet passed, at each lead time (days before) reached
     * and not yet sent. Keys are "date_field:date:days", so a date moved by a corrigendum is reminded again.
     *
     * @param  array<string, string|null>  $dates  field => Y-m-d
     * @param  list<int>  $leadDays  e.g. [3, 1, 0]
     * @param  list<string>  $sent
     * @return list<array{key: string, field: string, days: int}>
     */
    public static function remindersDue(array $dates, string $today, array $leadDays, array $sent): array
    {
        $out = [];
        foreach ($dates as $field => $date) {
            if ($date === null || $date < $today || $field === 'published_on') {
                continue;
            }
            $left = (int) round((strtotime($date) - strtotime($today)) / 86400);
            // only the nearest lead time reached, so a tender captured late does not send three at once
            $due = array_values(array_filter($leadDays, fn ($d) => $left <= $d));
            if ($due === []) {
                continue;
            }
            $d = min($due);
            $key = "{$field}:{$date}:{$d}";
            if (! in_array($key, $sent, true)) {
                $out[] = ['key' => $key, 'field' => $field, 'days' => $left];
            }
        }

        return $out;
    }

    /**
     * Win rate over decided tenders: by count and by value.
     *
     * @param  list<array{stage: string, value: float}>  $tenders
     * @return array{decided: int, won: int, lost: int, noGo: int, open: int, rate: float|null, valueRate: float|null, wonValue: float}
     */
    public static function winRate(array $tenders): array
    {
        $by = fn (string $s) => array_values(array_filter($tenders, fn ($t) => $t['stage'] === $s));
        $won = $by(self::WON);
        $lost = $by(self::LOST);
        $decided = count($won) + count($lost);
        $wonValue = array_sum(array_column($won, 'value'));
        $decidedValue = $wonValue + array_sum(array_column($lost, 'value'));

        return ['decided' => $decided, 'won' => count($won), 'lost' => count($lost), 'noGo' => count($by(self::NO_GO)),
            'open' => count(array_filter($tenders, fn ($t) => self::isOpen($t['stage']))),
            'rate' => $decided > 0 ? round(100 * count($won) / $decided, 1) : null,
            'valueRate' => $decidedValue > 0 ? round(100 * $wonValue / $decidedValue, 1) : null, 'wonValue' => $wonValue];
    }
}
