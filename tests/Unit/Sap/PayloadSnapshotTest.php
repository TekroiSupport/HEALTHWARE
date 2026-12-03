<?php

namespace Tests\Unit\Sap;

use App\Domain\Quotations\QuoteCategory;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\CustomerRequest;
use App\Models\DealerOrder;
use App\Models\DealerOrderLine;
use App\Models\Demo;
use App\Models\DemoLine;
use App\Models\DemoUnit;
use App\Models\Installation;
use App\Models\Opportunity;
use App\Models\OrderRequest;
use App\Models\QuoteLine;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Sap\Payloads\CustomerConversionPayload;
use App\Sap\Payloads\DealerSalesOrderPayload;
use App\Sap\Payloads\DemoDispatchPayload;
use App\Sap\Payloads\DemoReturnPayload;
use App\Sap\Payloads\EquipmentCardInstallPayload;
use App\Sap\Payloads\LeadBusinessPartnerPayload;
use App\Sap\Payloads\SalesOrderPayload;
use App\Sap\Payloads\SalesQuotationPayload;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * One snapshot per SAP document (CLAUDE.md rule 5). A change to a payload must change
 * its snapshot in the same pull request, so the change is reviewed.
 *
 * Built from unsaved models: no database.
 */
class PayloadSnapshotTest extends TestCase
{
    private function account(?string $sapCode = null): Account
    {
        $region = new Region(['name' => 'South']);
        $cluster = new Cluster(['name' => 'Hyderabad']);
        $cluster->setRelation('region', $region);

        $account = new Account;
        $account->forceFill([
            'name' => 'Sunrise Multispeciality Hospital', 'address' => 'Road No. 1', 'area' => 'Banjara Hills',
            'city' => 'Hyderabad', 'state' => 'TS', 'pin' => '500034', 'phone' => '040 2345 6789', 'email' => 'purchase@sunrise.example',
            'website' => null, 'sap_card_code' => $sapCode, 'classification' => 'CORPORATE', 'gstin' => '36AABCS1234F1Z5',
        ]);
        $account->setRelation('cluster', $cluster);

        return $account;
    }

    private function version(): QuoteVersion
    {
        $o = new Opportunity;
        $o->forceFill(['id' => 42, 'title' => 'ENDOCAM Logic 4K tower']);

        $v = new QuoteVersion;
        $v->forceFill([
            'id' => 7, 'opportunity_id' => 42, 'quote_no' => 'QT-1042', 'version' => 2,
            'category' => QuoteCategory::Discounted, 'dq_sequence' => 1, 'remarks' => 'Includes installation',
            'issued_at' => Carbon::parse('2026-11-05 10:42:00'), 'valid_until' => Carbon::parse('2026-12-05'),
        ]);
        $v->setRelation('opportunity', $o);
        $v->setRelation('lines', collect([
            (new QuoteLine)->forceFill(['item_code' => 'RW-4K', 'quantity' => 1, 'mrp' => 100000, 'msp' => 82000, 'discount_percent' => 12, 'below_msp_percent' => 0]),
            (new QuoteLine)->forceFill(['item_code' => 'RW-LS', 'quantity' => 2, 'mrp' => 60000, 'msp' => 48000, 'discount_percent' => 22, 'below_msp_percent' => 2.5]),
            (new QuoteLine)->forceFill(['item_code' => 'RW-SVC', 'quantity' => 1, 'mrp' => 15000, 'msp' => null, 'discount_percent' => 0, 'below_msp_percent' => 0]),
        ]));

        return $v;
    }

    private function assertSnapshot(string $name, array $payload): void
    {
        $file = base_path("tests/Snapshots/{$name}.json");
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n";

        $this->assertFileExists($file, "Snapshot {$name}.json is missing. Expected:\n{$json}");
        $this->assertSame(file_get_contents($file), $json, "Payload {$name} changed. Review it and update tests/Snapshots/{$name}.json.");
    }

    public function test_lead_business_partner(): void
    {
        $this->assertSnapshot('lead_business_partner', LeadBusinessPartnerPayload::from($this->account(), 3001, ['CORPORATE' => 103]));
    }

    public function test_lead_business_partner_without_gstin_is_unregistered(): void
    {
        $a = $this->account();
        $a->forceFill(['gstin' => null, 'state' => 'KT']);
        $payload = LeadBusinessPartnerPayload::from($a, 3001, []);

        $this->assertSame(['UN_REGSTD_PARTY', 'KT'], [$payload['BPAddresses'][0]['GSTIN'], $payload['BPAddresses'][1]['State']]);
        $this->assertArrayNotHasKey('GroupCode', $payload, 'no group for an unmapped classification: SAP takes its default');
    }

    public function test_lead_business_partner_problems(): void
    {
        $a = $this->account();
        $this->assertSame([], LeadBusinessPartnerPayload::problems($a, 3001));
        $this->assertSame(['SAP has no numbering series for new customers yet, so this customer cannot be created in SAP. Ask the CRM Admin.'], LeadBusinessPartnerPayload::problems($a, null));
        $a->forceFill(['state' => 'KT']);
        $this->assertSame(['The GSTIN of Sunrise Multispeciality Hospital is not from Karnataka. Correct the state or the GSTIN.'], LeadBusinessPartnerPayload::problems($a, 3001));
        $a->forceFill(['state' => null]);
        $this->assertSame(['Set the state on Sunrise Multispeciality Hospital: SAP needs it for GST.'], LeadBusinessPartnerPayload::problems($a, 3001));
    }

    public function test_sales_quotation_for_an_account_with_a_sap_code(): void
    {
        $this->assertSnapshot('sales_quotation', SalesQuotationPayload::from($this->version(), 'C20034', 913, $this->context('TS')));
    }

    public function test_sales_quotation_waiting_for_its_business_partner(): void
    {
        $payload = SalesQuotationPayload::from($this->version(), null, null, $this->context('MH'));

        $this->assertSame('{{parent.CardCode}}', $payload['CardCode']);
        $this->assertArrayNotHasKey('U_APPROVALID', $payload);
        $this->assertArrayNotHasKey('U_APPROVALID', $payload['DocumentLines'][1], 'no approval id when there was no approval');
        $this->assertSame(['IGST5', 'IGST18', 'IGST18'], array_column($payload['DocumentLines'], 'TaxCode'), 'outside Telangana: IGST');
    }

    public function test_items_without_a_gst_rate_stop_the_quotation(): void
    {
        $this->assertSame(['RW-SVC'], SalesQuotationPayload::itemsWithoutRate($this->version(), ['RW-4K' => 5, 'RW-LS' => 18]));
        $this->assertSame([], SalesQuotationPayload::itemsWithoutRate($this->version(), $this->context('TS')['rates']));
    }

    /**
     * @return array{state: string, companyState: string, rates: array<string, int>, warehouse: string, salesPerson: int}
     */
    private function context(string $state): array
    {
        return ['state' => $state, 'companyState' => 'TS', 'rates' => ['RW-4K' => 5, 'RW-LS' => 18, 'RW-SVC' => 18], 'warehouse' => 'STK-WH', 'salesPerson' => 173];
    }

    private function demo(): Demo
    {
        // a real Richard Wolf demo unit and accessories of HWPL's demo stock
        $unit = (new DemoUnit)->forceFill(['serial' => '1101179964', 'item_code' => 'HWPL20354', 'model' => 'LOGIC 4K CAMERA CONTROLLER', 'warehouse_code' => 'DEMO-HYD']);
        $d = (new Demo)->forceFill([
            'id' => 21, 'demo_no' => 'DM-1021', 'site' => 'Sunrise, urology OT',
            'starts_on' => Carbon::parse('2026-11-11'), 'ends_on' => Carbon::parse('2026-11-13'),
            'dispatched_at' => Carbon::parse('2026-11-10 09:30:00'), 'returned_on' => Carbon::parse('2026-11-15'), 'return_condition' => 'GOOD',
        ]);
        $d->setRelation('unit', $unit);
        $d->setRelation('lines', collect([
            (new DemoLine)->forceFill(['item_code' => 'HWPL20354', 'quantity' => 1]),
            (new DemoLine)->forceFill(['item_code' => 'HWPL22670', 'quantity' => 1]),
            (new DemoLine)->forceFill(['item_code' => 'HWPL22909', 'quantity' => 10]),
        ]));

        return $d;
    }

    public function test_demo_dispatch(): void
    {
        $this->assertSnapshot('demo_dispatch', DemoDispatchPayload::from($this->demo(), 'C00320', 'DEMO-CUS'));
    }

    public function test_demo_dispatch_adds_the_unit_line_when_the_bom_does_not_list_it(): void
    {
        $d = $this->demo();
        $d->setRelation('lines', collect([(new DemoLine)->forceFill(['item_code' => 'HWPL22909', 'quantity' => 10])]));
        $payload = DemoDispatchPayload::from($d, null, 'DEMO-CUS');

        $this->assertSame(['HWPL20354', 'HWPL22909'], array_column($payload['StockTransferLines'], 'ItemCode'));
        $this->assertSame('1101179964', $payload['StockTransferLines'][0]['SerialNumbers'][0]['InternalSerialNumber']);
        $this->assertArrayNotHasKey('SerialNumbers', $payload['StockTransferLines'][1]);
        $this->assertSame('{{parent.CardCode}}', $payload['CardCode']);
    }

    public function test_demo_return(): void
    {
        $this->assertSnapshot('demo_return', DemoReturnPayload::from($this->demo(), 'C00963', 'DEMO-CUS'));
    }

    private function customerRequest(?string $gstin): CustomerRequest
    {
        return (new CustomerRequest)->forceFill([
            'gstin' => $gstin, 'pan' => 'AABCS1234F', 'pay_terms_code' => 1, 'pay_terms_name' => '100% Adv.',
            'bill_street' => 'Road No. 1, Banjara Hills', 'bill_city' => 'Hyderabad', 'bill_pin' => '500034', 'bill_state' => 'TS',
            'ship_street' => 'Plot 7, Gachibowli', 'ship_city' => 'Hyderabad', 'ship_pin' => '500032', 'ship_state' => 'TS',
        ]);
    }

    public function test_customer_conversion(): void
    {
        $this->assertSnapshot('customer_conversion', CustomerConversionPayload::from($this->customerRequest('36AABCS1234F1Z5'), ['bill' => 'Sunrise Hospital', 'ship' => 'Sunrise Hospital']));
    }

    public function test_customer_conversion_unregistered_and_without_sap_addresses(): void
    {
        $payload = CustomerConversionPayload::from($this->customerRequest(null), ['bill' => null, 'ship' => null]);

        $this->assertSame(['UN_REGSTD_PARTY', 'UN_REGSTD_PARTY'], array_column($payload['BPAddresses'], 'GSTIN'));
        $this->assertSame(['Bill to', 'Ship to'], array_column($payload['BPAddresses'], 'AddressName'));
    }

    public function test_sales_order_copied_from_the_proforma_invoice(): void
    {
        $pi = $this->version();
        $pi->forceFill(['category' => QuoteCategory::ProformaInvoice, 'version' => 3]);
        $r = (new OrderRequest)->forceFill([
            'opportunity_id' => 42, 'po_number' => 'SMH/PUR/2026/118', 'po_date' => '2026-11-28', 'deliver_by' => '2026-12-20', 'po_value' => 191200,
        ]);
        $r->setRelation('proforma', $pi);

        $this->assertSnapshot('sales_order', SalesOrderPayload::from($r, 'L13581', 9123, 77, 173, '2026-12-03'));
    }

    public function test_dealer_sales_order(): void
    {
        $o = (new DealerOrder)->forceFill([
            'id' => 31, 'dealer_card_code' => 'C07554', 'opportunity_id' => 42, 'po_number' => 'NEM/HW/2026/77',
            'po_date' => '2026-11-30', 'deliver_by' => '2026-12-15',
        ]);
        $o->setRelation('lines', collect([
            (new DealerOrderLine)->forceFill(['item_code' => 'HWPL20354', 'quantity' => 2, 'mrp' => 100000, 'msp' => 82000, 'unit_price' => 85000, 'end_user_price' => 95000]),
            (new DealerOrderLine)->forceFill(['item_code' => 'HWPL20355', 'quantity' => 1, 'mrp' => 60000, 'msp' => 48000, 'unit_price' => 46000, 'end_user_price' => null]),
        ]));

        $this->assertSnapshot('dealer_sales_order', DealerSalesOrderPayload::from($o, [
            'dealerState' => 'BR', 'companyState' => 'TS', 'rates' => ['HWPL20354' => 18, 'HWPL20355' => 5], 'warehouse' => 'STK-WH',
            'salesPerson' => 173, 'approvalId' => 501, 'endUser' => 'C06120', 'endUserPos' => 'PO/2026/HW/039, PO/2026/HW/041',
        ], '2026-12-03'));
    }

    public function test_equipment_card_installation(): void
    {
        $i = (new Installation)->forceFill(['id' => 12, 'installed_on' => '2026-12-03', 'location' => 'Urology OT 2, Ruban Memorial Hospital, Patliputra Colony, Patna']);

        $this->assertSnapshot('equipment_card_installation', EquipmentCardInstallPayload::from($i, 'C06120'));
        $this->assertArrayNotHasKey('DirectCustomerCode', EquipmentCardInstallPayload::from($i, null), 'a direct sale keeps the buyer');
    }
}
