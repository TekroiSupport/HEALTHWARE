<?php

namespace App\Sap\Payloads;

use App\Models\CustomerRequest;

/**
 * An approved customer creation request as an update of the account's SAP business
 * partner, from lead to customer (docs/SPEC.md section 8.2, step 4).
 *
 * HWPL converts leads in place: the L-code stays (customers with L-codes exist in SAP).
 * - payment terms from SAP's own list;
 * - bill-to and ship-to with the GSTIN (or UN_REGSTD_PARTY) and SAP's state code, written
 *   over the partner's default addresses as SAP names them, so no stray address is added;
 * - the PAN in the fiscal tax ID row with no address, where HWPL keeps it (CRD7.TaxId0).
 *
 * Sent as a PATCH: the queue adds no U_CRMUUID to updates.
 */
final class CustomerConversionPayload
{
    /**
     * @param  array{bill: string|null, ship: string|null}  $addressNames  the partner's default address names in SAP
     * @return array<string, mixed>
     */
    public static function from(CustomerRequest $r, array $addressNames): array
    {
        $address = fn (string $name, string $type, string $street, string $city, string $pin, string $state) => [
            'AddressName' => $name,
            'AddressType' => $type,
            'Street' => mb_substr($street, 0, 100),
            'City' => mb_substr($city, 0, 100),
            'ZipCode' => $pin,
            'State' => $state,
            'Country' => 'IN',
            'GSTIN' => $r->gstin ?? LeadBusinessPartnerPayload::UNREGISTERED,
            'GstType' => 'gstRegularTDSISD',
        ];

        return [
            'CardType' => 'cCustomer',
            'PayTermsGrpCode' => $r->pay_terms_code,
            'BPAddresses' => [
                $address($addressNames['bill'] ?? 'Bill to', 'bo_BillTo', $r->bill_street, $r->bill_city, $r->bill_pin, $r->bill_state),
                $address($addressNames['ship'] ?? 'Ship to', 'bo_ShipTo', $r->ship_street, $r->ship_city, $r->ship_pin, $r->ship_state),
            ],
            'BPFiscalTaxIDCollection' => [
                ['Address' => '', 'AddrType' => 'bo_ShipTo', 'TaxId0' => $r->pan],
            ],
        ];
    }
}
