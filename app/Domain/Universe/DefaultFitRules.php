<?php

namespace App\Domain\Universe;

/**
 * Suggested fit rules per principal, for Admin to start from (docs/SPEC.md section 23.2).
 * BK's is the accepted prototype's rule; the departments that fit each principal are the
 * prototype's specialty list (decision D17). The others follow the same shape and are for
 * HWPL's product heads to adjust.
 *
 * Pure.
 */
final class DefaultFitRules
{
    /** Specialties whose departments fit each principal (prototype SPECIALTIES[].fit). */
    public const DEPARTMENTS = [
        'BK' => ['UROLOGY', 'GENERAL_LAP', 'HPB', 'SURG_ONC', 'NEURO', 'CTVS', 'RADIOLOGY', 'ANAESTHESIA', 'EMERGENCY'],
        'DORNIER' => ['UROLOGY', 'NEPHROLOGY'],
        'EMS' => ['UROLOGY', 'NEPHROLOGY', 'MED_GASTRO'],
        'WELLEAD' => ['UROLOGY'],
        'RW' => ['UROLOGY', 'GENERAL_LAP', 'HPB', 'MED_GASTRO', 'OBGYN', 'ENT', 'ORTHO', 'NEURO', 'PAED_SURGERY'],
        'MICROPORT' => ['UROLOGY', 'GENERAL_LAP', 'HPB', 'OBGYN', 'SURG_ONC', 'CTVS'],
    ];

    /**
     * @return array{factors: list<array<string, mixed>>, prospect_at: int, watch_at: int}|null
     */
    public static function for(string $principalCode, string $principalName): ?array
    {
        $departments = self::DEPARTMENTS[$principalCode] ?? null;
        if ($departments === null) {
            return null;
        }
        $dept = ['kind' => 'DEPARTMENT', 'label' => "Department with {$principalName} product fit", 'weight' => 30, 'params' => ['specialties' => $departments]];
        $ots = ['kind' => 'OTS', 'label' => 'OT count ≥ 3', 'weight' => 15, 'params' => ['min' => 3]];
        $kol = ['kind' => 'KOL', 'label' => 'KOL on staff', 'weight' => 15, 'params' => []];

        $factors = match ($principalCode) {
            'BK' => [$dept, ['kind' => 'PROCEDURES', 'label' => 'Liver / pancreas resections ≥ 20 / mo', 'weight' => 25, 'params' => ['procedures' => ['LIVER_RESECTION', 'PANCREAS_RESECTION'], 'min' => 20]],
                $ots, $kol, ['kind' => 'NO_INSTALL', 'label' => 'No IOUS installed', 'weight' => 15, 'params' => ['category' => 'IOUS']]],
            'DORNIER' => [$dept, ['kind' => 'PROCEDURES', 'label' => 'Stone procedures ≥ 50 / mo', 'weight' => 25, 'params' => ['procedures' => ['PCNL', 'URS', 'RIRS', 'ESWL'], 'min' => 50]],
                $ots, $kol, ['kind' => 'NO_COMPETITOR', 'label' => 'No competitor lithotripter', 'weight' => 15, 'params' => ['category' => 'LITHOTRIPTER']]],
            'EMS' => [$dept, ['kind' => 'PROCEDURES', 'label' => 'PCNL ≥ 50 / mo', 'weight' => 25, 'params' => ['procedures' => ['PCNL'], 'min' => 50]],
                $ots, $kol, ['kind' => 'NO_COMPETITOR', 'label' => 'No competitor intracorporeal lithotripter', 'weight' => 15, 'params' => ['category' => 'INTRACORPOREAL_LITHO']]],
            'WELLEAD' => [$dept, ['kind' => 'PROCEDURES', 'label' => 'URS / RIRS ≥ 30 / mo', 'weight' => 40, 'params' => ['procedures' => ['URS', 'RIRS'], 'min' => 30]],
                $ots, $kol],
            'RW' => [$dept, ['kind' => 'PROCEDURES', 'label' => 'Endoscopic procedures ≥ 40 / mo', 'weight' => 25, 'params' => ['procedures' => ['URS', 'RIRS', 'TURP', 'LAP_CHOLE', 'ERCP'], 'min' => 40]],
                $ots, $kol, ['kind' => 'NO_COMPETITOR', 'label' => 'No competitor endoscopy tower', 'weight' => 15, 'params' => ['category' => 'ENDOSCOPY_TOWER']]],
            'MICROPORT' => [$dept, ['kind' => 'BEDS', 'label' => '300 beds or more', 'weight' => 25, 'params' => ['min' => 300]],
                ['kind' => 'OTS', 'label' => 'OT count ≥ 6', 'weight' => 15, 'params' => ['min' => 6]], $kol,
                ['kind' => 'NO_INSTALL', 'label' => 'No surgical robot installed', 'weight' => 15, 'params' => ['category' => 'SURGICAL_ROBOT']]],
        };

        return ['factors' => $factors, 'prospect_at' => 60, 'watch_at' => 40];
    }
}
