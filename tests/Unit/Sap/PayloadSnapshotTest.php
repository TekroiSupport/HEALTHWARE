<?php

namespace Tests\Unit\Sap;

use App\Domain\Quotations\QuoteCategory;
use App\Models\Account;
use App\Models\Cluster;
use App\Models\Opportunity;
use App\Models\QuoteLine;
use App\Models\QuoteVersion;
use App\Models\Region;
use App\Sap\Payloads\LeadBusinessPartnerPayload;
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
            'city' => 'Hyderabad', 'pin' => '500034', 'phone' => '040 2345 6789', 'email' => 'purchase@sunrise.example',
            'website' => null, 'sap_card_code' => $sapCode,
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
        $this->assertSnapshot('lead_business_partner', LeadBusinessPartnerPayload::from($this->account()));
    }

    public function test_sales_quotation_for_an_account_with_a_sap_code(): void
    {
        $this->assertSnapshot('sales_quotation', SalesQuotationPayload::from($this->version(), 'C20034', 913));
    }

    public function test_sales_quotation_waiting_for_its_business_partner(): void
    {
        $payload = SalesQuotationPayload::from($this->version(), null, null);

        $this->assertSame('{{parent.CardCode}}', $payload['CardCode']);
        $this->assertArrayNotHasKey('U_APPROVALID', $payload);
        $this->assertArrayNotHasKey('U_APPROVALID', $payload['DocumentLines'][1], 'no approval id when there was no approval');
    }
}
