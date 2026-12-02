<?php

namespace App\Sap;

/**
 * The SAP objects the CRM may write (docs/SPEC.md section 6). Anything else is refused.
 *
 * The table and key column are fixed here, never taken from input, because they
 * are placed into SQL text (bound parameters cannot name a table).
 */
enum DocumentType: string
{
    case BusinessPartner = 'business_partner';
    case Quotation = 'quotation';
    case SalesOrder = 'sales_order';
    case DemoDelivery = 'demo_delivery';
    case DemoReturn = 'demo_return';
    case EquipmentCard = 'equipment_card';

    /** Service Layer entity set. */
    public function entity(): string
    {
        return match ($this) {
            self::BusinessPartner => 'BusinessPartners',
            self::Quotation => 'Quotations',
            self::SalesOrder => 'Orders',
            // demo units move by inventory transfer, as HWPL does in SAP today
            self::DemoDelivery, self::DemoReturn => 'StockTransfers',
            self::EquipmentCard => 'CustomerEquipmentCards',
        };
    }

    /** SAP table, for the U_CRMUUID check. */
    public function table(): string
    {
        return match ($this) {
            self::BusinessPartner => 'OCRD',
            self::Quotation => 'OQUT',
            self::SalesOrder => 'ORDR',
            self::DemoDelivery, self::DemoReturn => 'OWTR',
            self::EquipmentCard => 'OINS',
        };
    }

    /** Key column in the table, and the matching property in Service Layer responses. */
    public function keyColumn(): string
    {
        return match ($this) {
            self::BusinessPartner => 'CardCode',
            self::EquipmentCard => 'insID',
            default => 'DocEntry',
        };
    }

    public function keyProperty(): string
    {
        return match ($this) {
            self::BusinessPartner => 'CardCode',
            self::EquipmentCard => 'EquipmentCardNum',
            default => 'DocEntry',
        };
    }

    /** Whether the object has a document number (DocNum) to show. */
    public function hasDocNum(): bool
    {
        return ! in_array($this, [self::BusinessPartner, self::EquipmentCard], true);
    }

    /** What screens call it. No SAP words (CLAUDE.md rule 13). */
    public function label(): string
    {
        return match ($this) {
            self::BusinessPartner => 'Customer record',
            self::Quotation => 'Quotation',
            self::SalesOrder => 'Sales order',
            self::DemoDelivery => 'Demo dispatch',
            self::DemoReturn => 'Demo return',
            self::EquipmentCard => 'Installation record',
        };
    }
}
