<?php

namespace App\Sap\Payloads;

use App\Models\Account;

/**
 * A lead-type business partner for an account that has no SAP code yet, created on
 * its first issued quotation so the quotation can post (docs/SPEC.md section 8.2).
 * Region and Cluster go with it (section 3.3).
 */
final class LeadBusinessPartnerPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function from(Account $account): array
    {
        $account->loadMissing('cluster.region');

        return array_filter([
            'CardName' => mb_substr($account->name, 0, 100),
            'CardType' => 'cLid',
            'Phone1' => $account->phone,
            'EmailAddress' => $account->email,
            'Website' => $account->website,
            'U_REGION' => $account->cluster->region->name,
            'U_CLUSTER' => $account->cluster->name,
            'BPAddresses' => [array_filter([
                'AddressName' => 'Bill to',
                'AddressType' => 'bo_BillTo',
                'Street' => mb_substr($account->address, 0, 100),
                'Block' => $account->area,
                'City' => $account->city,
                'ZipCode' => $account->pin,
                'Country' => 'IN',
            ], fn ($v) => $v !== null && $v !== '')],
        ], fn ($v) => $v !== null && $v !== '');
    }
}
