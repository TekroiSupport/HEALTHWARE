<?php

namespace App\Domain\Identity;

use InvalidArgumentException;

/**
 * Time-based one-time codes (RFC 6238, SHA-1, 6 digits, 30-second steps), the
 * second sign-in factor for staff (docs/SPEC.md section 3.4). Works with any
 * authenticator app.
 *
 * Pure: the caller passes the time, so tests and the server agree on it.
 */
final class Totp
{
    private const STEP = 30;

    private const DIGITS = 6;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * A new random secret, base32, 160 bits.
     */
    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /**
     * The code for a secret at a Unix time.
     */
    public static function code(string $secret, int $time): string
    {
        return self::hotp(self::base32Decode($secret), intdiv($time, self::STEP));
    }

    /**
     * Whether the code is valid at the time, allowing one step either side for clock drift.
     *
     * Returns the matched step so the caller can refuse a code that was already used
     * (pass it back as $lastUsedStep); null when the code does not match.
     */
    public static function verify(string $secret, string $code, int $time, ?int $lastUsedStep = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! preg_match('/^\d{'.self::DIGITS.'}$/', $code)) {
            return null;
        }

        $key = self::base32Decode($secret);
        $now = intdiv($time, self::STEP);

        foreach ([$now, $now - 1, $now + 1] as $step) {
            if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                continue;
            }
            if (hash_equals(self::hotp($key, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * The otpauth:// address an authenticator app reads (as text or a QR code).
     */
    public static function uri(string $secret, string $account, string $issuer = 'Healthware CRM'): string
    {
        return 'otpauth://totp/'.rawurlencode($issuer.':'.$account)
            .'?secret='.$secret.'&issuer='.rawurlencode($issuer)
            .'&algorithm=SHA1&digits='.self::DIGITS.'&period='.self::STEP;
    }

    private static function hotp(string $key, int $counter): string
    {
        $hash = hash_hmac('sha1', pack('J', $counter), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $secret): string
    {
        $secret = strtoupper(rtrim(preg_replace('/\s+/', '', $secret) ?? '', '='));

        if ($secret === '' || strspn($secret, self::ALPHABET) !== strlen($secret)) {
            throw new InvalidArgumentException('Secret is not base32.');
        }

        $bits = '';
        foreach (str_split($secret) as $char) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
