<?php

namespace Tests\Unit\Domain;

use App\Domain\Identity\MobileNumber;
use App\Domain\Identity\OtpPolicy;
use App\Domain\Identity\OtpResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OtpTest extends TestCase
{
    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function mobiles(): array
    {
        return [
            'plain' => ['9848012345', '+919848012345'],
            'spaces' => ['98480 12345', '+919848012345'],
            'country code' => ['+91 98480-12345', '+919848012345'],
            'country code no plus' => ['919848012345', '+919848012345'],
            'trunk zero' => ['09848012345', '+919848012345'],
            'international zero' => ['091 9848012345', '+919848012345'],
            'starts with 6' => ['6000000000', '+916000000000'],
            'starts with 5' => ['5848012345', null],
            'landline' => ['040 2345 6789', null],
            'nine digits' => ['984801234', null],
            'letters' => ['98480abcde', null],
            'empty' => ['', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('mobiles')]
    public function test_mobile_numbers(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, MobileNumber::normalise($input));
    }

    public function test_mobile_is_masked_on_screen(): void
    {
        $this->assertSame('+91 98480 12345', MobileNumber::display('+919848012345'));
        $this->assertNull(MobileNumber::display(null));
        $this->assertSame('+91 ••••• ••345', MobileNumber::masked('+919848012345'));
    }

    public function test_codes_are_six_digits_and_keep_leading_zeros(): void
    {
        $this->assertSame('000042', OtpPolicy::newCode(fn () => 42));
        $this->assertSame('999999', OtpPolicy::newCode(fn ($min, $max) => $max));
        $this->assertMatchesRegularExpression('/^\d{6}$/', OtpPolicy::newCode());
    }

    public function test_first_code_can_always_be_sent(): void
    {
        $this->assertSame(['allowed' => true, 'waitSeconds' => 0], OtpPolicy::canSend([], 1000));
    }

    public function test_resend_waits_thirty_seconds(): void
    {
        $this->assertSame(['allowed' => false, 'waitSeconds' => 20], OtpPolicy::canSend([990], 1000));
        $this->assertTrue(OtpPolicy::canSend([970], 1000)['allowed']);
    }

    public function test_at_most_five_codes_an_hour(): void
    {
        $now = 10000;
        $sent = [$now - 3000, $now - 2000, $now - 1000, $now - 500, $now - 100];
        $this->assertSame(['allowed' => false, 'waitSeconds' => 600], OtpPolicy::canSend($sent, $now));

        // the oldest falls out of the hour
        $this->assertTrue(OtpPolicy::canSend($sent, $now + 601)['allowed']);
        // codes older than an hour do not count
        $this->assertTrue(OtpPolicy::canSend([$now - 9000, $now - 8000, $now - 7000, $now - 6000, $now - 5000], $now)['allowed']);
    }

    private function check(string $entered, int $sentAt = 1000, int $attempts = 0, bool $used = false, int $now = 1100): OtpResult
    {
        return OtpPolicy::check($entered, password_hash('123456', PASSWORD_BCRYPT, ['cost' => 4]), $sentAt, $attempts, $used, $now);
    }

    public function test_right_code_within_five_minutes(): void
    {
        $this->assertSame(OtpResult::Ok, $this->check('123456'));
        $this->assertSame(OtpResult::Ok, $this->check(' 123 456 '));
        $this->assertSame(OtpResult::Ok, $this->check('123456', now: 1000 + 299));
    }

    public function test_wrong_code(): void
    {
        $this->assertSame(OtpResult::Wrong, $this->check('123457'));
        $this->assertSame(OtpResult::Wrong, $this->check('12345'));
        $this->assertSame(OtpResult::Wrong, $this->check('abcdef'));
    }

    public function test_expired_after_five_minutes(): void
    {
        $this->assertSame(OtpResult::Expired, $this->check('123456', now: 1000 + 300));
    }

    public function test_locked_after_five_wrong_entries(): void
    {
        $this->assertSame(OtpResult::Ok, $this->check('123456', attempts: 4));
        $this->assertSame(OtpResult::TooManyAttempts, $this->check('123456', attempts: 5));
    }

    public function test_a_code_works_once(): void
    {
        $this->assertSame(OtpResult::Used, $this->check('123456', used: true));
    }

    public function test_every_failure_has_a_message(): void
    {
        foreach ([OtpResult::Wrong, OtpResult::Expired, OtpResult::TooManyAttempts, OtpResult::Used] as $result) {
            $this->assertNotSame('', $result->message());
        }
    }
}
