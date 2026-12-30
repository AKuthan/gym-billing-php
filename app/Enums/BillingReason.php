<?php

declare(strict_types=1);

namespace App\Enums;

enum BillingReason: string
{
    case SubscriptionCycle = 'subscription_cycle';
    case PlanChange = 'plan_change';
}
