<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\Totp;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    /** RFC 6238 appendix B secret "12345678901234567890" in base32. */
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /**
     * RFC 6238 appendix B, SHA-1, last 6 digits of each 8-digit value.
     *
     * @return array<string, array{int, string}>
     */
    public static function rfcVectors(): array
    {
        return [
            '59' => [59, '287082'],
            '1111111109' => [1111111109, '081804'],
            '1111111111' => [1111111111, '050471'],
            '1234567890' => [1234567890, '005924'],
            '2000000000' => [2000000000, '279037'],
            '20000000000' => [20000000000, '353130'],
        ];
    }

    #[DataProvider('rfcVectors')]
    public function test_codes_match_the_rfc(int $time, string $code): void
    {
        $this->assertSame($code, Totp::code(self::RFC_SECRET, $time));
    }

    public function test_verify_accepts_the_current_code_and_returns_its_step(): void
    {
        $this->assertSame(intdiv(59, 30), Totp::verify(self::RFC_SECRET, '287082', 59));
    }

    public function test_verify_allows_one_step_of_clock_drift_either_side(): void
    {
        $code = Totp::code(self::RFC_SECRET, 1000);
        $this->assertNotNull(Totp::verify(self::RFC_SECRET, $code, 1000 + 30));
        $this->assertNotNull(Totp::verify(self::RFC_SECRET, $code, 1000 - 30));
    }

    public function test_verify_refuses_a_code_two_steps_away(): void
    {
        $code = Totp::code(self::RFC_SECRET, 1000);
        $this->assertNull(Totp::verify(self::RFC_SECRET, $code, 1000 + 60));
    }

    public function test_verify_refuses_a_code_already_used(): void
    {
        $step = Totp::verify(self::RFC_SECRET, '287082', 59);
        $this->assertNull(Totp::verify(self::RFC_SECRET, '287082', 59, $step));
    }

    public function test_verify_ignores_spaces_and_refuses_bad_input(): void
    {
        $this->assertNotNull(Totp::verify(self::RFC_SECRET, '287 082', 59));
        $this->assertNull(Totp::verify(self::RFC_SECRET, '28708', 59));
        $this->assertNull(Totp::verify(self::RFC_SECRET, 'abcdef', 59));
        $this->assertNull(Totp::verify(self::RFC_SECRET, '000000', 59));
    }

    public function test_new_secrets_are_base32_and_round_trip(): void
    {
        $secret = Totp::newSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertSame(20, strlen(Totp::base32Decode($secret)));
        $this->assertSame($secret, Totp::base32Encode(Totp::base32Decode($secret)));
    }

    public function test_a_secret_that_is_not_base32_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Totp::code('not base32!', 59);
    }

    public function test_uri_names_the_issuer_and_account(): void
    {
        $this->assertSame(
            'otpauth://totp/Healthware%20CRM%3Aanand%40example.com?secret=ABC234&issuer=Healthware%20CRM&algorithm=SHA1&digits=6&period=30',
            Totp::uri('ABC234', 'anand@example.com'),
        );
    }
}
