<?php

namespace App\Sap\Payloads;

use App\Domain\Accounts\IndianState;
use App\Models\Account;

/**
 * A lead-type business partner for an account that has no SAP code yet, created on
 * its first issued quotation or demo dispatch so that document can post
 * (docs/SPEC.md sections 6, 8.2).
 *
 * Shaped like the leads HWPL creates in SAP today:
 * - the code comes from the lead numbering series (decision D22);
 * - customer group from the account classification;
 * - bill-to and ship-to address with SAP's state code, which decides IGST or CGST + SGST;
 * - GSTIN, or UN_REGSTD_PARTY when the customer has none.
 *
 * Region and Cluster go with it (section 3.3).
 */
final class LeadBusinessPartnerPayload
{
    public const UNREGISTERED = 'UN_REGSTD_PARTY';

    /**
     * What stops the business partner being created, as plain sentences. Checked before
     * anything that needs it is queued.
     *
     * @return list<string>
     */
    public static function problems(Account $account, ?int $series): array
    {
        $out = [];
        if ($series === null) {
            $out[] = 'SAP has no numbering series for new customers yet, so this customer cannot be created in SAP. Ask the CRM Admin.';
        }
        if (! IndianState::exists($account->state)) {
            $out[] = "Set the state on {$account->name}: SAP needs it for GST.";
        } elseif ($account->gstin !== null && ! IndianState::gstinMatches($account->gstin, $account->state)) {
            $out[] = "The GSTIN of {$account->name} is not from ".IndianState::name($account->state).'. Correct the state or the GSTIN.';
        }

        return $out;
    }

    /**
     * @param  array<string, int>  $groups  account classification => SAP customer group
     * @return array<string, mixed>
     */
    public static function from(Account $account, int $series, array $groups): array
    {
        $account->loadMissing('cluster.region');
        $address = fn (string $name, string $type) => array_filter([
            'AddressName' => $name,
            'AddressType' => $type,
            'Street' => mb_substr($account->address, 0, 100),
            'Block' => $account->area,
            'City' => $account->city,
            'ZipCode' => $account->pin,
            'State' => $account->state,
            'Country' => 'IN',
            'GSTIN' => $account->gstin ?? self::UNREGISTERED,
            'GstType' => 'gstRegularTDSISD',
        ], fn ($v) => $v !== null && $v !== '');

        return array_filter([
            'Series' => $series,
            'CardName' => mb_substr($account->name, 0, 100),
            'CardType' => 'cLid',
            'GroupCode' => $groups[$account->classification] ?? null,
            'Phone1' => $account->phone,
            'EmailAddress' => $account->email,
            'Website' => $account->website,
            'U_REGION' => $account->cluster->region->name,
            'U_CLUSTER' => $account->cluster->name,
            'BPAddresses' => [$address('Bill to', 'bo_BillTo'), $address('Ship to', 'bo_ShipTo')],
        ], fn ($v) => $v !== null && $v !== '');
    }
}
