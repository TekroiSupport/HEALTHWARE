<?php

namespace App\Domain\Quotations;

/**
 * Quotation categories in order: Budgetary → Discounted 1, 2… → Proforma Invoice
 * (docs/SPEC.md section 9.1). The category drives forecasting (section 10).
 */
enum QuoteCategory: string
{
    case Budgetary = 'BQ';
    case Discounted = 'DQ';
    case ProformaInvoice = 'PI';

    public function label(?int $sequence = null): string
    {
        return match ($this) {
            self::Budgetary => 'Budgetary Quote',
            self::Discounted => 'Discounted Quote'.($sequence ? " {$sequence}" : ''),
            self::ProformaInvoice => 'Proforma Invoice',
        };
    }

    /**
     * Categories a new version may take, given what the opportunity already has.
     * A Proforma Invoice needs an approved Discounted quote before it.
     *
     * @return list<self>
     */
    public static function allowedNext(bool $hasApprovedDiscounted): array
    {
        return $hasApprovedDiscounted
            ? [self::Budgetary, self::Discounted, self::ProformaInvoice]
            : [self::Budgetary, self::Discounted];
    }
}
