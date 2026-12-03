<?php

namespace App\Domain\Orders;

use App\Domain\Accounts\Ageing;

/**
 * From customer PO to sales order (docs/SPEC.md section 13). Pure.
 *
 * An order request goes:
 *   CUSTOMER_PENDING  the business partner is not a customer yet: Finance approves its creation request
 *   CREDIT_HOLD       an invoice is overdue too long: Finance releases or rejects
 *   QUEUED            the sales order is on its way to SAP, copied from the Proforma Invoice
 *   ORDERED           SAP returned the sales order number
 *   REJECTED          Finance refused it
 */
final class OrderRules
{
    public const CUSTOMER_PENDING = 'CUSTOMER_PENDING';

    public const CREDIT_HOLD = 'CREDIT_HOLD';

    public const QUEUED = 'QUEUED';

    public const ORDERED = 'ORDERED';

    public const REJECTED = 'REJECTED';

    /**
     * The customer's PO must match the approved Proforma Invoice within the tolerance (section 13, step 1).
     */
    public static function poProblem(float $poValue, float $piValue, float $tolerancePercent): ?string
    {
        if ($piValue <= 0) {
            return 'The Proforma Invoice has no value.';
        }
        $diff = abs($poValue - $piValue) / $piValue * 100;

        return $diff > $tolerancePercent
            ? sprintf('The PO value differs from the Proforma Invoice by %.1f%%; at most %s%% is allowed. Revise the PI, or ask the customer to correct the PO.', $diff, rtrim(rtrim(number_format($tolerancePercent, 2), '0'), '.'))
            : null;
    }

    /**
     * Invoices overdue longer than the limit put the order on credit hold (section 13, step 3).
     * HWPL keeps no credit limits in SAP, so overdue receivables are what count [decision D25].
     *
     * @param  list<array{docNum: int, due: string, balance: float}>  $openInvoices
     * @return list<array{docNum: int, days: int, balance: float}>
     */
    public static function overdue(array $openInvoices, string $today, int $days): array
    {
        $out = [];
        foreach ($openInvoices as $i) {
            $late = Ageing::daysOverdue($i['due'], $today);
            if ($late > $days && $i['balance'] > 0) {
                $out[] = ['docNum' => $i['docNum'], 'days' => $late, 'balance' => $i['balance']];
            }
        }

        return $out;
    }

    /**
     * Where an order request stands, from what is known now.
     */
    public static function next(bool $isCustomer, bool $creditOverdue, bool $holdReleased): string
    {
        return match (true) {
            ! $isCustomer => self::CUSTOMER_PENDING,
            $creditOverdue && ! $holdReleased => self::CREDIT_HOLD,
            default => self::QUEUED,
        };
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::CUSTOMER_PENDING => 'Waiting for customer creation',
            self::CREDIT_HOLD => 'On credit hold',
            self::QUEUED => 'Not yet posted',
            self::ORDERED => 'Ordered',
            self::REJECTED => 'Rejected',
            default => $status,
        };
    }
}
