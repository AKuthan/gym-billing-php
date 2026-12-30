<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonImmutable;

enum BillingInterval: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    /**
     * End (exclusive) of a billing period that starts on the given date.
     * Month ends never overflow: 31 Jan + 1 month is 28/29 Feb, not 3 Mar.
     */
    public function advance(CarbonImmutable $from): CarbonImmutable
    {
        return match ($this) {
            self::Monthly => $from->addMonthNoOverflow(),
            self::Yearly => $from->addYearNoOverflow(),
        };
    }
}
