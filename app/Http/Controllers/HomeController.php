<?php

namespace App\Http\Controllers;

use App\Domain\Activities\ActivityRules;
use App\Domain\FollowUps\FollowUpRules;
use App\Models\Activity;
use App\Models\FollowUpDraft;
use App\Models\User;
use App\Services\Dashboards;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Home's "Today" and "Overdue" (docs/SPEC.md section 14). The full dashboard arrives with Reports.
 */
class HomeController extends Controller
{
    public function index(Request $request, Dashboards $dashboards): Response
    {
        $user = $request->user();
        $kind = $dashboards->kind($user);
        $periods = $dashboards->periods();
        $period = collect($periods)->pluck('value')->contains($request->query('period')) ? (string) $request->query('period') : $periods[0]['value'];

        return Inertia::render('Home', [
            'notifications' => $user->unreadNotifications()->latest()->limit(20)->get()
                ->map(fn ($n) => ['id' => $n->id, 'title' => $n->data['title'] ?? '', 'body' => $n->data['body'] ?? '', 'at' => $n->created_at->diffForHumans()]),
            ...self::today($user),
            'dashboard' => $kind,
            // the daily digest switch, as in the prototype's "Daily digest · on"
            'digest' => $user->role->maySell() ? (bool) $user->digest : null,
            'period' => $period,
            'periods' => $periods,
            'crm' => $kind === null ? null : $dashboards->crm($user, $period),
            // SAP is read after the page shows, so Home never waits for it
            'sap' => $kind === null ? null : Inertia::defer(fn () => $dashboards->sap($user, $period, $kind), 'sap'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function today(User $user): array
    {
        if (! $user->role->maySell()) {
            return ['today' => [], 'overdue' => [], 'followUps' => 0];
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
            // follow-ups drafted for this person (section 14)
            'followUps' => FollowUpDraft::where('owner_id', $user->id)->where('status', FollowUpRules::PENDING)->count(),
        ];
    }
}
