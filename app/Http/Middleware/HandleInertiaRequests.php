<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Navigation;
use App\Domain\Identity\Role;
use App\Domain\Posting\QueueStatus;
use App\Http\Controllers\NotYetPostedController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware;

/**
 * Data every screen receives: the signed-in user, their menu and the current menu entry.
 *
 * The menu is built from the user's role on the server (docs/SPEC.md section 3.2):
 * the browser never decides what a user may open.
 */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $role = $this->role($request);

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $role === null ? null : [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'role' => $role->value,
                    'roleLabel' => $role->label(),
                ],
            ],
            'company' => $request->user()?->company ?? 'HWPL',
            'nav' => $role === null ? [] : $this->menu($role),
            'tabs' => $role === null ? [] : $this->links(Navigation::tabs($role)),
            'menuKey' => $this->menuKey($request),
            'unreadNotifications' => fn () => $role === null ? 0 : $request->user()->unreadNotifications()->count(),
            // a link in the top bar while any of the user's changes have not reached SAP
            'unposted' => fn () => $role === null ? null : NotYetPostedController::visibleTo($request->user())
                ->where('status', '!=', QueueStatus::Posted->value)
                ->selectRaw("COUNT(*) AS total, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed")
                ->first()?->only(['total', 'failed']),
            // pop-up reminders: unread notifications that ask to pop up, newest first (the layout polls for them)
            'popups' => fn () => $role === null ? [] : $request->user()->unreadNotifications()
                ->where('data', 'like', '%"popup":true%')->latest()->limit(3)->get()
                ->map(fn ($n) => ['id' => $n->id, 'title' => $n->data['title'] ?? '', 'body' => $n->data['body'] ?? ''])->all(),
            'flash' => ['status' => $request->session()->get('status'), 'open' => $request->session()->get('open')],
        ];
    }

    /**
     * The user's role once both sign-in factors have passed; null before that.
     */
    private function role(Request $request): ?Role
    {
        $user = $request->user();

        if ($user === null || $request->session()->get(EnsureTwoFactorPassed::SESSION_KEY) !== true) {
            return null;
        }

        return $user->role;
    }

    /**
     * Menu entries with a link to the module's index route once that module exists.
     *
     * @return list<array{key: string, label: string, href: string|null}>
     */
    private function menu(Role $role): array
    {
        return $this->links(Navigation::for($role));
    }

    /**
     * @param  list<array{key: string, label: string}>  $items
     * @return list<array{key: string, label: string, href: string|null}>
     */
    private function links(array $items): array
    {
        return array_map(function (array $item) {
            $route = $item['key'].'.index';

            return [...$item, 'href' => Route::has($route) ? route($route, absolute: false) : null];
        }, $items);
    }

    /**
     * The menu entry the current route belongs to: the part of its name before the first dot.
     */
    private function menuKey(Request $request): ?string
    {
        $name = $request->route()?->getName();

        if ($name === 'coming-soon') {
            return $request->route('key');
        }

        return $name === null ? null : explode('.', $name)[0];
    }
}
