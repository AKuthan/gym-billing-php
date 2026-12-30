<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\ValueObjects\Money;

/**
 * Result of a mid-cycle plan change calculation. Both amounts are net (before VAT).
 */
final readonly class Proration
{
    public function __construct(
        /** Unused part of the old plan, as a positive amount. */
        public Money $credit,
        /** Price of the new plan for the rest of the period. */
        public Money $charge,
        public int $remainingDays,
        public int $totalDays,
    ) {}

    /** Positive: the member owes money. Negative: the member keeps a credit. */
    public function net(): Money
    {
        return $this->charge->minus($this->credit);
    }
}
