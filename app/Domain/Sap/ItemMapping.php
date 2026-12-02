<?php

namespace App\Domain\Sap;

/**
 * How a SAP item becomes the CRM's copy of it (docs/SPEC.md section 2.1, decision D23).
 *
 * Checked in HWPL's SAP:
 * - the principal is the item's manufacturer (OMRC), e.g. 15 Richard Wolf, 5 DAMS (Dornier);
 * - MRP is price list "GI Equipment MRP", which holds MRP for every principal;
 * - MSP price lists are named "<prefix> <Equipment|Spares|Accessories|Consumables> MSP"
 *   ("BK Equipment MSP", "DAMS Spares MSP"); the category comes from the item group name;
 * - until U_ISULTRASOUND exists, an item is ultrasound when it is equipment in an
 *   "Ultrasound" item group (the machines that need PCPNDT).
 *
 * Pure.
 */
final class ItemMapping
{
    public const EQUIPMENT = 'Equipment';

    public static function category(string $itemGroup): string
    {
        $g = strtolower($itemGroup);

        return match (true) {
            // "RW-Accessories&Spares" holds what Sales quotes: accessories first
            str_contains($g, 'access') => 'Accessories',
            str_contains($g, 'spare') => 'Spares',
            str_contains($g, 'consum') => 'Consumables',
            default => self::EQUIPMENT,
        };
    }

    public static function mspListName(string $prefix, string $itemGroup): string
    {
        return "{$prefix} ".self::category($itemGroup).' MSP';
    }

    public static function isUltrasound(string $itemGroup): bool
    {
        return str_contains(strtolower($itemGroup), 'ultrasound') && self::category($itemGroup) === self::EQUIPMENT;
    }

    /**
     * The CRM's item row from SAP's, keeping what the CRM owns.
     *
     * - MSP is taken only when the MSP price list has a price above 0; otherwise the MSP
     *   already held (from the item file) stays, so below-MSP approval never silently
     *   stops while HWPL fills the lists.
     * - Items without MRP cannot be quoted: they are kept inactive.
     *
     * @param  array{code: string, name: string, part: string|null, group: string, serial: bool, sellable: bool, mrp: float|null, msp: float|null, updated: string|null}  $sap
     * @param  float|null  $currentMsp  the MSP the CRM holds now
     * @return array<string, mixed>
     */
    public static function row(array $sap, string $principalCode, ?float $currentMsp): array
    {
        $mrp = $sap['mrp'] !== null && $sap['mrp'] > 0 ? round($sap['mrp'], 2) : null;
        $msp = $sap['msp'] !== null && $sap['msp'] > 0 ? round($sap['msp'], 2) : $currentMsp;
        if ($mrp !== null && $msp !== null && $msp > $mrp) {
            $msp = null; // a list price above MRP is a data error in SAP: no MSP rather than a wrong one
        }

        return [
            'item_code' => $sap['code'],
            'name' => mb_substr($sap['name'], 0, 200),
            'part_number' => $sap['part'] !== null && trim($sap['part']) !== '' ? mb_substr(trim($sap['part']), 0, 50) : null,
            'principal_code' => $principalCode,
            'sap_item_group' => mb_substr($sap['group'], 0, 60),
            'mrp' => $mrp ?? 0,
            'msp' => $msp,
            'is_ultrasound' => self::isUltrasound($sap['group']),
            'serial_managed' => $sap['serial'],
            'active' => $sap['sellable'] && $mrp !== null,
            'source' => 'sap',
            'sap_updated_on' => $sap['updated'],
        ];
    }
}
