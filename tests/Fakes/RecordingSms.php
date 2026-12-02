<?php

namespace Tests\Fakes;

use App\Sms\SmsFailed;
use App\Sms\SmsSender;

/**
 * Keeps every SMS instead of sending it, so a test can read the code that "arrived".
 */
class RecordingSms implements SmsSender
{
    /** @var list<array{to: string, message: string}> */
    public array $sent = [];

    public bool $fail = false;

    public function send(string $mobile, string $message): void
    {
        if ($this->fail) {
            throw new SmsFailed('provider down');
        }
        $this->sent[] = ['to' => $mobile, 'message' => $message];
    }

    public function lastCode(): ?string
    {
        $last = end($this->sent);

        return $last && preg_match('/^(\d{6}) /', $last['message'], $m) ? $m[1] : null;
    }
}
