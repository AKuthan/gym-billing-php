<?php

declare(strict_types=1);

namespace App\Exceptions;

final class InvalidWebhookSignature extends DomainException
{
    public function errorCode(): string
    {
        return 'invalid_signature';
    }

    public function httpStatus(): int
    {
        return 401;
    }
}
