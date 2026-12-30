<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\FailureCode;
use Carbon\CarbonImmutable;

/**
 * The result of one payment attempt, whoever reported it: the synchronous
 * gateway call or a webhook.
 */
final readonly class PaymentOutcome
{
    private function __construct(
        public bool $succeeded,
        public ?FailureCode $failureCode,
        public ?string $gatewayReference,
        public CarbonImmutable $occurredAt,
    ) {}

    public static function succeeded(?string $gatewayReference, CarbonImmutable $occurredAt): self
    {
        return new self(true, null, $gatewayReference, $occurredAt);
    }

    public static function failed(FailureCode $failureCode, ?string $gatewayReference, CarbonImmutable $occurredAt): self
    {
        return new self(false, $failureCode, $gatewayReference, $occurredAt);
    }
}
