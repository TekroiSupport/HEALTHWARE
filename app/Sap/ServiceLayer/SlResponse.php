<?php

namespace App\Sap\ServiceLayer;

/**
 * A Service Layer answer: HTTP status and decoded body.
 */
final class SlResponse
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
        public readonly ?string $location = null,
    ) {}

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * SAP's own error text, exactly as SAP sent it. Version 1 nests it under
     * error.message.value; version 2 puts it in error.message.
     */
    public function errorMessage(): string
    {
        $message = $this->body['error']['message'] ?? null;

        if (is_array($message)) {
            $message = $message['value'] ?? null;
        }

        return is_string($message) && $message !== ''
            ? $message
            : "SAP answered with HTTP {$this->status} and no message.";
    }
}
