<?php

/*
 * Business settings (docs/SPEC.md section 18). Defaults are the spec's until HWPL decides.
 */
return [
    // How far below MSP (percent of MSP) the RM may approve alone before the NSM is needed (decision D4).
    'rm_msp_limit_percent' => (float) env('CRM_RM_MSP_LIMIT_PERCENT', 5),

    // Days a quotation version stays valid after it is issued.
    'quote_valid_days' => (int) env('CRM_QUOTE_VALID_DAYS', 30),

    'demo_ultrasound_lead_days' => (int) env('CRM_DEMO_ULTRASOUND_LEAD_DAYS', 3),
    'demo_cooling_days' => (int) env('CRM_DEMO_COOLING_DAYS', 7),
    // Demo units go out by inventory transfer to this warehouse ("Demo Stock Warehouse - Customer Place")
    // and come back from it, as HWPL does today (checked in SAP, December 2026).
    'demo_site_warehouse' => env('CRM_DEMO_SITE_WAREHOUSE', 'DEMO-CUS'),

    // The business partner a demo return is posted against: Healthware's branch for the unit's
    // demo warehouse, as on HWPL's own return transfers. "WAREHOUSE:CARDCODE,..."
    'demo_return_partners' => collect(explode(',', (string) env('CRM_DEMO_RETURN_PARTNERS',
        'DEMO-HYD:C00963,DEMO-BAN:C00964,DEMO-CHE:C00965,DEMO-DEL:C00962,DEMO-KOL:C00966,DEMO-MUM:C00967,DEMO-AHM:C02505,DEMO-COC:C03330')))
        ->filter(fn ($pair) => str_contains($pair, ':'))
        ->mapWithKeys(fn ($pair) => [trim(explode(':', $pair, 2)[0]) => trim(explode(':', $pair, 2)[1])])
        ->all(),

    'po_pi_tolerance_percent' => (float) env('CRM_PO_PI_TOLERANCE_PERCENT', 1),
];
