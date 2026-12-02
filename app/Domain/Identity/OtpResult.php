<?php

namespace App\Domain\Identity;

enum OtpResult
{
    case Ok;
    case Wrong;
    case Expired;
    case TooManyAttempts;
    case Used;

    /**
     * What the person sees.
     */
    public function message(): string
    {
        return match ($this) {
            self::Ok => '',
            self::Wrong => 'That code is not correct. Check the SMS and try again.',
            self::Expired => 'That code has expired. Send a new one.',
            self::TooManyAttempts => 'Too many wrong codes. Send a new one.',
            self::Used => 'That code was already used. Send a new one.',
        };
    }
}
