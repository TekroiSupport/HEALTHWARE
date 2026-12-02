<?php

namespace App\Domain\Identity;

/**
 * The roles of docs/SPEC.md section 3.1.
 *
 * A user has one primary role. Approver roles (for example an RM who is also
 * the Demo Approver) add permissions but never widen data scope.
 */
enum Role: string
{
    case Exec = 'EXEC';
    case Rm = 'RM';
    case Nsm = 'NSM';
    case Support = 'SUPPORT';
    case Marketing = 'MKT';
    case DemoApprover = 'DEMOAPP';
    case ClinicalApps = 'CAE';
    case Warehouse = 'WH';
    case Regulatory = 'REG';
    case Finance = 'FIN';
    case Purchase = 'PURCH';
    case Dealer = 'DEALER';
    case Admin = 'ADMIN';

    public function label(): string
    {
        return match ($this) {
            self::Exec => 'Sales Exec',
            self::Rm => 'Regional Manager',
            self::Nsm => 'National Sales Manager',
            self::Support => 'Sales Support',
            self::Marketing => 'Marketing',
            self::DemoApprover => 'Demo Approver',
            self::ClinicalApps => 'Clinical Apps',
            self::Warehouse => 'Logistics & Warehouse',
            self::Regulatory => 'Regulatory (PCPNDT)',
            self::Finance => 'Finance',
            self::Purchase => 'Purchase',
            self::Dealer => 'Dealer',
            self::Admin => 'CRM Admin',
        };
    }

    /**
     * Data scope level of section 3.2.
     */
    public function scope(): Scope
    {
        return match ($this) {
            self::Exec, self::ClinicalApps => Scope::Own,
            self::Rm => Scope::Team,
            self::Dealer => Scope::Dealer,
            self::Nsm, self::Support, self::Finance, self::Purchase, self::Admin,
            self::Marketing, self::DemoApprover, self::Warehouse, self::Regulatory => Scope::National,
        };
    }

    /**
     * Gross margin and item cost are shown to the NSM only (section 3.2, decision D5).
     */
    public function seesMargin(): bool
    {
        return $this === self::Nsm;
    }

    /**
     * MSP is shown on screen to Sales Exec and above (section 3.2, decision D3).
     * It is never printed on a quotation.
     */
    public function seesMsp(): bool
    {
        return in_array($this, [self::Exec, self::Rm, self::Nsm, self::Support], true);
    }

    /**
     * The Admin role may not create or change sales records (section 3.4).
     */
    public function maySell(): bool
    {
        return $this !== self::Admin;
    }
}
