<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * ISO 4217 currencies the service bills in. All of them use two minor digits.
 */
enum Currency: string
{
    case EUR = 'EUR';
    case USD = 'USD';
    case TRY = 'TRY';

    public function minorUnitDigits(): int
    {
        return 2;
    }
}
