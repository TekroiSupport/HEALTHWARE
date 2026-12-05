<?php

namespace App\Domain\Visits;

/**
 * Visit check-in, travel and plan vs actual (docs/SPEC.md section 14, decision D12).
 *
 * A visit is checked in on the spot with the phone's GPS fix and the time. With no usable
 * fix (a basement, no signal) it is checked in without one and the reason is kept. Travel
 * is the straight-line distance between a person's GPS check-ins of the same day, in order;
 * the trip to the first visit is not known and is not counted.
 *
 * Pure.
 */
final class VisitRules
{
    public const GPS = 'GPS';

    public const NO_FIX = 'NO_FIX';

    /** Checked in by scanning the hospital's site QR: being there is shown by the code; the location is kept when the phone gives a good one. */
    public const QR = 'QR';

    /** A fix less precise than this (metres) is not accepted as the visit's location. */
    public const MAX_ACCURACY_M = 250;

    /** Mean Earth radius, km. */
    private const EARTH_KM = 6371.0088;

    /**
     * What checking in to a visit is missing.
     *
     * @param  array{status: string, checked_in: bool, date: string, today: string, method?: string|null, lat?: float|int|string|null, lng?: float|int|string|null, accuracy?: float|int|string|null, note?: string|null}  $in
     * @return array<string, string>
     */
    public static function checkInProblems(array $in): array
    {
        if ($in['checked_in']) {
            return ['visit' => 'Already checked in.'];
        }
        if ($in['status'] !== 'PLANNED') {
            return ['visit' => 'Only a planned visit can be checked in.'];
        }
        if ($in['date'] !== $in['today']) {
            return ['visit' => 'Check in on the day of the visit. Reschedule it if the day changed.'];
        }

        return match ($in['method'] ?? null) {
            self::GPS => self::fixProblems($in['lat'] ?? null, $in['lng'] ?? null, $in['accuracy'] ?? null),
            self::NO_FIX => trim((string) ($in['note'] ?? '')) === '' ? ['note' => 'Say why there is no location.'] : [],
            self::QR => [],
            default => ['method' => 'Check in with the location, or without it and a reason.'],
        };
    }

    /**
     * @return array<string, string>
     */
    public static function fixProblems(mixed $lat, mixed $lng, mixed $accuracy): array
    {
        if (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return ['location' => 'The location could not be read. Try again, or check in without it.'];
        }
        if (! is_numeric($accuracy) || (float) $accuracy < 0) {
            return ['location' => 'The phone did not say how precise the location is. Try again.'];
        }
        if ((float) $accuracy > self::MAX_ACCURACY_M) {
            return ['location' => 'The location is only good to '.number_format((float) $accuracy).' m. Step outside or wait for a better fix, or check in without it and say why.'];
        }

        return [];
    }

    /**
     * The location kept with a check-in: a GPS one always (it was checked), a site QR one only
     * when the phone gave a good fix; none otherwise.
     *
     * @return array{lat: float, lng: float, accuracy: int}|null
     */
    public static function keptLocation(string $method, mixed $lat, mixed $lng, mixed $accuracy): ?array
    {
        if (! in_array($method, [self::GPS, self::QR], true) || self::fixProblems($lat, $lng, $accuracy) !== []) {
            return null;
        }

        return ['lat' => round((float) $lat, 6), 'lng' => round((float) $lng, 6), 'accuracy' => (int) round((float) $accuracy)];
    }

    /**
     * How a check-in was made, for screens: "location to 18 m", "site QR · location to 18 m",
     * "no location: <reason>".
     */
    public static function checkInLabel(?string $method, ?int $accuracy, ?string $note): string
    {
        $where = $accuracy !== null ? "location to {$accuracy} m" : null;

        return match ($method) {
            self::QR => 'site QR'.($where ? " · {$where}" : ''),
            self::GPS => (string) $where,
            default => 'no location: '.$note,
        };
    }

    /** Great-circle distance in km. */
    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_KM * asin(min(1.0, sqrt($a)));
    }

    /**
     * One person's travel in one day: the legs between consecutive GPS check-ins, in time order.
     * Points without a fix are skipped.
     *
     * @param  list<array{lat: float|null, lng: float|null}>  $points  in check-in order
     */
    public static function dayKm(array $points): float
    {
        $km = 0.0;
        $prev = null;
        foreach ($points as $p) {
            if ($p['lat'] === null || $p['lng'] === null) {
                continue;
            }
            if ($prev !== null) {
                $km += self::distanceKm($prev['lat'], $prev['lng'], (float) $p['lat'], (float) $p['lng']);
            }
            $prev = ['lat' => (float) $p['lat'], 'lng' => (float) $p['lng']];
        }

        return round($km, 1);
    }

    /** The travel amount at the rate per km, or null when no rate is set [D12]. */
    public static function travelAmount(float $km, ?float $ratePerKm): ?float
    {
        return $ratePerKm === null ? null : round($km * $ratePerKm, 2);
    }

    /**
     * Plan vs actual. Each visit: whether it was in the week plan, its status, whether it was
     * checked in, and its date. A planned visit counts as visited when checked in or completed;
     * as missed when its day has passed without either. A visit outside the plan that was
     * checked in or completed is unplanned.
     *
     * @param  list<array{planned: bool, status: string, checked_in: bool, date: string}>  $visits
     * @return array{planned: int, visited: int, missed: int, open: int, unplanned: int, compliance: float|null}
     */
    public static function planVsActual(array $visits, string $today): array
    {
        $out = ['planned' => 0, 'visited' => 0, 'missed' => 0, 'open' => 0, 'unplanned' => 0];
        foreach ($visits as $v) {
            $happened = $v['checked_in'] || $v['status'] === 'COMPLETED';
            if (! $v['planned']) {
                $out['unplanned'] += $happened ? 1 : 0;

                continue;
            }
            $out['planned']++;
            if ($happened) {
                $out['visited']++;
            } elseif ($v['date'] < $today || in_array($v['status'], ['CANCELLED', 'RESCHEDULED'], true)) {
                $out['missed']++;
            } else {
                $out['open']++;
            }
        }
        $due = $out['visited'] + $out['missed'];

        return [...$out, 'compliance' => $due > 0 ? round(100 * $out['visited'] / $due, 1) : null];
    }
}
