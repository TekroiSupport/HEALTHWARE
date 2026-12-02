<?php

namespace App\Console\Commands;

use App\Domain\Identity\Role;
use App\Models\Cluster;
use App\Models\Region;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Set the territory a user covers (docs/SPEC.md section 3.3): Regions for an RM,
 * Clusters for a Sales Exec or Clinical Apps engineer. Replaces what they had.
 */
class AssignTerritory extends Command
{
    protected $signature = 'crm:assign-territory
        {email : The user}
        {--region=* : Region name (RM)}
        {--cluster=* : Cluster name (Sales Exec, Clinical Apps)}';

    protected $description = 'Set the Regions or Clusters a user covers';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error('No user has that email.');

            return self::FAILURE;
        }

        $regions = (array) $this->option('region');
        $clusters = (array) $this->option('cluster');

        if ($user->role === Role::Rm) {
            if ($regions === [] || $clusters !== []) {
                $this->error('A Regional Manager covers regions: use --region, not --cluster.');

                return self::FAILURE;
            }
            $found = Region::where('company', $user->company)->whereIn('name', $regions)->get();
            if ($missing = array_diff($regions, $found->pluck('name')->all())) {
                $this->error('Unknown region: '.implode(', ', $missing).'.');

                return self::FAILURE;
            }
            $user->regions()->sync($found->pluck('id'));
            $this->info("{$user->name} covers ".$found->pluck('name')->join(', ').'.');

            return self::SUCCESS;
        }

        if (in_array($user->role, [Role::Exec, Role::ClinicalApps], true)) {
            if ($clusters === [] || $regions !== []) {
                $this->error($user->role->label().' covers clusters: use --cluster, not --region.');

                return self::FAILURE;
            }
            $found = Cluster::whereHas('region', fn ($q) => $q->where('company', $user->company))
                ->whereIn('name', $clusters)->get();
            if ($missing = array_diff($clusters, $found->pluck('name')->all())) {
                $this->error('Unknown cluster: '.implode(', ', $missing).'.');

                return self::FAILURE;
            }
            $user->clusters()->sync($found->pluck('id'));
            $this->info("{$user->name} covers ".$found->pluck('name')->join(', ').'.');

            return self::SUCCESS;
        }

        $this->error($user->role->label().' sees every region; no territory to set.');

        return self::FAILURE;
    }
}
