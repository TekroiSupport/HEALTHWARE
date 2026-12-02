<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Totp;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff sign-in, second factor: a 6-digit code from an authenticator app (docs/SPEC.md section 3.4).
 *
 * The first time, the user scans or types a new secret into the app and confirms it
 * with a code. After that, every sign-in asks for a code.
 */
class TwoFactorController extends Controller
{
    private const PENDING_SECRET = 'two_factor.pending_secret';

    private const ATTEMPTS_PER_MINUTE = 5;

    public function setup(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user->hasTwoFactor()) {
            return redirect()->route('two-factor.challenge');
        }

        $secret = $request->session()->get(self::PENDING_SECRET) ?? Totp::newSecret();
        $request->session()->put(self::PENDING_SECRET, $secret);

        return Inertia::render('Auth/TwoFactorSetup', [
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'uri' => Totp::uri($secret, $user->email),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();
        $secret = $request->session()->get(self::PENDING_SECRET);

        if ($user->hasTwoFactor() || $secret === null) {
            return redirect()->route('two-factor.setup');
        }

        $step = $this->check($request, $user, $secret, null);

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
        ])->save();

        $request->session()->forget(self::PENDING_SECRET);

        return $this->passed($request, $user);
    }

    public function challenge(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->hasTwoFactor()) {
            return redirect()->route('two-factor.setup');
        }

        return Inertia::render('Auth/TwoFactor');
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasTwoFactor()) {
            return redirect()->route('two-factor.setup');
        }

        $step = $this->check($request, $user, $user->two_factor_secret, $user->two_factor_last_step);
        $user->forceFill(['two_factor_last_step' => $step])->save();

        return $this->passed($request, $user);
    }

    /**
     * Validate the code; returns its time step. A used code cannot be used again.
     */
    private function check(Request $request, User $user, string $secret, ?int $lastStep): int
    {
        $data = $request->validate(['code' => ['required', 'string']]);
        $key = 'two-factor:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS_PER_MINUTE)) {
            throw ValidationException::withMessages([
                'code' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        $step = Totp::verify($secret, $data['code'], now()->getTimestamp(), $lastStep);

        if ($step === null) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['code' => 'That code is not correct. Enter the current code from your app.']);
        }

        RateLimiter::clear($key);

        return $step;
    }

    private function passed(Request $request, User $user): RedirectResponse
    {
        $request->session()->regenerate();
        $request->session()->put(EnsureTwoFactorPassed::SESSION_KEY, true);
        $user->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('home.index', absolute: false));
    }
}
