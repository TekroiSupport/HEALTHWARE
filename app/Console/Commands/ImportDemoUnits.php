<?php

namespace App\Console\Commands;

use App\Models\DemoUnit;
use App\Models\Principal;
use App\Models\Region;
use App\Models\SapItem;
use Illuminate\Console\Command;

/**
 * Load or update the demo unit master from a CSV (docs/SPEC.md section 4.2), until the
 * Admin screens arrive. One row per serial number. Columns:
 * serial, item_code, model, principal, ultrasound, region, warehouse, location, condition, active, cost_per_demo.
 *
 * Location is the warehouse the unit belongs in; a unit out on demo keeps its current location.
 * An empty ultrasound column takes the item's flag. An empty condition is GOOD; an
 * empty active is yes. Checks the whole file first; saves nothing if any row is wrong.
 */
class ImportDemoUnits extends Command
{
    protected $signature = 'crm:import-demo-units {file} {--company=HWPL} {--apply : Save (without it, nothing is saved)}';

    protected $description = 'Import or update demo units from a CSV (until the Admin screens are built)';

    private const HEADER = ['serial', 'item_code', 'model', 'principal', 'ultrasound', 'region', 'warehouse', 'location', 'condition', 'active', 'cost_per_demo'];

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        $handle = is_readable($path) ? fopen($path, 'r') : false;
        if ($handle === false) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($handle, escape: '') ?: []);
        if ($header !== self::HEADER) {
            $this->error('The columns must be '.implode(', ', self::HEADER).'.');

            return self::FAILURE;
        }

        $principals = Principal::pluck('id', 'code')->all();
        $regions = Region::pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [strtolower($name) => $id])->all();
        $yes = fn (string $v) => in_array(strtolower($v), ['y', 'yes', '1', 'true'], true);
        $no = fn (string $v) => in_array(strtolower($v), ['n', 'no', '0', 'false'], true);
        $rows = [];
        $errors = [];
        $seen = [];
        $line = 1;
        while (($r = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if (array_filter($r, fn ($v) => trim((string) $v) !== '') === []) {
                continue;
            }
            [$serial, $item, $model, $principal, $us, $region, $wh, $location, $condition, $active, $cost] = array_map(fn ($v) => trim((string) $v), array_pad($r, 11, ''));
            $itemRow = $item === '' ? null : SapItem::find($item);
            $condition = strtoupper($condition ?: 'GOOD');

            $error = match (true) {
                $serial === '' || $model === '' || $location === '' => 'serial, model and location are needed.',
                isset($seen[strtoupper($serial)]) => "serial {$serial} is in the file twice.",
                $item !== '' && $itemRow === null => "unknown item \"{$item}\".",
                $principal !== '' && ! isset($principals[strtoupper($principal)]) => "unknown principal \"{$principal}\".",
                $region !== '' && ! isset($regions[strtolower($region)]) => "unknown region \"{$region}\".",
                $us !== '' && ! $yes($us) && ! $no($us) => 'ultrasound must be yes or no.',
                $us === '' && $itemRow === null => 'say yes or no for ultrasound, or give the item.',
                ! in_array($condition, ['GOOD', 'NEEDS_SERVICE'], true) => 'condition must be GOOD or NEEDS_SERVICE.',
                $active !== '' && ! $yes($active) && ! $no($active) => 'active must be yes or no.',
                $cost !== '' && (! is_numeric($cost) || (float) $cost < 0) => 'cost per demo must be a number.',
                default => null,
            };
            if ($error !== null) {
                $errors[] = "Line {$line}: {$error}";

                continue;
            }
            $seen[strtoupper($serial)] = true;
            $rows[] = [
                'serial' => $serial,
                'item_code' => $item ?: null,
                'model' => $model,
                'principal_id' => $principal !== '' ? $principals[strtoupper($principal)] : ($itemRow ? ($principals[$itemRow->principal_code] ?? null) : null),
                'is_ultrasound' => $us !== '' ? $yes($us) : (bool) $itemRow->is_ultrasound,
                'region_id' => $region !== '' ? $regions[strtolower($region)] : null,
                'warehouse_code' => $wh ?: null,
                'location' => $location,
                'condition' => $condition,
                'active' => $active === '' || $yes($active),
                'cost_per_demo' => $cost === '' ? null : (float) $cost,
            ];
        }
        fclose($handle);

        if ($errors !== []) {
            $this->error(count($errors).' row(s) need fixing. Nothing was imported.');
            foreach ($errors as $e) {
                $this->line('  '.$e);
            }

            return self::FAILURE;
        }

        $this->info(count($rows).' demo units are valid.');
        if (! $this->option('apply')) {
            $this->line('Nothing saved. Run again with --apply to import.');

            return self::SUCCESS;
        }

        $company = (string) $this->option('company');
        foreach ($rows as $row) {
            // the file gives the warehouse a unit belongs in; a unit out on demo stays where it is
            $row['home_location'] = $row['location'];
            $existing = DemoUnit::where('company', $company)->where('serial', $row['serial'])->first();
            if ($existing !== null && $existing->state()['code'] === 'OUT') {
                unset($row['location']);
            }
            DemoUnit::updateOrCreate(['company' => $company, 'serial' => $row['serial']], $row);
        }
        $this->info('Saved '.count($rows).' demo units.');

        return self::SUCCESS;
    }
}
