<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Day-based proration for a plan change in the middle of a billing period.
 *
 * The period is [periodStart, periodEnd): the end date is the first day of the
 * next period. The day of the change already belongs to the new plan.
 *
 *   credit = old price x remaining days / days in period
 *   charge = new price x remaining days / days in period
 *
 * Each amount is rounded half away from zero on its own, so the two invoice
 * lines always add up to the invoice subtotal.
 */
final class ProrationCalculator
{
    public function calculate(
        Money $oldPrice,
        Money $newPrice,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        CarbonImmutable $changeDate,
    ): Proration {
        $periodStart = $periodStart->startOfDay();
        $periodEnd = $periodEnd->startOfDay();
        $changeDate = $changeDate->startOfDay();

        if ($periodEnd->lessThanOrEqualTo($periodStart)) {
            throw new InvalidArgumentException('The billing period must be at least one day long.');
        }

        if ($changeDate->lessThan($periodStart) || $changeDate->greaterThan($periodEnd)) {
            throw new InvalidArgumentException('The change date must lie inside the billing period.');
        }

        $totalDays = (int) $periodStart->diffInDays($periodEnd);
        $remainingDays = (int) $changeDate->diffInDays($periodEnd);

        return new Proration(
            credit: $oldPrice->multipliedByRatio($remainingDays, $totalDays),
            charge: $newPrice->multipliedByRatio($remainingDays, $totalDays),
            remainingDays: $remainingDays,
            totalDays: $totalDays,
        );
    }
}
