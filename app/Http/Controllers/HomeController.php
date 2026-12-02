<?php

namespace App\Http\Controllers;

use App\Domain\Activities\ActivityRules;
use App\Models\Activity;
use App\Models\User;

/**
 * Home's "Today" and "Overdue" (docs/SPEC.md section 14). The full dashboard arrives with Reports.
 */
class HomeController extends Controller
{
    /**
     * @return array<string, mixed>
     */
    public static function today(User $user): array
    {
        if (! $user->role->maySell()) {
            return ['today' => [], 'overdue' => []];
        }
        $labels = ActivityController::labels();
        $with = ['doctor:id,name', 'lead:id,contact_name,hospital_name,account_id', 'account:id,name', 'opportunity:id,title'];
        $mine = Activity::where('owner_id', $user->id);

        return [
            'today' => (clone $mine)->whereIn('status', [ActivityRules::PLANNED, ActivityRules::COMPLETED])
                ->whereBetween('starts_at', [today(), today()->endOfDay()])
                ->with($with)->orderBy('starts_at')->limit(30)->get()
                ->map(fn ($a) => ActivityController::row($a, $labels)),
            'overdue' => (clone $mine)->where('status', ActivityRules::PLANNED)->where('starts_at', '<', today())
                ->with($with)->orderBy('starts_at')->limit(20)->get()
                ->map(fn ($a) => ActivityController::row($a, $labels)),
        ];
    }
}
