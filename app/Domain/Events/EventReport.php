<?php

namespace App\Domain\Events;

/**
 * Cost per lead and per order of an event (docs/SPEC.md section 7.2). Pure.
 */
final class EventReport
{
    /**
     * @return array{perLead: float|null, perOrder: float|null}
     */
    public static function costs(?float $cost, int $leads, int $orders): array
    {
        if ($cost === null || $cost <= 0) {
            return ['perLead' => null, 'perOrder' => null];
        }

        return [
            'perLead' => $leads > 0 ? round($cost / $leads, 2) : null,
            'perOrder' => $orders > 0 ? round($cost / $orders, 2) : null,
        ];
    }
}
