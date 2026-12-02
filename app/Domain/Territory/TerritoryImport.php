<?php

namespace App\Domain\Territory;

/**
 * Checks a territory file from Sales Ops before anything is saved (decision D2).
 *
 * One row per PIN code or city: region, cluster, and a PIN, a city, or both.
 * A Region or Cluster that appears on several rows is created once. Every
 * rejected row is returned with its line number and reason; a file with any
 * rejected row is not imported at all.
 *
 * Pure: the caller reads the file and saves the result.
 */
final class TerritoryImport
{
    public const HEADER = ['region', 'cluster', 'pin', 'city'];

    /**
     * @param  list<list<string|null>>  $rows  rows after the header, in file order
     * @return array{
     *     regions: list<string>,
     *     clusters: array<string, string>,
     *     pins: array<string, string>,
     *     cities: array<string, string>,
     *     errors: list<string>
     * }  clusters: cluster => region; pins and cities: key => cluster
     */
    public static function check(array $header, array $rows): array
    {
        $out = ['regions' => [], 'clusters' => [], 'pins' => [], 'cities' => [], 'errors' => []];

        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $header);
        if ($header !== self::HEADER) {
            $out['errors'][] = 'Line 1: the columns must be '.implode(', ', self::HEADER).'.';

            return $out;
        }

        $regionKey = [];   // lowercase name => name as first written
        $clusterKey = [];

        foreach ($rows as $i => $row) {
            $line = $i + 2;
            [$region, $cluster, $pin, $city] = array_map(fn ($v) => trim((string) $v), array_pad($row, 4, null));

            if ($region === '' && $cluster === '' && $pin === '' && $city === '') {
                continue; // blank line
            }
            if ($region === '' || $cluster === '') {
                $out['errors'][] = "Line {$line}: region and cluster are both needed.";

                continue;
            }
            if ($pin === '' && $city === '') {
                $out['errors'][] = "Line {$line}: give a PIN code, a city, or both.";

                continue;
            }

            $normalPin = null;
            if ($pin !== '') {
                $normalPin = ClusterResolver::normalisePin($pin);
                if ($normalPin === null) {
                    $out['errors'][] = "Line {$line}: \"{$pin}\" is not a six-digit PIN code.";

                    continue;
                }
            }

            // Names as first written in an accepted row; nothing is recorded until the row is accepted.
            $region = $regionKey[mb_strtolower($region)] ?? $region;
            $cluster = $clusterKey[mb_strtolower($cluster)] ?? $cluster;

            if (isset($out['clusters'][$cluster]) && $out['clusters'][$cluster] !== $region) {
                $out['errors'][] = "Line {$line}: cluster {$cluster} is already in region {$out['clusters'][$cluster]}.";

                continue;
            }

            if ($normalPin !== null && isset($out['pins'][$normalPin]) && $out['pins'][$normalPin] !== $cluster) {
                $out['errors'][] = "Line {$line}: PIN {$normalPin} is already mapped to cluster {$out['pins'][$normalPin]}.";

                continue;
            }

            $normalCity = ClusterResolver::normaliseCity($city);
            if ($normalCity !== '' && isset($out['cities'][$normalCity]) && $out['cities'][$normalCity] !== $cluster) {
                $out['errors'][] = "Line {$line}: city {$city} is already mapped to cluster {$out['cities'][$normalCity]}.";

                continue;
            }

            // accepted
            $regionKey[mb_strtolower($region)] = $region;
            $clusterKey[mb_strtolower($cluster)] = $cluster;
            $out['clusters'][$cluster] = $region;
            if ($normalPin !== null) {
                $out['pins'][$normalPin] = $cluster;
            }
            if ($normalCity !== '') {
                $out['cities'][$normalCity] = $cluster;
            }
        }

        $out['regions'] = array_values(array_unique(array_values($out['clusters'])));

        return $out;
    }
}
