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

    // SAP business partners and quotations (checked in HWPL's SAP, December 2026).
    // Healthware's own GST state: same state means CGST + SGST, else IGST.
    'company_state' => env('CRM_COMPANY_STATE', 'TS'),

    // Numbering series for new lead business partners. HWPL types lead codes by hand today;
    // the SAP consultant creates an "L" series and its number goes here (decision D22).
    'sap_lead_series' => ((int) env('CRM_SAP_LEAD_SERIES', 0)) ?: null,   // 0 or unset: not set up yet

    // Account classification => SAP customer group.
    'sap_customer_groups' => [
        'INDIVIDUAL' => 107, 'CORPORATE' => 103, 'GOVERNMENT' => 106, 'TRUST' => 110, 'MEDICAL_COLLEGE' => 108,
    ],

    // The SAP price list that holds MRP for every principal (by name, as SAP shows it).
    'sap_mrp_price_list' => env('CRM_SAP_MRP_PRICE_LIST', 'GI Equipment MRP'),

    // Warehouses whose free stock counts against the principal order forecast (sales stock only:
    // not demo, buy-back, FOC, defective or scrap). Checked in HWPL's SAP.
    'stock_warehouses' => array_values(array_filter(array_map('trim', explode(',', (string) env('CRM_STOCK_WAREHOUSES', 'STK-WH,HO - HYD'))))),

    // Warehouse on quotation lines: STK-WH is what most of HWPL's quotations use.
    'quote_warehouse' => env('CRM_QUOTE_WAREHOUSE', 'STK-WH'),

    'po_pi_tolerance_percent' => (float) env('CRM_PO_PI_TOLERANCE_PERCENT', 1),

    // Credit check before a sales order (section 13, step 3, decision D25): HWPL keeps no credit
    // limits in SAP, so an invoice overdue longer than this puts the order on Finance hold.
    // HWPL's SAP customer group of dealers ("Dealer"): the dealers a dealer order can be for (section 12).
    'sap_dealer_group' => (int) env('CRM_SAP_DEALER_GROUP', 104),

    // SAP price lists that hold dealer prices [decision D27]. A dealer on any other list (most are on
    // "GI Equipment Buying Price", HWPL's own buying price) sees no prices until HWPL sets one.
    'dealer_price_lists' => array_values(array_filter(array_map('trim', explode(',', (string) env('CRM_DEALER_PRICE_LISTS', 'RW Dealer PL'))))),

    // Healthware responds to a dealer's service request within this many hours (prototype: 72 h).
    'service_response_hours' => (int) env('CRM_SERVICE_RESPONSE_HOURS', 72),

    // Robotic systems: the advance needed with the PO before C5 Close (section 7.4, 13).
    'robotic_advance_percent' => (float) env('CRM_ROBOTIC_ADVANCE_PERCENT', 10),

    'credit_hold_overdue_days' => (int) env('CRM_CREDIT_HOLD_OVERDUE_DAYS', 90),

    // Travel (section 14, decision D12): the amount per km of check-in distance. Unset: R23 shows km only.
    // Tenders (section 23.4): above this estimated value the NSM decides go / no-go (prototype: ₹1 Cr);
    // reminders go this many days before each key date.
    'tender_nsm_above' => (float) env('CRM_TENDER_NSM_ABOVE', 10000000),
    'tender_reminder_days' => array_map('intval', explode(',', (string) env('CRM_TENDER_REMINDER_DAYS', '3,1,0'))),

    // Clinical Apps desk (section 23.7): a refresher is due this many months after a training;
    // post-installation visits are owed this many days after an installation.
    'training_refresher_months' => (int) env('CRM_TRAINING_REFRESHER_MONTHS', 12),
    // SAP item groups that are not capital equipment (their equipment cards are spares, accessories,
    // consumables or AMCs), by part of the group name; checked in HWPL's SAP, January 2027.
    'clinical_not_equipment_groups' => array_values(array_filter(array_map('trim', explode(',', (string) env('CRM_CLINICAL_NOT_EQUIPMENT_GROUPS',
        'Accessor,Accesso,Acces,Spare,Consu,AMC,Remuneration,Computers,Others,Item'))))),
    // How far back the desk looks at deliveries for post-installation visits and utilisation.
    'clinical_installed_months' => (int) env('CRM_CLINICAL_INSTALLED_MONTHS', 24),
    'post_install_visit_days' => array_map('intval', explode(',', (string) env('CRM_POST_INSTALL_VISIT_DAYS', '30,90,180'))),

    // Library (section 23.6): the largest file accepted, and how long a link shared with a doctor works.
    'library_max_mb' => (int) env('CRM_LIBRARY_MAX_MB', 50),
    'library_share_days' => (int) env('CRM_LIBRARY_SHARE_DAYS', 14),

    'travel_rate_per_km' => is_numeric(env('CRM_TRAVEL_RATE_PER_KM')) ? (float) env('CRM_TRAVEL_RATE_PER_KM') : null,

    /*
     * Implicit follow-up (docs/SPEC.md section 14): days without activity before a follow-up is
     * drafted (leads; early stages A, B, C1, C2; late stages C, D, C3, C4), days a draft may wait
     * before the owner's manager is told, and the most drafted in one night.
     */
    'follow_up_days_lead' => (int) env('CRM_FOLLOW_UP_DAYS_LEAD', 7),
    'follow_up_days_early' => (int) env('CRM_FOLLOW_UP_DAYS_EARLY', 14),
    'follow_up_days_late' => (int) env('CRM_FOLLOW_UP_DAYS_LATE', 7),
    'follow_up_escalate_days' => (int) env('CRM_FOLLOW_UP_ESCALATE_DAYS', 2),
    'follow_up_max_per_run' => (int) env('CRM_FOLLOW_UP_MAX_PER_RUN', 300),

    /* The daily digest goes out at this time each morning (docs/SPEC.md section 17). */
    'digest_time' => env('CRM_DIGEST_TIME', '07:30'),

    /*
     * Nightly reconciliation (docs/SPEC.md section 6): how far back postings are checked against
     * SAP, and how long a posting may wait in the queue before it is listed.
     */
    'reconcile_days' => (int) env('CRM_RECONCILE_DAYS', 35),
    'reconcile_stuck_minutes' => (int) env('CRM_RECONCILE_STUCK_MINUTES', 60),
];
