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

    public const OTHER = 'OTHER';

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
            self::ProductCategory, self::ColdCallReason, self::CallOutcome,
            self::ClosureReason, self::Competitor, self::EquipmentStatus => [],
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
