<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\InvoiceLineType;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * A line that is about to be written to an invoice.
 */
final readonly class DraftLine
{
    public function __construct(
        public InvoiceLineType $type,
        public string $description,
        public Money $amount,
        public ?int $planId = null,
        public ?CarbonImmutable $periodStart = null,
        public ?CarbonImmutable $periodEnd = null,
    ) {}
}
