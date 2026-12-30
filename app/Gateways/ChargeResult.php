<?php

declare(strict_types=1);

namespace App\Gateways;

use App\Enums\FailureCode;

final readonly class ChargeResult
{
    private function __construct(
        public bool $succeeded,
        public ?string $gatewayReference,
        public ?FailureCode $failureCode,
    ) {}

    public static function succeeded(string $gatewayReference): self
    {
        return new self(true, $gatewayReference, null);
    }

    public static function failed(FailureCode $failureCode, ?string $gatewayReference = null): self
    {
        return new self(false, $gatewayReference, $failureCode);
    }
}
