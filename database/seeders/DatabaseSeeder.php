<?php

namespace Database\Seeders;

use App\Models\Lookup;
use App\Models\Principal;
use Illuminate\Database\Seeder;

/**
 * Data every installation needs. Users and territory are created with the
 * crm:create-user and crm:import-territory commands, never seeded.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Lookup::seedDefaults();
        Principal::seedDefaults();
    }
}
