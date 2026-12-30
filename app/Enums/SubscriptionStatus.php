<?php

declare(strict_types=1);

namespace App\Enums;

enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Paused = 'paused';
    case Cancelled = 'cancelled';

    /**
     * The transition table of the subscription state machine.
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Trialing => [self::Active, self::Cancelled],
            self::Active => [self::PastDue, self::Paused, self::Cancelled],
            self::PastDue => [self::Active, self::Cancelled],
            self::Paused => [self::Active, self::Cancelled],
            self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /** Whether the billing run generates invoices for a subscription in this state. */
    public function isBillable(): bool
    {
        return $this === self::Trialing || $this === self::Active;
    }

    /**
     * @return list<self>
     */
    public static function billable(): array
    {
        return [self::Trialing, self::Active];
    }
}
