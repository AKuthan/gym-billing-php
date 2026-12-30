<?php

declare(strict_types=1);

namespace App\Exceptions;

final class BillingRuleViolation extends DomainException
{
    public function errorCode(): string
    {
        return 'billing_rule_violation';
    }
}
