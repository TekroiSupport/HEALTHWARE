<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Lookups\LookupList;
use App\Domain\Visits\VisitRules;
use App\Models\Account;
use App\Models\Activity;
use App\Models\Lookup;
use App\Models\User;
use App\Services\Audit;
use App\Services\Visits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Site QR check-in (docs/SPEC.md section 14): a code printed for each hospital; scanning it on the
 * spot checks in the person's visit there today, or logs an unplanned visit.
 */
class SiteQrController extends Controller
{
    public function __construct(private readonly Visits $visits, private readonly Audit $audit) {}

    /** The sheet to print and put up at the hospital. */
    public function sheet(Request $request, int $account): Response
    {
        $a = $this->printable($request, $account);
        if ($a->site_token === null) {
            $a->forceFill(['site_token' => Str::random(32), 'site_token_at' => now()])->save();
        }

        return Inertia::render('Accounts/SiteQr', [
            'account' => ['id' => $a->id, 'name' => $a->name, 'city' => $a->city],
            'url' => route('site.show', $a->site_token),
            'issuedAt' => $a->site_token_at?->format('j M Y'),
        ]);
    }

    /** A new code: the old sheet stops working (lost, or photographed and shared). */
    public function reissue(Request $request, int $account): RedirectResponse
    {
        $a = $this->printable($request, $account);
        $a->forceFill(['site_token' => Str::random(32), 'site_token_at' => now()])->save();
        $this->audit->record($request->user(), 'reissued', 'Site QR', $a->name, always: true);

        return back()->with('status', 'New code issued. Print it and replace the old sheet: the old one no longer checks in.');
    }

    public function show(Request $request, string $token): Response
    {
        $user = $request->user();
        $a = $this->byToken($user, $token);
        $today = Activity::where('owner_id', $user->id)->where('account_id', $a?->id)->whereBetween('starts_at', [today(), today()->endOfDay()])
            ->whereIn('status', ['PLANNED', 'COMPLETED'])->orderBy('starts_at')->get();

        return Inertia::render('Field/SiteCheckIn', [
            'token' => $token,
            'account' => $a ? ['id' => $a->id, 'name' => $a->name, 'city' => $a->city] : null,
            'visits' => $today->map(fn (Activity $v) => [
                'id' => $v->id, 'time' => $v->starts_at->format('H:i'), 'subject' => $v->subject,
                'checkedIn' => $v->checked_in_at?->format('H:i'), 'open' => $v->status === 'PLANNED' && $v->checked_in_at === null,
            ]),
            'mayLog' => $a !== null && Visits::mayPlan($user) && Account::query()->visibleTo($user)->whereKey($a->id)->exists(),
            'reasons' => Lookup::options(LookupList::UnplannedVisitReason),
        ]);
    }

    public function checkIn(Request $request, string $token): RedirectResponse
    {
        $user = $request->user();
        $a = $this->byToken($user, $token);
        abort_if($a === null, 404);
        $data = $request->validate([
            'activity_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'required_without:activity_id', Lookup::rule(LookupList::UnplannedVisitReason)],
            'lat' => ['nullable', 'numeric'], 'lng' => ['nullable', 'numeric'], 'accuracy' => ['nullable', 'numeric'],
        ]);
        $fix = ['method' => VisitRules::QR, 'lat' => $data['lat'] ?? null, 'lng' => $data['lng'] ?? null, 'accuracy' => $data['accuracy'] ?? null];

        if (! empty($data['activity_id'])) {
            $visit = Activity::where('owner_id', $user->id)->where('account_id', $a->id)->findOrFail($data['activity_id']);
            $this->visits->checkIn($user, $visit, $fix);

            return redirect()->route('activities.show', $visit)->with('status', "Checked in at {$a->name} by its site QR, ".now()->format('H:i').'.');
        }
        abort_unless(Visits::mayPlan($user) && Account::query()->visibleTo($user)->whereKey($a->id)->exists(), 403, 'This hospital is not one of yours.');
        $labels = array_column(Lookup::options(LookupList::UnplannedVisitReason), 'label', 'code');
        $visit = $this->visits->unplanned($user, [...$fix, 'account_id' => $a->id, 'reason' => $data['reason'], 'purpose' => 'Unplanned visit · '.($labels[$data['reason']] ?? $data['reason'])]);

        return redirect()->route('activities.show', $visit)->with('status', "Unplanned visit to {$a->name} logged and checked in by its site QR.");
    }

    private function byToken(User $user, string $token): ?Account
    {
        return Account::where('company', $user->company)->where('site_token', $token)->first();
    }

    /** The owner, their managers, Sales Support and Admin print a hospital's sheet. */
    private function printable(Request $request, int $id): Account
    {
        $user = $request->user();
        $a = Account::query()->visibleTo($user)->findOrFail($id);
        abort_unless(in_array($user->role, [Role::Admin, Role::Support, Role::Rm, Role::Nsm], true) || $a->owner_id === $user->id, 403);

        return $a;
    }
}
