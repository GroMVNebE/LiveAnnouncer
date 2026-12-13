<?php

namespace App\Infrastructure\External;

use RuntimeException;

final class ProviderError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly int $retryAfter = 0)
    {
        parent::__construct($message);
    }

    public function uncertain(): bool
    {
        return $this->status === 0 || $this->status >= 500;
    }
}
