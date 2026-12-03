<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What every Admin page shows above its tabs (docs/SPEC.md section 23.8).
 */
final class AdminOverview
{
    /**
     * The header tiles and tabs every Admin page shows (spec: users, hospitals and unverified,
     * doctors and consent %, last SAP sync, audit entries).
     *
     * @return array<string, mixed>
     */
    public function frame(string $tab, User $admin): array
    {
        $hospitals = Account::where('company', $admin->company)->count();
        $unverified = Account::where('company', $admin->company)->whereNull('sap_card_code')->whereNull('verified_at')->count();
        $doctors = Doctor::where('company', $admin->company)->count();
        $consenting = Doctor::where('company', $admin->company)->whereHas('consents', fn ($c) => $c->where('granted', true))->count();
        $sync = DB::table('sap_sync_state')->orderByDesc('ran_at')->first(['name', 'ran_at', 'last_error']);
        $errors = DB::table('sap_sync_state')->whereNotNull('last_error')->count();

        return [
            'tab' => $tab,
            'tiles' => [
                ['label' => 'Users', 'value' => User::where('company', $admin->company)->where('active', true)->count(), 'sub' => User::where('company', $admin->company)->where('active', false)->count().' switched off'],
                ['label' => 'Hospitals', 'value' => $hospitals, 'sub' => "{$unverified} not verified"],
                ['label' => 'Doctors', 'value' => $doctors, 'sub' => ($doctors ? round(100 * $consenting / $doctors) : 0).'% with consent'],
                ['label' => 'Last SAP sync', 'value' => $sync?->ran_at ? Carbon::parse($sync->ran_at)->format('d M, H:i') : 'never', 'sub' => $errors ? "{$errors} with errors" : 'no errors', 'bad' => $errors > 0],
                ['label' => 'Audit entries', 'value' => AuditLog::where('company', $admin->company)->where('created_at', '>=', now()->subDays(30))->count(), 'sub' => 'last 30 days'],
            ],
        ];
    }
}
