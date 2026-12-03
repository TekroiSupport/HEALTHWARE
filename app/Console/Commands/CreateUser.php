<?php

namespace App\Console\Commands;

use App\Domain\Identity\Hierarchy;
use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Models\SapPartner;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Create a user from the server console. Used for the first accounts, before the
 * Admin screens exist. The temporary password is printed once. Every sign-in also
 * needs a code sent by SMS to the mobile given here.
 */
class CreateUser extends Command
{
    protected $signature = 'crm:create-user
        {email : Sign-in email}
        {name : Full name}
        {role : One of '.'EXEC, RM, NSM, SUPPORT, MKT, DEMOAPP, CAE, WH, REG, FIN, PURCH, ADMIN, DEALER}
        {mobile : Mobile number for sign-in codes, e.g. 9848012345}
        {--manager= : Email of the manager (required for EXEC, CAE and RM)}
        {--slp= : SAP sales employee code}
        {--dealer= : For DEALER: the dealer\'s SAP code (a customer of the Dealer group)}';

    protected $description = 'Create a CRM user and print a temporary password';

    public function handle(): int
    {
        $role = Role::tryFrom(strtoupper((string) $this->argument('role')));

        if ($role === null) {
            $this->error('Unknown role.');

            return self::FAILURE;
        }

        // a dealer user signs in to the dealer portal for one SAP dealer (section 12)
        $dealer = null;
        if ($role === Role::Dealer) {
            $dealer = SapPartner::where('card_code', (string) $this->option('dealer'))->where('group_code', (int) config('crm.sap_dealer_group'))
                ->where('card_type', 'C')->where('frozen', false)->first();
            if ($dealer === null) {
                $this->error('A dealer user needs --dealer with the SAP code of an active customer of the Dealer group (synced hourly).');

                return self::FAILURE;
            }
        } elseif ($this->option('dealer') !== null) {
            $this->error('--dealer is only for DEALER users.');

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

        $mobile = MobileNumber::normalise((string) $this->argument('mobile'));
        if ($mobile === null) {
            $this->error('The mobile number must be an Indian mobile: ten digits starting 6 to 9.');

            return self::FAILURE;
        }
        if (User::where('mobile', $mobile)->exists()) {
            $this->error('Another user already has this mobile number.');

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
            'mobile' => $mobile,
            'manager_id' => $manager?->id,
            'sap_slp_code' => $this->option('slp'),
            'dealer_card_code' => $dealer?->card_code,
            'password' => $password,
        ]);

        $this->info("Created {$user->name} ({$role->label()}".($dealer ? " for {$dealer->name}" : '').').');
        $this->line("Temporary password: {$password}");
        $this->line('Share it privately. Sign-in codes go by SMS to '.MobileNumber::masked($mobile).'.');

        return self::SUCCESS;
    }
}
