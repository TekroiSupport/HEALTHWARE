<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every app screen needs both sign-in factors (docs/SPEC.md section 3.4).
 *
 * A user who is deactivated while signed in is signed out on their next request.
 */
class EnsureTwoFactorPassed
{
    public const SESSION_KEY = 'two_factor.passed';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->guest(route('login'));
        }

        if (! $user->active) {
            Auth::logout();
            $request->session()->invalidate();

            return redirect()->route('login');
        }

        if ($request->session()->get(self::SESSION_KEY) !== true) {
            return redirect()->route($user->hasTwoFactor() ? 'two-factor.challenge' : 'two-factor.setup');
        }

        return $next($request);
    }
}
