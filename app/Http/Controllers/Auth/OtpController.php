<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\OtpResult;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureTwoFactorPassed;
use App\Services\LoginOtp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sign-in, second step: the 6-digit code sent by SMS to the registered mobile
 * (docs/SPEC.md section 3.4).
 */
class OtpController extends Controller
{
    public function __construct(private readonly LoginOtp $otp) {}

    public function show(Request $request): Response
    {
        return Inertia::render('Auth/VerifyCode', [
            'mobile' => MobileNumber::masked($request->user()->mobile),
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $user = $request->user();

        $result = $this->otp->verify($user, $data['code']);

        if ($result !== OtpResult::Ok) {
            throw ValidationException::withMessages(['code' => $result->message()]);
        }

        $request->session()->regenerate();
        $request->session()->put(EnsureTwoFactorPassed::SESSION_KEY, true);
        $user->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('home.index', absolute: false));
    }

    public function resend(Request $request): RedirectResponse
    {
        $wait = $this->otp->send($request->user(), $request->ip());

        if ($wait > 0) {
            throw ValidationException::withMessages(['code' => "Wait {$wait} seconds before asking for a new code."]);
        }

        return back()->with('status', 'A new code has been sent.');
    }
}
