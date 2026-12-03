<?php

namespace App\Messaging;

use RuntimeException;

/**
 * The provider refused or could not take a message. Permanent failures are not retried.
 */
class MessageFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = false)
    {
        parent::__construct($message);
    }
}
