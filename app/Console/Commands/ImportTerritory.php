<?php

namespace App\Console\Commands;

use App\Domain\Territory\TerritoryImport;
use App\Services\Territory;
use Illuminate\Console\Command;

/**
 * Load Sales Ops' Region / Cluster / PIN list from a CSV file (decision D2).
 *
 * Checks the whole file first and imports nothing if any row is wrong. Without
 * --apply it only reports what it would do.
 */
class ImportTerritory extends Command
{
    protected $signature = 'crm:import-territory
        {file : CSV with the columns region, cluster, pin, city}
        {--apply : Save the changes (without it, nothing is saved)}';

    protected $description = 'Import Regions, Clusters and the PIN code and city mapping from a CSV file';

    public function handle(Territory $territory): int
    {
        $path = (string) $this->argument('file');
        $handle = is_readable($path) ? fopen($path, 'r') : false;

        if ($handle === false) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        $header = fgetcsv($handle, escape: '') ?: [];
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header[0] ?? '')); // Excel's byte-order mark
        $rows = [];
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        $checked = TerritoryImport::check($header, $rows);

        if ($checked['errors'] !== []) {
            $this->error(count($checked['errors']).' row(s) need fixing. Nothing was imported.');
            foreach ($checked['errors'] as $error) {
                $this->line('  '.$error);
            }

            return self::FAILURE;
        }

        $this->info(sprintf(
            'File is valid: %d regions, %d clusters, %d PIN codes, %d cities.',
            count($checked['regions']), count($checked['clusters']), count($checked['pins']), count($checked['cities']),
        ));

        if (! $this->option('apply')) {
            $this->line('Nothing saved. Run again with --apply to import.');

            return self::SUCCESS;
        }

        $result = $territory->save($checked);

        $this->info(sprintf(
            'Added %d regions, %d clusters, %d PIN codes, %d cities.',
            $result['regions'], $result['clusters'], $result['pins'], $result['cities'],
        ));
        if ($result['moved'] !== []) {
            $this->warn(count($result['moved']).' existing mapping(s) moved:');
            foreach ($result['moved'] as $move) {
                $this->line('  '.$move);
            }
        }

        return self::SUCCESS;
    }
}
