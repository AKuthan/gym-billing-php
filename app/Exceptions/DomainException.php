<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A business rule said no. Rendered by the API as a JSON error with a stable code.
 */
abstract class DomainException extends RuntimeException
{
    abstract public function errorCode(): string;

    public function httpStatus(): int
    {
        return 409;
    }
}
