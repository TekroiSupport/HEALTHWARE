<?php

namespace App\Console\Commands;

use App\Models\Principal;
use App\Models\SapItem;
use Illuminate\Console\Command;

/**
 * Load items with MRP, MSP and cost from a CSV, until the SAP sync fills the
 * item copy itself (docs/SPEC.md section 2.1). Columns:
 * item_code, name, part_number, principal, product, mrp, msp, cost, ultrasound, and optionally gst_rate
 * (0, 5 or 18). Without the column, rates already set are kept.
 * Checks the whole file first; imports nothing if any row is wrong.
 */
class ImportItems extends Command
{
    protected $signature = 'crm:import-items {file} {--apply : Save (without it, nothing is saved)}';

    protected $description = 'Import items with MRP, MSP and cost from a CSV (until SAP is connected)';

    private const HEADER = ['item_code', 'name', 'part_number', 'principal', 'product', 'mrp', 'msp', 'cost', 'ultrasound'];

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        $handle = is_readable($path) ? fopen($path, 'r') : false;
        if ($handle === false) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($handle, escape: '') ?: []);
        $withRate = $header === [...self::HEADER, 'gst_rate'];
        if ($header !== self::HEADER && ! $withRate) {
            $this->error('The columns must be '.implode(', ', self::HEADER).', and optionally gst_rate.');

            return self::FAILURE;
        }

        $principals = Principal::pluck('code')->all();
        $rows = [];
        $errors = [];
        $line = 1;
        while (($r = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if (array_filter($r, fn ($v) => trim((string) $v) !== '') === []) {
                continue;
            }
            [$code, $name, $part, $principal, $product, $mrp, $msp, $cost, $us, $rate] = array_map(fn ($v) => trim((string) $v), array_pad($r, 10, ''));

            if ($code === '' || $name === '') {
                $errors[] = "Line {$line}: item code and name are needed.";
            } elseif (! in_array(strtoupper($principal), $principals, true)) {
                $errors[] = "Line {$line}: unknown principal \"{$principal}\".";
            } elseif (! is_numeric($mrp) || (float) $mrp <= 0) {
                $errors[] = "Line {$line}: MRP must be a number above 0.";
            } elseif (($msp !== '' && ! is_numeric($msp)) || ($cost !== '' && ! is_numeric($cost))) {
                $errors[] = "Line {$line}: MSP and cost must be numbers or empty.";
            } elseif ($msp !== '' && (float) $msp > (float) $mrp) {
                $errors[] = "Line {$line}: MSP cannot be above MRP.";
            } elseif ($withRate && $rate !== '' && ! in_array($rate, ['0', '5', '18'], true)) {
                $errors[] = "Line {$line}: GST rate must be 0, 5 or 18.";
            } else {
                $rows[] = [
                    'item_code' => $code, 'name' => $name, 'part_number' => $part ?: null, 'principal_code' => strtoupper($principal),
                    'product' => $product ?: null, 'mrp' => (float) $mrp, 'msp' => $msp === '' ? null : (float) $msp,
                    'cost' => $cost === '' ? null : (float) $cost, 'is_ultrasound' => in_array(strtolower($us), ['y', 'yes', '1', 'true'], true),
                ] + ($withRate ? ['gst_rate' => $rate === '' ? null : (int) $rate] : []);
            }
        }
        fclose($handle);

        if ($errors !== []) {
            $this->error(count($errors).' row(s) need fixing. Nothing was imported.');
            foreach ($errors as $e) {
                $this->line('  '.$e);
            }

            return self::FAILURE;
        }

        $this->info(count($rows).' items are valid.');
        if (! $this->option('apply')) {
            $this->line('Nothing saved. Run again with --apply to import.');

            return self::SUCCESS;
        }

        foreach ($rows as $row) {
            SapItem::updateOrCreate(['item_code' => $row['item_code']], $row + ['source' => 'import', 'active' => true]);
        }
        $this->info('Saved '.count($rows).' items.');

        return self::SUCCESS;
    }
}
