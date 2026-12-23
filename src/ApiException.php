<?php

namespace Nikba\Nine;

use RuntimeException;

final class ApiException extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason, string $message, public readonly array $errors = [])
    {
        parent::__construct($message, $status);
    }
}
