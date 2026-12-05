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
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Dealer sign-in (docs/SPEC.md section 3.4): separate from staff, with a code sent by SMS to
 * the dealer user's registered mobile. The code screen and its rules are the staff ones.
 */
class DealerLoginController extends Controller
{
    private const ATTEMPTS_PER_MINUTE = 5;

    /** Mobiles tried from one address in ten minutes. */
    private const ATTEMPTS_PER_ADDRESS = 15;

    public function create(): Response
    {
        return Inertia::render('Auth/DealerLogin');
    }

    public function store(Request $request, LoginOtp $otp): RedirectResponse
    {
        $data = $request->validate(['mobile' => ['required', 'string', 'max:20']]);
        $mobile = MobileNumber::normalise($data['mobile']);
        $key = 'dealer-login:'.($mobile ?? $data['mobile']).'|'.$request->ip();

        // also per address, so trying many mobiles from one place to find registered ones is slowed down
        $ipKey = 'dealer-login-ip:'.$request->ip();
        foreach ([[$key, self::ATTEMPTS_PER_MINUTE], [$ipKey, self::ATTEMPTS_PER_ADDRESS]] as [$k, $max]) {
            if (RateLimiter::tooManyAttempts($k, $max)) {
                throw ValidationException::withMessages(['mobile' => 'Too many attempts. Try again in '.RateLimiter::availableIn($k).' seconds.']);
            }
        }
        RateLimiter::hit($key, 60);
        RateLimiter::hit($ipKey, 600);

        $user = $mobile === null ? null : User::where('mobile', $mobile)->where('role', Role::Dealer->value)->where('active', true)->whereNotNull('dealer_card_code')->first();
        if ($user === null) {
            throw ValidationException::withMessages(['mobile' => 'This mobile is not registered for the dealer portal. Ask your Healthware contact.']);
        }

        try {
            $otp->send($user, $request->ip());
        } catch (SmsFailed $e) {
            Log::warning('Dealer sign-in code not sent', ['user' => $user->id, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages(['mobile' => 'The sign-in code could not be sent. Try again in a minute.']);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(EnsureTwoFactorPassed::SESSION_KEY, false);

        return redirect()->route('otp.show');
    }
}
