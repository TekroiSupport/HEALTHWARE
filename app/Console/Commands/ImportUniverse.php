<?php

namespace App\Console\Commands;

use App\Domain\Accounts\DuplicateCheck;
use App\Domain\Lookups\LookupList;
use App\Models\Account;
use App\Models\Lookup;
use App\Services\FitScores;
use App\Services\Territory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Load hospitals into the Universe from a bought list (docs/SPEC.md section 23.2). They come in
 * as "Bought list · not verified" until someone profiles them in the field. Columns:
 * name, classification, address, area, city, state, pin, beds, ots, phone, specialties
 * (specialties separated by ";", as codes or names of the specialty list).
 *
 * A row is left out, with its reason, when it is incomplete, its PIN or city is not in the
 * territory list, or it looks like a hospital already in the CRM or earlier in the file.
 * Without --apply nothing is saved.
 */
class ImportUniverse extends Command
{
    protected $signature = 'crm:import-universe {file} {--company=HWPL} {--apply : Save (without it, nothing is saved)} {--rejected= : Write the rows left out, with the reason, to this CSV}';

    protected $description = 'Import hospitals from a bought list into the Universe, as not verified';

    private const HEADER = ['name', 'classification', 'address', 'area', 'city', 'state', 'pin', 'beds', 'ots', 'phone', 'specialties'];

    public function handle(Territory $territory, FitScores $fits): int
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

        $company = (string) $this->option('company');
        $resolver = $territory->resolver();
        $classes = $this->codes(LookupList::AccountClassification);
        $specialties = $this->codes(LookupList::Specialty);
        $existing = Account::where('company', $company)->get(['id', 'name', 'city', 'gstin', 'phone'])
            ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'city' => $a->city, 'gstin' => $a->gstin, 'phones' => [$a->phone]])->all();

        $ok = [];
        $rejected = [];
        $line = 1;
        while (($r = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if (array_filter($r, fn ($v) => trim((string) $v) !== '') === []) {
                continue;
            }
            $row = array_combine(self::HEADER, array_map(fn ($v) => trim((string) $v), array_pad(array_slice($r, 0, 11), 11, '')));
            $why = $this->problem($row, $classes, $specialties);
            $cluster = $why === null ? $resolver->resolve($row['pin'], $row['city'])['cluster'] : null;
            if ($why === null && $cluster === null) {
                $why = 'PIN and city are not in the territory list.';
            }
            if ($why === null && ($dup = DuplicateCheck::matches(['name' => $row['name'], 'city' => $row['city'], 'phones' => [$row['phone']]], $existing)) !== []) {
                $why = 'Looks like '.(is_string($dup[0]['id']) ? 'row '.substr($dup[0]['id'], 5) : 'account '.$dup[0]['id']).' ('.implode(', ', $dup[0]['reasons']).').';
            }
            if ($why !== null) {
                $rejected[] = [...$row, 'line' => $line, 'reason' => $why];

                continue;
            }
            $ok[] = [...$row, 'cluster_id' => $cluster, 'line' => $line];
            $existing[] = ['id' => "line:{$line}", 'name' => $row['name'], 'city' => $row['city'], 'phones' => [$row['phone']]];
        }
        fclose($handle);

        $this->info(count($ok).' to add, '.count($rejected).' left out.');
        foreach (array_slice($rejected, 0, 20) as $x) {
            $this->line("  line {$x['line']}: {$x['name']}: {$x['reason']}");
        }
        if ($out = $this->option('rejected')) {
            $f = fopen((string) $out, 'w');
            fputcsv($f, [...self::HEADER, 'reason'], escape: '');
            foreach ($rejected as $x) {
                fputcsv($f, [...array_map(fn ($k) => $x[$k], self::HEADER), $x['reason']], escape: '');
            }
            fclose($f);
            $this->line("Rows left out written to {$out}.");
        }
        if (! $this->option('apply')) {
            $this->warn('Nothing saved: run again with --apply.');

            return self::SUCCESS;
        }

        $ids = [];
        DB::transaction(function () use ($ok, $company, $classes, $specialties, &$ids) {
            foreach ($ok as $row) {
                $a = new Account([
                    'name' => mb_substr($row['name'], 0, 150), 'classification' => $classes[mb_strtolower($row['classification'])],
                    'address' => mb_substr($row['address'] ?: $row['city'], 0, 250), 'area' => $row['area'] ?: null, 'city' => $row['city'],
                    'state' => $row['state'] ?: null, 'pin' => $row['pin'] ?: null, 'cluster_id' => $row['cluster_id'],
                    'beds' => $row['beds'] === '' ? null : (int) $row['beds'], 'ots' => $row['ots'] === '' ? null : (int) $row['ots'],
                    'phone' => $row['phone'] ?: null, 'source' => 'BOUGHT_LIST',
                ]);
                $a->company = $company;
                $a->save();
                foreach (array_unique(array_filter(array_map(fn ($s) => $specialties[mb_strtolower(trim($s))] ?? null, explode(';', $row['specialties'])))) as $code) {
                    $a->departments()->create(['specialty' => $code]);
                }
                $ids[] = $a->id;
            }
        });
        foreach (Account::whereIn('id', $ids)->get() as $a) {
            $fits->forAccount($a);
        }
        $this->info(count($ids).' hospitals added to the Universe as "Bought list · not verified".');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, string>  $classes
     * @param  array<string, string>  $specialties
     */
    private function problem(array $row, array $classes, array $specialties): ?string
    {
        return match (true) {
            $row['name'] === '' || $row['city'] === '' => 'Name and city are needed.',
            ! isset($classes[mb_strtolower($row['classification'])]) => "Unknown classification \"{$row['classification']}\".",
            ($row['beds'] !== '' && ! ctype_digit($row['beds'])) || ($row['ots'] !== '' && ! ctype_digit($row['ots'])) => 'Beds and OTs are whole numbers.',
            ($bad = array_filter(array_map('trim', explode(';', $row['specialties'])), fn ($s) => $s !== '' && ! isset($specialties[mb_strtolower($s)]))) !== [] => 'Unknown specialty "'.implode('", "', $bad).'".',
            default => null,
        };
    }

    /**
     * A list's codes, findable by code or label, any case.
     *
     * @return array<string, string>
     */
    private function codes(LookupList $list): array
    {
        $out = [];
        foreach (Lookup::options($list) as $o) {
            $out[mb_strtolower($o['code'])] = $o['code'];
            $out[mb_strtolower($o['label'])] = $o['code'];
        }

        return $out;
    }
}
