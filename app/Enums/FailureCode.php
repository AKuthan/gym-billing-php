<?php

declare(strict_types=1);

namespace App\Enums;

enum FailureCode: string
{
    case CardDeclined = 'card_declined';
    case InsufficientFunds = 'insufficient_funds';
    case Timeout = 'timeout';
}
