<?php

namespace App\Http\Controllers;

use App\Domain\Identity\Role;
use App\Domain\Messaging\MessageRules;
use App\Models\MessageTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "My notifications" (docs/SPEC.md section 17): each person chooses whether their notifications
 * also come by email and WhatsApp. The app always shows them.
 */
class MyNotificationsController extends Controller
{
    public function show(Request $request): Response
    {
        $u = $request->user();

        return Inertia::render('Notifications/Settings', [
            'email' => ['on' => (bool) $u->notify_email, 'address' => MessageRules::email($u->email), 'available' => true],
            'whatsapp' => [
                'on' => (bool) $u->notify_whatsapp, 'address' => MessageRules::mobile($u->mobile),
                'available' => MessageTemplate::active($u->company, MessageRules::STAFF_TEMPLATE) !== null,
            ],
            'digest' => ['on' => (bool) $u->digest, 'time' => config('crm.digest_time'), 'available' => ! in_array($u->role, [Role::Admin, Role::Dealer], true)],
            'recent' => $u->notifications()->latest()->limit(20)->get()->map(fn ($n) => [
                'id' => $n->id, 'title' => $n->data['title'] ?? '', 'body' => $n->data['body'] ?? '',
                'when' => $n->created_at->format('j M, H:i'), 'read' => $n->read_at !== null,
            ]),
        ]);
    }

    /**
     * The daily digest on or off (Home's "Daily digest" button and this page).
     */
    public function digest(Request $request): RedirectResponse
    {
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];
        $request->user()->update(['digest' => $on]);

        return back()->with('status', $on ? 'Daily digest on: each morning at '.config('crm.digest_time').'.' : 'Daily digest off.');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'boolean'], 'whatsapp' => ['required', 'boolean']]);
        $u = $request->user();
        if ($data['email'] && MessageRules::email($u->email) === null) {
            return back()->withErrors(['email' => 'Your user has no valid email address. Ask Admin to correct it.']);
        }
        if ($data['whatsapp'] && MessageRules::mobile($u->mobile) === null) {
            return back()->withErrors(['whatsapp' => 'Your user has no valid mobile number. Ask Admin to correct it.']);
        }
        $u->update(['notify_email' => $data['email'], 'notify_whatsapp' => $data['whatsapp']]);

        return back()->with('status', 'Saved.');
    }
}
