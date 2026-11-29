<?php

namespace App\Services\Crm;

use RuntimeException;

/** Resend API error. Never carries the API key or recipient addresses. */
class ResendException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status, public readonly bool $retryable = false, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message, $status);
    }
}
