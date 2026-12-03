<?php

namespace App\Domain\Opportunities;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;

/**
 * Which stage moves are allowed and what each stage needs (docs/SPEC.md section 7.3).
 *
 * The caller passes what it knows about the opportunity as facts; facts owned by
 * modules not built yet (demos, quotations, sales orders) are simply false, so
 * the gate says what is missing instead of letting the stage be skipped.
 *
 * Pure.
 */
final class StageGate
{
    /**
     * Stages the user can move to from here.
     *
     * @return list<Stage>
     */
    public static function choices(Stage $from, Role $role, bool $robotic = false): array
    {
        if (! $role->maySell()) {
            return [];
        }
        $reopener = in_array($role, [Role::Rm, Role::Nsm], true);

        return match ($from) {
            Stage::A => [Stage::B, Stage::C, Stage::E],   // B (demo) may be skipped
            Stage::B => [Stage::C, Stage::E],
            Stage::C => [Stage::D, Stage::E],
            Stage::D => [Stage::F, Stage::E],
            // robotic: one stage at a time (section 7.4)
            Stage::C1 => [Stage::C2, Stage::E],
            Stage::C2 => [Stage::C3, Stage::E],
            Stage::C3 => [Stage::C4, Stage::E],
            Stage::C4 => [Stage::C5, Stage::E],
            // reopening a closed opportunity: RM or NSM only, back to where it was
            Stage::F => $reopener ? [Stage::A, Stage::B, Stage::C, Stage::D] : [],
            Stage::C5 => $reopener ? Stage::openRobotic() : [],
            Stage::E => $reopener ? ($robotic ? Stage::openRobotic() : [Stage::A, Stage::B, Stage::C, Stage::D]) : [],
        };
    }

    /**
     * What is missing to be in the stage, as a list of plain sentences. Empty when it may go ahead.
     *
     * @param  array<string, mixed>  $f  facts: account, contact, principal, bomLines, value, closeDate,
     *                                   approvedDemo, quotations, approvedQuoteOrPi, forecastStatusAll,
     *                                   customerPo, dealerSale, dealerAndEndUser, sapOrder,
     *                                   lossReason, competitor, remarks
     * @return list<string>
     */
    public static function missing(Stage $target, array $f): array
    {
        $out = [];
        $need = function (bool $ok, string $what) use (&$out) {
            if (! $ok) {
                $out[] = $what;
            }
        };

        // Every open stage needs what A needs: the record must stay complete.
        if ($target !== Stage::E) {
            $need((bool) ($f['account'] ?? false), 'Account linked (with Region and Cluster)');
            $need((bool) ($f['contact'] ?? false), 'Contact linked');
            $need((bool) ($f['principal'] ?? false), 'Principal selected');
            $need((int) ($f['bomLines'] ?? 0) > 0, 'BOM lines with quantity');
            $need((float) ($f['value'] ?? 0) > 0 && (bool) ($f['closeDate'] ?? false), 'Expected value and close date');
        }

        switch ($target) {
            case Stage::B:
                $need((bool) ($f['approvedDemo'] ?? false), 'Approved demo booking linked');
                break;

            case Stage::C:
                $need((int) ($f['quotations'] ?? 0) > 0, 'At least one quotation, budgetary or discounted');
                break;

            case Stage::D:
                $need((bool) ($f['approvedQuoteOrPi'] ?? false), 'Approved, unexpired discounted quote or Proforma Invoice');
                $need((bool) ($f['forecastStatusAll'] ?? false), 'Forecast status on every quoted item');
                break;

            case Stage::F:
                $need((bool) ($f['customerPo'] ?? false), 'Customer PO uploaded');
                if ($f['dealerSale'] ?? false) {
                    $need((bool) ($f['dealerAndEndUser'] ?? false), 'Dealer and end user set');
                }
                $need((bool) ($f['sapOrder'] ?? false), 'SAP sales order number returned');
                break;

            case Stage::C1:
            case Stage::C2:
            case Stage::C3:
            case Stage::C4:
            case Stage::C5:
                $out = [...$out, ...RoboticGate::missing($target, $f)];
                break;

            case Stage::E:
                $reason = (string) ($f['lossReason'] ?? '');
                $need($reason !== '', 'Loss reason selected');
                if ($reason === 'COMPETITOR') {
                    $need(trim((string) ($f['competitor'] ?? '')) !== '', 'Competitor recorded');
                }
                if ($reason === LookupList::OTHER) {
                    $need(trim((string) ($f['remarks'] ?? '')) !== '', 'Remarks (loss reason is Other)');
                }
                break;

            default:
                break;
        }

        return $out;
    }

    /**
     * Check a move: allowed, and nothing missing. Returns the problems; empty means go ahead.
     *
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    public static function check(Stage $from, Stage $to, Role $role, array $facts, ?string $reopenReason = null, bool $robotic = false): array
    {
        if (! in_array($to, self::choices($from, $role, $robotic), true)) {
            return ["An opportunity in {$from->value} {$from->label()} cannot move to {$to->value} {$to->label()}."];
        }

        $problems = self::missing($to, $facts);

        if (! $from->isOpen() && trim((string) $reopenReason) === '') {
            $problems[] = 'Reason for reopening';
        }

        return $problems;
    }
}
