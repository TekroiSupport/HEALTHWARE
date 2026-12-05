<?php

namespace App\Console\Commands;

use App\Domain\Accounts\IndianState;
use App\Domain\Sap\ItemMapping;
use App\Models\DemoUnit;
use App\Models\Principal;
use App\Sap\SapCatalog;
use Illuminate\Console\Command;
use Throwable;

/**
 * Check that HWPL's SAP has everything the CRM reads and posts (docs/SPEC.md section 19,
 * sap-setup/manifest.json). Read-only: it never changes SAP. Run it before go-live and
 * after any SAP change; it fails when something the CRM posts would be refused.
 */
class SapPreflight extends Command
{
    protected $signature = 'sap:preflight';

    protected $description = 'Check SAP for the fields, lists, warehouses and codes the CRM needs (read-only)';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    private bool $failed = false;

    public function handle(SapCatalog $sap): int
    {
        if (! $sap->configured()) {
            $this->error('The SAP connection is not configured (SAP_DB_*).');

            return self::FAILURE;
        }

        try {
            $this->company($sap);
            $this->manifest($sap);
            $this->priceLists($sap);
            $this->postingCodes($sap);
        } catch (Throwable $e) {
            $this->error('Could not read SAP: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Check', 'Result', 'Detail'], $this->rows);
        $this->line($this->failed ? 'Something the CRM posts would be refused: fix the FAIL rows first.' : 'Ready: nothing the CRM posts is missing. WARN rows are worth fixing.');

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function company(SapCatalog $sap): void
    {
        $state = $sap->companyState();
        $want = (string) config('crm.company_state');
        $this->row($state === $want, 'Company GST state', $state === $want ? "{$state}: CGST + SGST inside it, IGST outside" : "SAP says {$state}, CRM_COMPANY_STATE says {$want}");
    }

    private function manifest(SapCatalog $sap): void
    {
        $manifest = json_decode((string) file_get_contents(base_path('sap-setup/manifest.json')), true);
        $have = array_flip($sap->userFields());
        $missing = [];
        foreach ($manifest['userFields'] as $f) {
            if (! isset($have[$f['table'].'.'.$f['name']])) {
                $missing[] = "{$f['table']}.U_{$f['name']}";
            }
        }
        $this->row($missing === [], 'User fields (manifest)', $missing === [] ? count($manifest['userFields']).' present' : count($missing).' missing: '.implode(', ', $missing).'. The SAP consultant creates them from sap-setup/manifest.json.');

        $tables = array_flip($sap->userTables());
        $missingTables = array_values(array_filter(array_column($manifest['userTables'], 'name'), fn ($t) => ! isset($tables[$t])));
        $this->row($missingTables === [], 'User tables (manifest)', $missingTables === [] ? 'present' : 'missing: @'.implode(', @', $missingTables));
    }

    private function priceLists(SapCatalog $sap): void
    {
        $lists = $sap->priceLists();
        $mrp = (string) config('crm.sap_mrp_price_list');
        $this->row(isset($lists[$mrp]), 'MRP price list', isset($lists[$mrp]) ? "\"{$mrp}\" (list {$lists[$mrp]})" : "\"{$mrp}\" is not in SAP");

        foreach (Principal::whereNotNull('sap_price_prefix')->orderBy('name')->get() as $p) {
            $names = array_map(fn ($c) => ItemMapping::mspListName($p->sap_price_prefix, $c), ['Equipment', 'Spares', 'Accessories', 'Consumables']);
            $missing = array_values(array_filter($names, fn ($n) => ! isset($lists[$n])));
            // MSP lists are decision D23: missing ones keep the MSP from the item file
            $this->row($missing === [] ? true : null, "MSP price lists: {$p->name}", $missing === [] ? 'all four present' : 'missing: '.implode(', ', $missing).' (MSP stays as imported until HWPL creates and fills them)');
        }
    }

    private function postingCodes(SapCatalog $sap): void
    {
        $taxes = ['IGST0', 'IGST5', 'IGST18', 'CSGST0', 'CSGST5', 'CSGST18'];
        $this->exists($sap, 'tax', $taxes, 'GST tax codes');

        $series = config('crm.sap_lead_series');
        $found = $series === null ? null : $sap->partnerSeries((int) $series);
        $this->row($found !== null && ! $found['locked'], 'Lead numbering series',
            $series === null ? 'CRM_SAP_LEAD_SERIES is not set: new customers cannot be created (decision D22)'
                : ($found === null ? "series {$series} is not a business partner series" : "{$series} {$found['name']}".($found['locked'] ? ' is locked' : '')));

        $warehouses = array_values(array_unique(array_filter([
            (string) config('crm.quote_warehouse'),
            (string) config('crm.demo_site_warehouse'),
            ...array_keys((array) config('crm.demo_return_partners')),
            ...DemoUnit::whereNotNull('warehouse_code')->distinct()->pluck('warehouse_code')->all(),
        ])));
        $this->exists($sap, 'warehouse', $warehouses, 'Warehouses (quotations, demos)');
        $this->exists($sap, 'partner', array_values(array_unique(array_values((array) config('crm.demo_return_partners')))), 'Branch partners for demo returns');
        $this->exists($sap, 'state', array_keys(IndianState::ALL), 'State codes');
    }

    /**
     * @param  list<string>  $codes
     */
    private function exists(SapCatalog $sap, string $what, array $codes, string $label): void
    {
        $missing = array_values(array_diff($codes, $sap->existing($what, $codes)));
        $this->row($missing === [], $label, $missing === [] ? count($codes).' present' : 'missing: '.implode(', ', $missing));
    }

    /**
     * @param  bool|null  $ok  null is a warning
     */
    private function row(?bool $ok, string $check, string $detail): void
    {
        $this->failed = $this->failed || $ok === false;
        $this->rows[] = [$check, $ok === true ? 'OK' : ($ok === null ? 'WARN' : 'FAIL'), $detail];
    }
}
