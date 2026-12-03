<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\Role;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Models\User;
use App\Services\LoginOtp;
use App\Sms\SmsFailed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff sign-in, first step: email and password (docs/SPEC.md section 3.4).
 * On success a code is sent to the registered mobile.
 */
class LoginController extends Controller
{
    private const ATTEMPTS_PER_MINUTE = 5;

    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request, LoginOtp $otp): RedirectResponse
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

        // Dealers sign in on their own page with a code to their mobile (section 3.4), never here.
        $ok = Auth::validate([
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
        $user = User::where('email', $data['email'])->firstOrFail();

        if (MobileNumber::normalise($user->mobile) === null) {
            throw ValidationException::withMessages([
                'email' => 'No mobile number is registered for you, so the sign-in code cannot be sent. Ask the CRM Admin to add it.',
            ]);
        }

        try {
            // A wait means a code was sent moments ago and is still valid: go to the code screen.
            $otp->send($user, $request->ip());
        } catch (SmsFailed $e) {
            Log::warning('Sign-in code not sent', ['user' => $user->id, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages(['email' => 'The sign-in code could not be sent. Try again in a minute.']);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(EnsureTwoFactorPassed::SESSION_KEY, false);

        return redirect()->route('otp.show');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $dealer = $request->user()?->role === Role::Dealer;
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // the field app's offline copy (Today, Account 360, unsent changes) goes with the session
        return redirect()->route($dealer ? 'dealer.login' : 'login')->header('Clear-Site-Data', '"cache", "storage"');
    }
}
