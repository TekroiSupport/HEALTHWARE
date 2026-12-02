<?php

namespace App\Services;

use App\Domain\Territory\ClusterResolver;
use App\Models\Cluster;
use App\Models\Region;
use Illuminate\Support\Facades\DB;

/**
 * Region and Cluster data in CRM_APP (docs/SPEC.md section 3.3).
 */
final class Territory
{
    public function resolver(): ClusterResolver
    {
        return new ClusterResolver(
            DB::table('pin_cluster_map')->pluck('cluster_id', 'pin')->map(fn ($id) => (int) $id)->all(),
            DB::table('city_cluster_map')->pluck('cluster_id', 'city')->map(fn ($id) => (int) $id)->all(),
        );
    }

    /**
     * Save a checked import (TerritoryImport::check with no errors). Adds new regions,
     * clusters, PINs and cities; a PIN or city already mapped elsewhere is moved.
     *
     * @param  array{regions: list<string>, clusters: array<string, string>, pins: array<string, string>, cities: array<string, string>}  $checked
     * @return array{regions: int, clusters: int, pins: int, cities: int, moved: list<string>}
     */
    public function save(array $checked, string $company = 'HWPL'): array
    {
        return DB::transaction(function () use ($checked, $company) {
            $added = ['regions' => 0, 'clusters' => 0, 'pins' => 0, 'cities' => 0, 'moved' => []];

            $regionIds = [];
            foreach ($checked['regions'] as $name) {
                $region = Region::firstOrCreate(['company' => $company, 'name' => $name]);
                $added['regions'] += $region->wasRecentlyCreated ? 1 : 0;
                $regionIds[$name] = $region->id;
            }

            $clusterIds = [];
            foreach ($checked['clusters'] as $name => $regionName) {
                $existing = Cluster::whereHas('region', fn ($q) => $q->where('company', $company))
                    ->where('name', $name)->with('region')->first();

                if ($existing !== null && $existing->region_id !== $regionIds[$regionName]) {
                    $added['moved'][] = "Cluster {$name}: {$existing->region->name} → {$regionName}";
                    $existing->update(['region_id' => $regionIds[$regionName]]);
                }

                $cluster = $existing ?? Cluster::create(['region_id' => $regionIds[$regionName], 'name' => $name]);
                $added['clusters'] += $existing === null ? 1 : 0;
                $clusterIds[$name] = $cluster->id;
            }

            foreach (['pins' => ['pin_cluster_map', 'pin', 'PIN'], 'cities' => ['city_cluster_map', 'city', 'City']] as $kind => [$table, $column, $label]) {
                foreach ($checked[$kind] as $key => $clusterName) {
                    $current = DB::table($table)->where($column, $key)->value('cluster_id');
                    $target = $clusterIds[$clusterName];

                    if ($current === null) {
                        DB::table($table)->insert([$column => $key, 'cluster_id' => $target, 'created_at' => now(), 'updated_at' => now()]);
                        $added[$kind]++;
                    } elseif ((int) $current !== $target) {
                        $from = Cluster::find($current)?->name ?? '?';
                        $added['moved'][] = "{$label} {$key}: {$from} → {$clusterName}";
                        DB::table($table)->where($column, $key)->update(['cluster_id' => $target, 'updated_at' => now()]);
                    }
                }
            }

            return $added;
        });
    }
}
