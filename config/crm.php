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
    'po_pi_tolerance_percent' => (float) env('CRM_PO_PI_TOLERANCE_PERCENT', 1),
];
