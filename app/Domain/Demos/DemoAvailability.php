<?php

namespace App\Domain\Demos;

use DateTimeImmutable;

/**
 * Whether a demo unit can be booked for some dates (docs/SPEC.md section 11.1).
 *
 * - Units are booked by serial number.
 * - Ultrasound: the start is at least 3 days from today. Other products: no lead time.
 * - A booking blocks the unit from its start to its end + 7 days. No overlap.
 * - An extension moves the end; the block becomes the new end + 7 days.
 * - A unit returned to the warehouse is free again from the day it is back.
 * - A unit not back after end + 7 still lets future bookings in [decision D7];
 *   its dispatch is what gets blocked (see overdue()).
 *
 * Pure. Dates are Y-m-d strings.
 */
final class DemoAvailability
{
    public const ULTRASOUND_LEAD_DAYS = 3;

    public const BUFFER_DAYS = 7;

    /**
     * @param  array{ultrasound: bool, serial?: string}  $unit
     * @param  array{starts_on: string, ends_on: string, id?: int|null, extension?: bool}  $request
     * @param  list<array{id: int, starts_on: string, ends_on: string, returned_on?: string|null, no?: string, holder?: string, location?: string}>  $bookings  other bookings of this unit, not rejected or cancelled
     * @return array{ok: bool, problems: list<string>, clash: array{no: string, holder: string, location: string, until: string}|null, nextFree: string|null}
     */
    public static function check(array $unit, array $request, array $bookings, string $today): array
    {
        $problems = [];
        $start = $request['starts_on'];
        $end = $request['ends_on'];
        $ownId = $request['id'] ?? null;
        $bookings = array_values(array_filter($bookings, fn ($b) => $ownId === null || $b['id'] !== $ownId));

        if ($end < $start) {
            $problems[] = 'The end date must be on or after the start date.';
        }

        $earliest = self::earliestStart($unit['ultrasound'], $today);
        if (! ($request['extension'] ?? false) && $start < $earliest) {
            $problems[] = $unit['ultrasound']
                ? 'An ultrasound demo can start '.self::ULTRASOUND_LEAD_DAYS.' days from today at the earliest ('.self::show($earliest).').'
                : 'The start date cannot be in the past.';
        }

        $clash = null;
        if ($end >= $start) {
            foreach ($bookings as $b) {
                if (self::overlaps($start, self::blockEnd($end), $b)) {
                    $clash = [
                        'no' => $b['no'] ?? '',
                        'holder' => $b['holder'] ?? '',
                        'location' => $b['location'] ?? '',
                        'until' => self::blockedUntil($b),
                    ];
                    break;
                }
            }
        }

        $nextFree = null;
        if ($clash !== null) {
            $nextFree = self::nextFree($unit['ultrasound'], self::days($start, $end), $bookings, $today);
            $who = trim(($clash['holder'] !== '' ? ' by '.$clash['holder'] : '').($clash['no'] !== '' ? " ({$clash['no']})" : ''));
            $problems[] = trim(($unit['serial'] ?? 'The unit').' is held'.($who !== '' ? ' '.$who : '')
                .($clash['location'] !== '' ? ' at '.$clash['location'] : '')
                .' until '.self::show($clash['until']).'.')
                .' Next free for these many days: '.self::show($nextFree).'.';
        }

        return ['ok' => $problems === [], 'problems' => $problems, 'clash' => $clash, 'nextFree' => $nextFree];
    }

    public static function earliestStart(bool $ultrasound, string $today): string
    {
        return $ultrasound ? self::add($today, self::ULTRASOUND_LEAD_DAYS) : $today;
    }

    /**
     * Last day a booking keeps the unit: the day before it came back, or end + 7 days.
     *
     * @param  array{ends_on: string, starts_on: string, returned_on?: string|null}  $b
     */
    public static function blockedUntil(array $b): string
    {
        $returned = $b['returned_on'] ?? null;

        return $returned !== null ? self::add($returned, -1) : self::blockEnd($b['ends_on']);
    }

    /**
     * Not back in the warehouse after end + 7 days: dispatches of this unit are blocked [D7].
     *
     * @param  array{ends_on: string, returned_on?: string|null}  $b
     */
    public static function overdue(array $b, string $today): bool
    {
        return ($b['returned_on'] ?? null) === null && $today > self::blockEnd($b['ends_on']);
    }

    /**
     * What stops the unit leaving the warehouse for this booking: it is still out on
     * another demo and not back [decision D7], or it needs service.
     *
     * @param  list<array{id: int, status: string, ends_on: string, returned_on?: string|null, no?: string, location?: string}>  $others  other bookings of the unit
     * @return list<string>
     */
    public static function dispatchProblems(string $serial, string $condition, array $others): array
    {
        $out = [];
        foreach ($others as $b) {
            if (in_array($b['status'], [DemoFlow::DISPATCHED, DemoFlow::AT_SITE], true) && ($b['returned_on'] ?? null) === null) {
                $out[] = "{$serial} is still out on ".($b['no'] ?? 'another demo').(($b['location'] ?? '') !== '' ? " at {$b['location']}" : '')
                    .' (due back '.self::show($b['ends_on']).'). It can leave once it is back in the warehouse.';
            }
        }
        if ($condition !== 'GOOD') {
            $out[] = "{$serial} needs service before it can go out.";
        }

        return $out;
    }

    /**
     * The first start date from which the unit is free for a booking of $days days.
     *
     * @param  list<array{id: int, starts_on: string, ends_on: string, returned_on?: string|null}>  $bookings
     */
    public static function nextFree(bool $ultrasound, int $days, array $bookings, string $today): string
    {
        $candidate = self::earliestStart($ultrasound, $today);
        usort($bookings, fn ($a, $b) => strcmp($a['starts_on'], $b['starts_on']));

        // each pass either finds no overlap or moves past one booking: at most n + 1 passes
        for ($i = 0; $i <= count($bookings); $i++) {
            $moved = false;
            foreach ($bookings as $b) {
                if (self::overlaps($candidate, self::blockEnd(self::add($candidate, $days - 1)), $b)) {
                    $candidate = max($candidate, self::add(self::blockedUntil($b), 1));
                    $moved = true;
                }
            }
            if (! $moved) {
                break;
            }
        }

        return $candidate;
    }

    /**
     * Inclusive number of days from start to end.
     */
    public static function days(string $start, string $end): int
    {
        return max(1, (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->format('%r%a') + 1);
    }

    /**
     * @param  array{starts_on: string, ends_on: string, returned_on?: string|null}  $b
     */
    private static function overlaps(string $start, string $blockEnd, array $b): bool
    {
        $bEnd = self::blockedUntil($b);

        return $bEnd >= $b['starts_on'] && $start <= $bEnd && $blockEnd >= $b['starts_on'];
    }

    private static function blockEnd(string $end): string
    {
        return self::add($end, self::BUFFER_DAYS);
    }

    private static function add(string $date, int $days): string
    {
        return (new DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    private static function show(string $date): string
    {
        return (new DateTimeImmutable($date))->format('j M Y');
    }
}
