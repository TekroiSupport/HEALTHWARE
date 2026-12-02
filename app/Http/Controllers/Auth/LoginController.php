<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTwoFactorPassed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff sign-in, first factor: email and password (docs/SPEC.md section 3.4).
 */
class LoginController extends Controller
{
    private const ATTEMPTS_PER_MINUTE = 5;

    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $key = 'login:'.Str::lower($data['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS_PER_MINUTE)) {
            throw ValidationException::withMessages([
                'email' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        // Dealers sign in through their own portal (section 3.4), never here.
        $ok = Auth::attempt([
            'email' => $data['email'],
            'password' => $data['password'],
            'active' => true,
            fn ($query) => $query->where('role', '!=', 'DEALER'),
        ]);

        if (! $ok) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['email' => 'Email or password is not correct.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put(EnsureTwoFactorPassed::SESSION_KEY, false);

        $user = $request->user();

        return redirect()->route($user->hasTwoFactor() ? 'two-factor.challenge' : 'two-factor.setup');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
