<?php

namespace App\Domain\Ask;

/**
 * Ask TEKAI (docs/SPEC.md section 17; the accepted prototype's question box): which of the set
 * questions a person asked. Answers come from their own scoped data, worked out by the CRM; an AI,
 * when on, only picks the question, never sees the data.
 *
 * Pure.
 */
final class AskIntents
{
    /** intent => [title, example] in the order they are offered. */
    public const ALL = [
        'follow_ups' => ['Follow-ups due', 'what should I follow up today'],
        'approvals' => ['Waiting for my approval', 'what is waiting for my approval'],
        'below_msp' => ['Quotations below MSP', 'which quotations are below MSP'],
        'demos' => ['Demos without follow-up', 'demos without follow-up'],
        'quotes' => ['Quotations expiring soon', 'which quotations expire soon'],
        'pipeline' => ['My pipeline', 'how is my pipeline'],
        'ar' => ['AR outstanding', 'AR outstanding'],
        'revenue' => ['Revenue this month', 'revenue this month'],
    ];

    /**
     * Word patterns, checked in this order: the first that matches wins ("overdue invoices" is
     * receivables, not follow-ups).
     */
    private const PATTERNS = [
        'ar' => '/\b(ar|receivables?|outstanding|ageing|aging|collections?|dues?|payments?|invoices?)\b/',
        'below_msp' => '/\bmsp\b|below (the )?minimum|minimum selling/',
        'demos' => '/\bdemos?\b/',
        'approvals' => '/\bapprov\w*|waiting for me|my approval|week plans?\b/',
        'revenue' => '/\b(revenue|sales this month|billing|billed|turnover|achievement)\b/',
        'quotes' => '/\b(quot\w*|proformas?|pis?|expir\w*)\b/',
        'pipeline' => '/\b(pipeline|opportunit\w*|funnel|closing|forecast)\b/',
        'follow_ups' => '/\b(follow[\s-]?ups?|follow up|today|overdue|due|pending|to ?do|tasks?|calls?|visits?)\b/',
    ];

    public static function match(string $question): ?string
    {
        $q = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $question)));
        if ($q === '') {
            return null;
        }
        foreach (self::PATTERNS as $intent => $pattern) {
            if (preg_match($pattern, $q)) {
                return $intent;
            }
        }

        return null;
    }

    public static function valid(?string $intent): bool
    {
        return $intent !== null && isset(self::ALL[$intent]);
    }

    /**
     * The answer to a question the CRM did not recognise: what it can answer.
     *
     * @return array{title: string, lines: list<string>, more: int, link: null, examples: list<string>}
     */
    public static function help(): array
    {
        return [
            'title' => 'What I can answer',
            'lines' => ['Answers use only the records you may see.'],
            'more' => 0,
            'link' => null,
            'examples' => array_values(array_map(fn ($v) => $v[1], self::ALL)),
        ];
    }

    /**
     * An answer: a title, at most $max lines, how many more there are, and where to see all.
     *
     * @param  list<string>  $lines
     * @return array{title: string, lines: list<string>, more: int, link: ?array{label: string, href: string}, examples: list<string>}
     */
    public static function answer(string $title, array $lines, ?string $linkLabel, ?string $href, string $empty, int $max = 6): array
    {
        return [
            'title' => $title,
            'lines' => $lines === [] ? [$empty] : array_slice($lines, 0, $max),
            'more' => max(0, count($lines) - $max),
            'link' => $href ? ['label' => (string) $linkLabel, 'href' => $href] : null,
            'examples' => [],
        ];
    }

    /** Indian rupees in lakh and crore: ₹46.75 L, ₹1.2 Cr. */
    public static function money(float $v): string
    {
        $abs = abs($v);
        $s = $abs >= 1e7 ? rtrim(rtrim(number_format($abs / 1e7, 2), '0'), '.').' Cr' : ($abs >= 1e5 ? rtrim(rtrim(number_format($abs / 1e5, 2), '0'), '.').' L' : number_format($abs, 0));

        return ($v < 0 ? '−' : '').'₹'.$s;
    }
}
