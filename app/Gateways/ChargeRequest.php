<?php

declare(strict_types=1);

namespace App\Gateways;

use App\ValueObjects\Money;

final readonly class ChargeRequest
{
    public function __construct(
        public string $idempotencyKey,
        public Money $amount,
        public ?string $paymentMethodToken,
        public string $description,
    ) {}
}
