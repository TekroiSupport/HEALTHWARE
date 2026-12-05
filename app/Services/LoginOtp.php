<?php

namespace App\Services;

use App\Domain\Identity\OtpPolicy;
use App\Domain\Identity\OtpResult;
use App\Models\User;
use App\Sms\SmsSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Sends and checks the sign-in code (docs/SPEC.md section 3.4).
 */
final class LoginOtp
{
    public function __construct(private readonly SmsSender $sms) {}

    /**
     * Send a new code unless the resend rules say wait. Returns the seconds to
     * wait (0 when sent). An earlier unused code stops working.
     */
    public function send(User $user, ?string $ip): int
    {
        $now = now()->getTimestamp();
        $sentAt = DB::table('login_otps')
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subHour())
            ->pluck('created_at')
            ->map(fn ($t) => strtotime((string) $t))
            ->all();

        $can = OtpPolicy::canSend($sentAt, $now);
        if (! $can['allowed']) {
            return $can['waitSeconds'];
        }

        $code = OtpPolicy::newCode();

        DB::transaction(function () use ($user, $code, $ip) {
            DB::table('login_otps')->where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
            DB::table('login_otps')->insert([
                'user_id' => $user->id,
                'code_hash' => Hash::make($code),
                'ip' => $ip,
                'created_at' => now(),
            ]);
        });

        // Text must match the template registered on DLT once a provider is chosen.
        $this->sms->send(
            $user->mobile,
            "{$code} is your Healthware CRM sign-in code. It is valid for 5 minutes. Do not share it with anyone. - HWPL",
        );

        return 0;
    }

    /**
     * Check the code against the latest one sent. A right code is used up; a wrong one counts an attempt.
     */
    public function verify(User $user, string $entered): OtpResult
    {
        $row = DB::table('login_otps')->where('user_id', $user->id)->orderByDesc('id')->first();

        if ($row === null) {
            return OtpResult::Expired;
        }

        $result = OtpPolicy::check(
            $entered,
            $row->code_hash,
            strtotime((string) $row->created_at),
            (int) $row->attempts,
            $row->used_at !== null,
            now()->getTimestamp(),
        );

        // conditional updates, so two requests at once can neither use a code twice nor go past the attempts allowed
        if ($result === OtpResult::Ok) {
            $taken = DB::table('login_otps')->where('id', $row->id)->whereNull('used_at')->where('attempts', '<', OtpPolicy::MAX_ATTEMPTS)->update(['used_at' => now()]);
            if ($taken === 0) {
                return OtpResult::Used;
            }
        } elseif ($result === OtpResult::Wrong) {
            DB::table('login_otps')->where('id', $row->id)->where('attempts', '<', OtpPolicy::MAX_ATTEMPTS)->increment('attempts');
        }

        return $result;
    }
}
