<?php

namespace App\Domain\Accounts;

/**
 * The Account 360 summary (docs/SPEC.md section 17): the facts a viewer may see about a hospital,
 * a standard summary of them, and a suggested next step. Never amounts, MSP, cost or margin:
 * the same facts go to the AI when it is on [D28].
 *
 * Pure.
 */
final class AccountSummary
{
    /**
     * @param  array{
     *   name: string, kind: string, city: string, state: ?string, region: string, cluster: string, owner: ?string,
     *   beds: ?int, ots: ?int, departments: list<string>,
     *   doctors: int, kols: int, whatsapp: int, email: int, primary: ?string,
     *   open: list<array{title: string, stage: string, principal: string, closeOn: string}>, won12: int, lost12: int,
     *   quote: ?array{no: string, version: int, validUntil: ?string},
     *   lastContact: ?array{date: string, what: string}, daysQuiet: ?int, next: ?array{date: string, what: string}, overdue: int,
     *   demo: ?array{no: ?string, unit: string, dates: string, status: string, score: ?float},
     *   tenders: int, nextBidDue: ?string, sapCode: ?string
     * }  $c
     * @return array<string, string>
     */
    public static function facts(array $c): array
    {
        $size = implode(', ', array_filter([$c['beds'] ? "{$c['beds']} beds" : null, $c['ots'] ? "{$c['ots']} OTs" : null]));
        $f = [
            'Account' => "{$c['name']}: {$c['kind']}, {$c['city']}".($c['state'] ? ", {$c['state']}" : ''),
            'Territory' => "{$c['region']} · {$c['cluster']}".($c['owner'] ? " · owner {$c['owner']}" : ''),
            'Size' => $size,
            'Departments' => implode(', ', array_slice($c['departments'], 0, 8)),
            'Doctors' => $c['doctors'] === 0 ? 'none recorded' : $c['doctors'].($c['kols'] ? " ({$c['kols']} KOL)" : '').'; '.$c['whatsapp'].' agreed to WhatsApp, '.$c['email'].' to email',
            'Primary contact' => (string) $c['primary'],
            'Open opportunities' => $c['open'] === [] ? 'none' : implode('; ', array_map(fn ($o) => "{$o['title']} ({$o['stage']}, {$o['principal']}, closes {$o['closeOn']})", array_slice($c['open'], 0, 5)))
                .(count($c['open']) > 5 ? '; and '.(count($c['open']) - 5).' more' : ''),
            'Last 12 months' => $c['won12'] || $c['lost12'] ? "{$c['won12']} won, {$c['lost12']} lost" : '',
            'Latest quotation' => $c['quote'] ? "{$c['quote']['no']} v{$c['quote']['version']} issued".($c['quote']['validUntil'] ? ", valid until {$c['quote']['validUntil']}" : '') : '',
            'Last contact' => $c['lastContact'] ? "{$c['lastContact']['date']}: {$c['lastContact']['what']}".($c['daysQuiet'] !== null ? " ({$c['daysQuiet']} days ago)" : '') : 'none recorded',
            'Next planned' => $c['next'] ? "{$c['next']['date']}: {$c['next']['what']}" : 'nothing',
            'Overdue activities' => $c['overdue'] ? (string) $c['overdue'] : '',
            'Latest demo' => $c['demo'] ? trim(($c['demo']['no'] ?? '')." {$c['demo']['unit']}, {$c['demo']['dates']}, {$c['demo']['status']}".($c['demo']['score'] !== null ? ", feedback {$c['demo']['score']} / 5" : '')) : '',
            'Open tenders' => $c['tenders'] ? $c['tenders'].($c['nextBidDue'] ? ", next bid due {$c['nextBidDue']}" : '') : '',
            'In SAP' => $c['sapCode'] ? "customer {$c['sapCode']}" : 'not yet a customer',
        ];

        return array_filter(array_map(fn ($v) => mb_substr(trim(preg_replace('/\s+/u', ' ', $v)), 0, 500), $f), fn ($v) => $v !== '');
    }

    /**
     * The standard summary: the facts as short lines, in reading order.
     *
     * @param  array<string, string>  $facts
     * @return list<string>
     */
    public static function standard(array $facts): array
    {
        $line = fn (string $k, string $prefix = '') => isset($facts[$k]) ? $prefix.$facts[$k] : null;

        return array_values(array_filter([
            trim(($facts['Account'] ?? '').(isset($facts['Size']) ? ' · '.$facts['Size'] : '').'.'),
            $line('Territory', 'Territory: '),
            $line('Departments', 'Departments: '),
            $line('Doctors', 'Doctors: ').(isset($facts['Primary contact']) ? '. Primary contact: '.$facts['Primary contact'] : ''),
            $line('Open opportunities', 'Open opportunities: '),
            $line('Last 12 months', 'Last 12 months: '),
            $line('Latest quotation', 'Latest quotation: '),
            $line('Last contact', 'Last contact: ').(isset($facts['Next planned']) ? '. Next: '.$facts['Next planned'] : ''),
            $line('Overdue activities', 'Overdue activities: '),
            $line('Latest demo', 'Latest demo: '),
            $line('Open tenders', 'Open tenders: '),
            $line('In SAP', 'In SAP: '),
        ], fn ($v) => $v !== null && $v !== '' && $v !== '.'));
    }

    /**
     * A suggested next step from the facts, or null.
     *
     * @param  ?string  $quoteValidUntil  Y-m-d
     */
    public static function nextStep(int $overdue, bool $planned, int $open, ?string $quoteValidUntil, string $today, ?int $daysQuiet): ?string
    {
        if ($overdue > 0) {
            return 'Complete or reschedule the overdue '.($overdue === 1 ? 'activity' : 'activities').'.';
        }
        if ($quoteValidUntil !== null && $quoteValidUntil >= $today && (strtotime($quoteValidUntil) - strtotime($today)) <= 14 * 86400) {
            return 'The quotation is valid until '.date('j M', strtotime($quoteValidUntil)).': follow up before then.';
        }
        if ($open > 0 && ! $planned) {
            return 'Nothing is planned: plan the next call or visit.';
        }
        if ($open === 0 && ($daysQuiet === null || $daysQuiet >= 90)) {
            return 'No open opportunity and no recent contact: worth a prospecting visit.';
        }

        return null;
    }

    /**
     * What the AI returned, made safe to show, or null.
     *
     * @return array{summary: string, nextStep: ?string}|null
     */
    public static function cleanAi(mixed $summary, mixed $nextStep): ?array
    {
        if (! is_string($summary)) {
            return null;
        }
        $summary = trim(str_replace("\r", '', $summary));
        if ($summary === '' || mb_strlen($summary) > 1500) {
            return null;
        }
        $next = is_string($nextStep) ? trim(preg_replace('/\s+/u', ' ', $nextStep)) : '';

        return ['summary' => $summary, 'nextStep' => $next === '' ? null : mb_substr($next, 0, 300)];
    }
}
