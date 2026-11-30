<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class GoogleDriveLookupException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason = 'lookup_error',
        public readonly ?int $httpStatus = null,
        public readonly bool $transient = true,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus ?? 0, $previous);
    }

    public function isTransient(): bool
    {
        return $this->transient;
    }

    public function httpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
