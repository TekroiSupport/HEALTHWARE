<?php

namespace App\Domain\Admin;

/**
 * The business settings Admin may change on the Settings tab (docs/SPEC.md sections 18 and 23.8).
 * Each overrides config('crm.<key>'), whose default is the spec's. Connection details (SAP, the
 * warehouses, price lists, customer groups) stay in the server's .env and are not here.
 *
 * Pure.
 */
final class SettingsCatalog
{
    /**
     * key => [label, note, type, min, max]. Types: int, number, money, nullable_money, int_list.
     *
     * @return array<string, array{label: string, note: string, type: string, min: float, max: float}>
     */
    public static function all(): array
    {
        return [
            'rm_msp_limit_percent' => ['label' => 'RM may approve below MSP up to', 'note' => '% below MSP; further needs the NSM [D4]', 'type' => 'number', 'min' => 0, 'max' => 100],
            'quote_valid_days' => ['label' => 'Quotation valid for', 'note' => 'days after it is issued', 'type' => 'int', 'min' => 1, 'max' => 365],
            'credit_hold_overdue_days' => ['label' => 'Credit hold when an invoice is overdue more than', 'note' => 'days; the sales order waits for Finance [D25]', 'type' => 'int', 'min' => 1, 'max' => 365],
            'po_pi_tolerance_percent' => ['label' => 'Customer PO may differ from the PI by', 'note' => '% before the order is held', 'type' => 'number', 'min' => 0, 'max' => 20],
            'demo_ultrasound_lead_days' => ['label' => 'Ultrasound demo booked at least', 'note' => 'days ahead (PCPNDT papers)', 'type' => 'int', 'min' => 0, 'max' => 60],
            'demo_cooling_days' => ['label' => 'Demo unit rests between demos', 'note' => 'days', 'type' => 'int', 'min' => 0, 'max' => 60],
            'robotic_advance_percent' => ['label' => 'Robotic close needs an advance of', 'note' => '% of the value in SAP since the PI', 'type' => 'number', 'min' => 0, 'max' => 100],
            'service_response_hours' => ['label' => 'Dealer service requests answered within', 'note' => 'hours', 'type' => 'int', 'min' => 1, 'max' => 720],
            'tender_nsm_above' => ['label' => 'NSM decides tender go / no-go above', 'note' => '₹ estimated value; below, the RM', 'type' => 'money', 'min' => 0, 'max' => 1e11],
            'tender_reminder_days' => ['label' => 'Tender reminders before each key date', 'note' => 'days, separated by commas', 'type' => 'int_list', 'min' => 0, 'max' => 60],
            'travel_rate_per_km' => ['label' => 'Travel allowance per km', 'note' => '₹; empty shows km only [D12]', 'type' => 'nullable_money', 'min' => 0, 'max' => 1000],
            'training_refresher_months' => ['label' => 'Training refresher due after', 'note' => 'months', 'type' => 'int', 'min' => 1, 'max' => 60],
            'post_install_visit_days' => ['label' => 'Post-installation visits owed at', 'note' => 'days after installation, separated by commas', 'type' => 'int_list', 'min' => 1, 'max' => 730],
            'library_share_days' => ['label' => 'Library links shared with doctors work for', 'note' => 'days', 'type' => 'int', 'min' => 1, 'max' => 90],
            'follow_up_days_lead' => ['label' => 'Draft a follow-up for a lead after', 'note' => 'days without activity', 'type' => 'int', 'min' => 1, 'max' => 180],
            'follow_up_days_early' => ['label' => 'Draft a follow-up for an early opportunity after', 'note' => 'days without activity (stages A, B; robotic C1, C2)', 'type' => 'int', 'min' => 1, 'max' => 180],
            'follow_up_days_late' => ['label' => 'Draft a follow-up for a late opportunity after', 'note' => 'days without activity (stages C, D; robotic C3, C4)', 'type' => 'int', 'min' => 1, 'max' => 180],
            'follow_up_escalate_days' => ['label' => 'Tell the manager of a follow-up draft left for', 'note' => 'days', 'type' => 'int', 'min' => 1, 'max' => 30],
            'library_max_mb' => ['label' => 'Largest Library file', 'note' => 'MB (the server must allow it too)', 'type' => 'int', 'min' => 1, 'max' => 500],
        ];
    }

    /**
     * Read a value typed by Admin. Returns [value, problem].
     *
     * @return array{0: mixed, 1: string|null}
     */
    public static function parse(string $key, ?string $raw): array
    {
        $def = self::all()[$key] ?? null;
        if ($def === null) {
            return [null, 'Unknown setting.'];
        }
        $raw = trim((string) $raw);
        $range = fn ($v) => $v < $def['min'] || $v > $def['max'] ? 'From '.self::show($def['min']).' to '.self::show($def['max']).'.' : null;

        return match ($def['type']) {
            'int' => ctype_digit($raw) ? [(int) $raw, $range((int) $raw)] : [null, 'A whole number.'],
            'number', 'money' => is_numeric($raw) ? [(float) $raw, $range((float) $raw)] : [null, 'A number.'],
            'nullable_money' => $raw === '' ? [null, null] : (is_numeric($raw) ? [(float) $raw, $range((float) $raw)] : [null, 'A number, or empty.']),
            'int_list' => self::intList($raw, $range),
        };
    }

    /**
     * @return array{0: mixed, 1: string|null}
     */
    private static function intList(string $raw, callable $range): array
    {
        $parts = array_filter(array_map('trim', explode(',', $raw)), fn ($p) => $p !== '');
        if ($parts === [] || array_filter($parts, fn ($p) => ! ctype_digit($p)) !== []) {
            return [null, 'Whole numbers separated by commas, e.g. 3,1,0.'];
        }
        $list = array_values(array_unique(array_map('intval', $parts)));
        rsort($list);
        foreach ($list as $v) {
            if ($problem = $range($v)) {
                return [null, $problem];
            }
        }

        return [$list, null];
    }

    private static function show(float $v): string
    {
        return $v == (int) $v ? number_format($v, 0, '.', ',') : (string) $v;
    }
}
