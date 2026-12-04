<?php

namespace App\Services;

use App\Domain\Activities\ActivityRules;
use App\Domain\Digest\DigestRules;
use App\Domain\Identity\Role;
use App\Http\Controllers\ActivityController;
use App\Models\Activity;
use App\Models\Lead;
use App\Models\User;
use App\Notifications\DailyDigest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The daily digest (docs/SPEC.md section 17), sent at 07:30 to everyone who keeps it on: in the
 * app, and by email or WhatsApp as they chose on "My notifications".
 */
class Digests
{
    public function __construct(private readonly FieldPack $pack) {}

    public function sendAll(?Carbon $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $sent = 0;
        User::where('active', true)->where('digest', true)->whereNotIn('role', [Role::Admin->value, Role::Dealer->value])->orderBy('id')
            ->each(function (User $u) use ($today, &$sent) {
                $d = $this->compose($u, $today);
                if ($d !== null) {
                    $u->notify(new DailyDigest($d['title'], $d['lines']));
                    $sent++;
                }
            });

        return $sent;
    }

    /**
     * @return array{title: string, lines: list<string>}|null
     */
    public function compose(User $u, Carbon $today): ?array
    {
        $types = ActivityController::labels()['type'];
        $mine = Activity::where('owner_id', $u->id);
        $planned = (clone $mine)->where('status', ActivityRules::PLANNED)->whereBetween('starts_at', [$today, $today->copy()->endOfDay()])->orderBy('starts_at');
        $waiting = $this->pack->waiting($u);
        $yesterday = [$today->copy()->subDay(), $today->copy()->subSecond()];
        $reports = User::where('manager_id', $u->id)->pluck('id');

        return DigestRules::compose($today->format('D j M'), [
            'today' => (clone $planned)->count(),
            'firstToday' => (clone $planned)->limit(3)->get()->map(fn (Activity $a) => DigestRules::activityLine($a->starts_at->format('H:i'), $types[$a->type] ?? $a->type, $a->subject))->all(),
            'overdue' => (clone $mine)->where('status', ActivityRules::PLANNED)->where('starts_at', '<', $today)->count(),
            'followUps' => $waiting['followUps'],
            'quotesToApprove' => $waiting['quotes'],
            'plansToReview' => count($waiting['plans']),
            'doneYesterday' => (clone $mine)->where('status', ActivityRules::COMPLETED)->whereBetween('completed_at', $yesterday)->count(),
            'leadsYesterday' => Lead::where('owner_id', $u->id)->whereBetween('assigned_at', $yesterday)->count(),
            // decisions by others on this person's quotations
            'quotesDecidedYesterday' => DB::table('quote_approvals as a')->join('quote_versions as v', 'v.id', '=', 'a.quote_version_id')->join('opportunities as o', 'o.id', '=', 'v.opportunity_id')
                ->where('o.owner_id', $u->id)->where('a.by_user_id', '!=', $u->id)->whereIn('a.action', ['approve', 'reject', 'send_back'])
                ->whereBetween('a.created_at', $yesterday)->distinct()->count('a.quote_version_id'),
            'teamOverdue' => $reports->isEmpty() ? null : Activity::whereIn('owner_id', $reports)->where('status', ActivityRules::PLANNED)->where('starts_at', '<', $today)->count(),
        ]);
    }
}
