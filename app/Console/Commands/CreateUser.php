<?php

namespace App\Console\Commands;

use App\Domain\Identity\Hierarchy;
use App\Domain\Identity\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Create a user from the server console. Used for the first accounts, before the
 * Admin screens exist. The temporary password is printed once; the user sets up
 * their authenticator app at first sign-in.
 */
class CreateUser extends Command
{
    protected $signature = 'crm:create-user
        {email : Sign-in email}
        {name : Full name}
        {role : One of '.'EXEC, RM, NSM, SUPPORT, MKT, DEMOAPP, CAE, WH, REG, FIN, PURCH, ADMIN}
        {--manager= : Email of the manager (required for EXEC, CAE and RM)}
        {--slp= : SAP sales employee code}';

    protected $description = 'Create a CRM user and print a temporary password';

    public function handle(): int
    {
        $role = Role::tryFrom(strtoupper((string) $this->argument('role')));

        if ($role === null || $role === Role::Dealer) {
            $this->error('Unknown role. Dealers are created with the dealer portal, not here.');

            return self::FAILURE;
        }

        $validator = Validator::make(
            ['email' => $this->argument('email'), 'name' => $this->argument('name'), 'slp' => $this->option('slp')],
            [
                'email' => ['required', 'email', 'unique:users,email'],
                'name' => ['required', 'string', 'max:100'],
                'slp' => ['nullable', 'integer', 'min:1'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $manager = null;
        if ($this->option('manager') !== null) {
            $manager = User::where('email', $this->option('manager'))->first();
            if ($manager === null) {
                $this->error('No user has the manager email '.$this->option('manager').'.');

                return self::FAILURE;
            }
        }

        // id 0: the new user has no id yet and so no reports
        $problem = Hierarchy::managerProblem(0, $role, $manager?->id, $manager?->role, User::hierarchy());
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $password = Str::password(16);

        $user = User::create([
            'email' => $this->argument('email'),
            'name' => $this->argument('name'),
            'role' => $role,
            'manager_id' => $manager?->id,
            'sap_slp_code' => $this->option('slp'),
            'password' => $password,
        ]);

        $this->info("Created {$user->name} ({$role->label()}).");
        $this->line("Temporary password: {$password}");
        $this->line('Share it privately. The user sets up their authenticator app at first sign-in.');

        return self::SUCCESS;
    }
}
