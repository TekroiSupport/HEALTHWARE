<?php

namespace App\Domain\Lookups;

/**
 * The dropdown lists of docs/SPEC.md section 4.4, with the values the spec and
 * HWPL's requirements define. Lists without values here are filled by Admin.
 *
 * Codes are stable and used in code and reports; Admin may rename labels.
 * Choosing "OTHER" in any list makes Remarks mandatory.
 */
enum LookupList: string
{
    case LeadSource = 'lead_source';
    case ProductCategory = 'product_category';
    case Specialty = 'specialty';
    case LeadStatus = 'lead_status';
    case QualificationStatus = 'qualification_status';
    case ColdCallReason = 'cold_call_reason';
    case CallOutcome = 'call_outcome';
    case NextAction = 'next_action';
    case CommunicationType = 'communication_type';
    case ClosureReason = 'closure_reason';
    case AccountClassification = 'account_classification';
    case LossReason = 'loss_reason';
    case Competitor = 'competitor';
    case RoboticCompetitor = 'robotic_competitor';
    case CityType = 'city_type';
    case DoiCurve = 'doi_curve';
    case RatingLmh = 'rating_lmh';
    case ForecastStatus = 'forecast_status';
    case ActivityType = 'activity_type';
    case EventType = 'event_type';
    case EquipmentStatus = 'equipment_status';
    case QuoteCategory = 'quote_category';
    case AccountTag = 'account_tag';
    case KolLevel = 'kol_level';
    case ConsentSource = 'consent_source';
    case ContactRole = 'contact_role';
    case PcpndtDocument = 'pcpndt_document';
    case DemoFeedbackQuestion = 'demo_feedback_question';
    case ToumaiSurveyItem = 'toumai_survey_item';
    case UnplannedVisitReason = 'unplanned_visit_reason';
    case VisitPurpose = 'visit_purpose';
    case LibraryType = 'library_type';
    case Language = 'language';
    case Procedure = 'procedure';
    case EquipmentCategory = 'equipment_category';
    case TenderPortal = 'tender_portal';
    case ClinicalPurpose = 'clinical_purpose';

    public const OTHER = 'OTHER';

    /**
     * Lists whose values the CRM's own rules are written against (stages, categories, the
     * Library's types): Admin renames their labels but adds or retires nothing.
     */
    public function fixed(): bool
    {
        return in_array($this, [self::LeadStatus, self::QualificationStatus, self::QuoteCategory, self::ForecastStatus, self::LibraryType], true);
    }

    /**
     * Values the code relies on in an otherwise open list: they cannot be retired.
     *
     * @return list<string>
     */
    public function lockedCodes(): array
    {
        return match ($this) {
            self::ActivityType => ['CALL', 'SITE_VISIT', 'DEMO', 'FOLLOW_UP'],
            self::NextAction => ['NONE', 'CALL', 'VISIT', 'DEMO'],
            self::LeadSource => ['DEALER'],
            self::ClinicalPurpose => ['POST_INSTALL'],
            default => $this->fixed() ? array_keys($this->defaults()) : [],
        };
    }

    /** The list's name on the Admin screen: "Activity type", "Tender portal". */
    public function title(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    /**
     * Starting values as [code => label]. Empty for lists HWPL has not defined yet.
     *
     * @return array<string, string>
     */
    public function defaults(): array
    {
        return match ($this) {
            self::LeadSource => [
                'CONFERENCE' => 'Conference', 'WORKSHOP' => 'Workshop', 'EXHIBITION' => 'Exhibition',
                'CAMPAIGN' => 'Campaign', 'REFERRAL' => 'Referral', 'WEBSITE' => 'Website enquiry',
                'SALES_FOLLOW_UP' => 'Sales follow-up', 'SERVICE' => 'From Service', 'DEALER' => 'Dealer',
                self::OTHER => 'Other',
            ],
            self::LeadStatus => [
                'NEW' => 'New', 'ASSIGNED' => 'Assigned', 'CONTACTED' => 'Contacted', 'PROFILED' => 'Profiled',
                'QUALIFIED' => 'Qualified', 'COLD_CALL' => 'Cold call', 'CONVERTED' => 'Converted', 'CLOSED' => 'Closed',
            ],
            self::QualificationStatus => ['QUALIFIED' => 'Qualified / Opportunity', 'COLD_CALL' => 'Cold call'],
            self::CommunicationType => [
                'CALL' => 'Phone call', 'VISIT' => 'Visit', 'WHATSAPP' => 'WhatsApp', 'EMAIL' => 'Email',
                'VIDEO' => 'Video call', self::OTHER => 'Other',
            ],
            self::AccountClassification => [
                'INDIVIDUAL' => 'Individual', 'CORPORATE' => 'Corporate', 'GOVERNMENT' => 'Government',
                'TRUST' => 'Trust', 'MEDICAL_COLLEGE' => 'Medical College',
            ],
            self::LossReason => [
                'COMPETITOR' => 'Lost to Competitor', 'BUDGET' => 'Budget Constraint',
                'REQUIREMENT_CANCELLED' => 'Requirement Cancelled', 'DEFERRED' => 'Customer Deferred Purchase',
                'TECHNICAL' => 'Technical Requirement Not Met', 'PRICING' => 'Pricing Issue',
                'UNAVAILABLE' => 'Product Unavailability', 'PROCUREMENT' => 'Procurement Decision',
                self::OTHER => 'Other',
            ],
            self::RoboticCompetitor => [
                'MEDBOT' => 'Medbot', 'DV' => 'DV', 'CMR' => 'CMR', 'SSI' => 'SSI', 'EDGE' => 'Edge', 'KANGDUO' => 'Kangduo',
            ],
            self::CityType => ['T1' => 'T1 · Tier 1', 'T2' => 'T2 · Tier 2', 'T3' => 'T3 · Tier 3'],
            self::DoiCurve => [ // decision D10
                'INNOVATOR' => 'Innovator', 'EARLY_ADOPTER' => 'Early adopter', 'EARLY_MAJORITY' => 'Early majority',
                'LATE_MAJORITY' => 'Late majority', 'LAGGARD' => 'Laggard',
            ],
            self::RatingLmh => ['LOW' => 'Low', 'MEDIUM' => 'Medium', 'HIGH' => 'High'],
            self::ForecastStatus => [
                'EXPECTED' => 'Expected to order', 'LIKELY' => 'Likely to order', 'NOT_EXPECTED' => 'Not expected',
                'DEFERRED' => 'Deferred', 'CANCELLED' => 'Cancelled',
            ],
            self::ActivityType => [
                'APPOINTMENT' => 'Appointment', 'CALL' => 'Call', 'MEETING' => 'Meeting', 'FOLLOW_UP' => 'Follow-up',
                'DEMO' => 'Demo', 'SITE_VISIT' => 'Site visit', self::OTHER => 'Other',
            ],
            self::EventType => [
                'CONFERENCE' => 'Conference', 'WORKSHOP' => 'Workshop', 'CME' => 'CME', 'EXHIBITION' => 'Exhibition',
                'ROADSHOW' => 'Roadshow', 'CAMPAIGN' => 'Campaign', self::OTHER => 'Other',
            ],
            self::QuoteCategory => [
                'BQ' => 'Budgetary Quote', 'DQ' => 'Discounted Quote', 'PI' => 'Proforma Invoice',
            ],
            self::NextAction => [
                'CALL' => 'Call', 'VISIT' => 'Visit', 'SEND_BROCHURE' => 'Send brochure', 'DEMO' => 'Demo',
                'QUOTE' => 'Send quotation', 'NONE' => 'None', self::OTHER => 'Other',
            ],
            self::Specialty => [ // from the accepted prototype's Universe filter (decision D17)
                'UROLOGY' => 'Urology', 'NEPHROLOGY' => 'Nephrology', 'GENERAL_LAP' => 'General & laparoscopic surgery',
                'HPB' => 'Surgical gastroenterology / HPB', 'MED_GASTRO' => 'Medical gastroenterology', 'OBGYN' => 'Obstetrics & gynaecology',
                'SURG_ONC' => 'Surgical oncology', 'ENT' => 'ENT', 'ORTHO' => 'Orthopaedics', 'NEURO' => 'Neurosurgery',
                'CTVS' => 'CTVS', 'RADIOLOGY' => 'Radiology & interventional radiology', 'ANAESTHESIA' => 'Anaesthesia',
                'PAED_SURGERY' => 'Paediatric surgery', 'EMERGENCY' => 'Emergency', self::OTHER => 'Other clinical',
            ],
            self::AccountTag => ['KEY' => 'Key account', 'TENDER' => 'Tender', 'CONSUMABLES' => 'Consumables'],
            self::KolLevel => ['NATIONAL' => 'KOL · National', 'REGIONAL' => 'KOL · Regional'],
            self::ConsentSource => [
                'WRITTEN' => 'Signed form', 'WHATSAPP_OPT_IN' => 'Opt-in message on WhatsApp', 'EMAIL_REPLY' => 'Reply by email',
                'VERBAL' => 'Told the Sales Exec in person', 'WITHDRAWN_BY_DOCTOR' => 'Doctor asked to stop', self::OTHER => 'Other',
            ],
            self::ProductCategory => [ // product interest as in the accepted prototype; Admin adds the rest
                'BK_ULTRASOUND' => 'BK ultrasound', 'DORNIER_DELTA' => 'Dornier Delta III Pro', 'DORNIER_COMPACT' => 'Dornier Compact Sigma',
                'EMS_LASERCLAST' => 'EMS Laserclast', 'EMS_LITHOCLAST' => 'EMS Lithoclast', 'EMS_LITHOCLAST_AMC' => 'EMS Lithoclast AMC',
                'RW_LOGIC_4K' => 'ENDOCAM Logic 4K', 'RW_PIEZOLITH' => 'Richard Wolf Piezolith 3000', 'TOUMAI' => 'Toumai',
                'WELLEAD' => 'Wellead consumables',
            ],
            self::ContactRole => [ // for leads who are not clinicians, as in the prototype
                'ADMINISTRATION' => 'Hospital administration', 'BIOMEDICAL' => 'Biomedical engineering',
                'PURCHASE' => 'Purchase / procurement', 'MEDICAL_SUPERINTENDENT' => 'Medical superintendent',
                'FINANCE' => 'Finance', self::OTHER => 'Other',
            ],
            self::ColdCallReason => [ // proposed; HWPL to confirm
                'NO_BUDGET' => 'No budget', 'NO_REQUIREMENT' => 'No current requirement', 'HAS_EQUIPMENT' => 'Already has equipment',
                'NOT_DECISION_MAKER' => 'Not the decision maker', 'NOT_REACHABLE' => 'Could not reach', self::OTHER => 'Other',
            ],
            self::ClosureReason => [ // proposed; HWPL to confirm
                'NOT_INTERESTED' => 'Not interested', 'DUPLICATE' => 'Duplicate lead', 'INVALID_CONTACT' => 'Wrong or invalid contact',
                'BOUGHT_ELSEWHERE' => 'Bought from someone else', 'NO_RESPONSE' => 'No response after follow-ups', self::OTHER => 'Other',
            ],
            self::Competitor => [ // the competitors the accepted prototype's library names; Admin adds the rest
                'KARL_STORZ' => 'Karl Storz', 'OLYMPUS' => 'Olympus', 'LUMENIS' => 'Lumenis', 'BOSTON_SCI' => 'Boston Scientific',
                'MINDRAY' => 'Mindray', 'SIEMENS' => 'Siemens Healthineers', 'CANON' => 'Canon', 'HITACHI' => 'Hitachi / Fujifilm',
                'GE' => 'GE HealthCare', 'PHILIPS' => 'Philips', self::OTHER => 'Other',
            ],
            self::PcpndtDocument => [ // documents needed before an ultrasound unit moves (section 11.2, step 4)
                'REGISTRATION' => 'PCPNDT registration certificate', 'FORM_F' => 'Form F undertaking',
                'FORM_A' => 'Site declaration (Form A)', 'SONOLOGIST' => 'Radiologist / sonologist registration',
            ],
            self::DemoFeedbackQuestion => [ // rated 1 to 5; from the accepted prototype until Clinical Apps decide (decision D11)
                'IMAGE_QUALITY' => 'Image quality', 'EASE_OF_USE' => 'Ease of use', 'GUIDANCE' => 'Needle guidance / handling',
                'WORKFLOW' => 'Workflow fit in OT', 'TEAM_INTEREST' => 'Clinical team interest', 'PURCHASE_LIKELIHOOD' => 'Likelihood to purchase',
            ],
            self::CallOutcome => [ // proposed; HWPL to confirm (decision D21)
                'INTERESTED' => 'Interested', 'NEEDS_INFO' => 'Wants more information', 'DEMO_REQUESTED' => 'Asked for a demo',
                'QUOTE_REQUESTED' => 'Asked for a quotation', 'NOT_INTERESTED' => 'Not interested', 'NO_RESPONSE' => 'No response',
                'CALL_BACK' => 'Asked to call back', self::OTHER => 'Other',
            ],
            self::EquipmentStatus => [],
            self::ToumaiSurveyItem => [ // R1 site survey of a Toumai site; Clinical Apps refine the list
                'OT_SPACE' => 'OT size and layout', 'POWER' => 'Power and UPS', 'NETWORK' => 'Network', 'CSSD' => 'Sterilisation (CSSD)',
                'STORAGE' => 'Instrument storage', 'ACCESS' => 'Access route for delivery',
            ],
            self::UnplannedVisitReason => [ // a visit outside the approved week plan, as in the prototype
                'CUSTOMER_CALLED' => 'Customer called', 'NEARBY' => 'Nearby', 'SERVICE_LEAD' => 'Service lead',
                'MANAGER_ASKED' => 'Manager asked', self::OTHER => 'Other',
            ],
            self::LibraryType => [ // codes fixed by LibraryAccess (who sees what); labels as in the prototype
                'BROCHURE' => 'Brochure', 'SPEC_SHEET' => 'Spec sheet', 'CLINICAL_PAPER' => 'Clinical paper', 'COMPETITOR_SHEET' => 'Competitor sheet',
                'DEMO_VIDEO' => 'Demo video', 'PRICE_LIST' => 'Price list', 'TRAINING' => 'Training', 'TENDER_TEMPLATE' => 'Tender template',
                'DEALER_PRICE_LIST' => 'Dealer price list',
            ],
            self::Procedure => [ // procedures counted per month on a hospital's profile (section 23.2); HWPL to refine
                'PCNL' => 'PCNL', 'URS' => 'URS', 'RIRS' => 'RIRS', 'ESWL' => 'ESWL', 'TURP' => 'TURP', 'HOLEP' => 'HoLEP',
                'LIVER_RESECTION' => 'Liver resection', 'PANCREAS_RESECTION' => 'Pancreas resection', 'LAP_CHOLE' => 'Lap cholecystectomy',
                'ERCP' => 'ERCP', 'PROSTATE_BIOPSY' => 'Prostate biopsy', self::OTHER => 'Other',
            ],
            self::EquipmentCategory => [ // installed equipment that fit rules look at (section 23.2); HWPL to refine
                'IOUS' => 'Intra-operative ultrasound', 'ULTRASOUND' => 'Ultrasound (other)', 'LITHOTRIPTER' => 'Lithotripter (ESWL)',
                'INTRACORPOREAL_LITHO' => 'Intracorporeal lithotripter', 'LASER' => 'Surgical laser', 'ENDOSCOPY_TOWER' => 'Endoscopy tower',
                'URETEROSCOPE' => 'Ureteroscope', 'SURGICAL_ROBOT' => 'Surgical robot', self::OTHER => 'Other',
            ],
            self::ClinicalPurpose => [ // a Clinical Apps engineer's visit, as in the prototype; POST_INSTALL counts on the desk
                'DEMO_SUPPORT' => 'Demo support', 'INSTALL_TRAINING' => 'Installation & training', 'POST_INSTALL' => 'Post-installation visit',
                'APPLICATION_SUPPORT' => 'Application support', 'WORKSHOP' => 'Workshop / CME', 'CASE_SUPPORT' => 'Case support (Toumai)', self::OTHER => 'Other',
            ],
            self::TenderPortal => [ // prototype: GeM, CPPP, State; the state portals HWPL bids on, to refine
                'GEM' => 'GeM', 'CPPP' => 'CPPP (eProcure)', 'STATE' => 'State portal', 'TSMSIDC' => 'Telangana TSMSIDC',
                'APMSIDC' => 'Andhra Pradesh APMSIDC', 'TNMSC' => 'Tamil Nadu TNMSC', 'KMSCL' => 'Kerala KMSCL', 'HSCC' => 'HSCC / AIIMS',
                self::OTHER => 'Other',
            ],
            self::Language => [
                'EN' => 'English', 'HI' => 'Hindi', 'TE' => 'Telugu', 'TA' => 'Tamil', 'KN' => 'Kannada', 'ML' => 'Malayalam',
                'MR' => 'Marathi', 'BN' => 'Bengali', 'GU' => 'Gujarati',
            ],
            self::VisitPurpose => [ // the week plan's purposes, as in the prototype
                'FOLLOW_UP' => 'Follow-up', 'PROSPECTING' => 'Prospecting', 'TENDER_PRE_BID' => 'Tender pre-bid',
                'CONSUMABLES' => 'Consumables', 'DEMO' => 'Demo', self::OTHER => 'Other',
            ],
        };
    }

    /**
     * Whether choosing this code makes Remarks mandatory.
     */
    public static function remarksRequired(string $code): bool
    {
        return $code === self::OTHER;
    }
}
