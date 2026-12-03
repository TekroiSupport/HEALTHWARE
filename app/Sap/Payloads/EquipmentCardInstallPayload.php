<?php

namespace App\Sap\Payloads;

use App\Models\Installation;

/**
 * An installation as an update of the unit's SAP equipment card (OINS), which SAP created
 * on delivery (docs/SPEC.md section 12).
 *
 * - U_INSTAL = Y: HWPL's own "installed" field (Y/N), so far never set.
 * - U_INSTREPORT: the installation report's number and date.
 * - InstallLocation: where it was installed.
 * - DirectCustomerCode: the end user, when the unit went through a dealer and the end user is
 *   a SAP business partner. SAP fills it with the buyer itself; for a dealer sale that is the dealer.
 *
 * Sent as a PATCH: the queue adds no U_CRMUUID to updates.
 */
final class EquipmentCardInstallPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function from(Installation $i, ?string $endUserCode): array
    {
        return array_filter([
            'U_INSTAL' => 'Y',
            'U_INSTREPORT' => mb_substr("{$i->reference()} · installed {$i->installed_on->format('d.m.Y')}", 0, 254),
            'InstallLocation' => mb_substr($i->location, 0, 254),
            'DirectCustomerCode' => $endUserCode,
        ], fn ($v) => $v !== null);
    }
}
