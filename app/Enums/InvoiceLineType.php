<?php

declare(strict_types=1);

namespace App\Enums;

enum InvoiceLineType: string
{
    case Subscription = 'subscription';
    case ProrationCredit = 'proration_credit';
    case ProrationCharge = 'proration_charge';
    case Credit = 'credit';
    case Tax = 'tax';
}
