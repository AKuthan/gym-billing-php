<?php

declare(strict_types=1);

namespace App\Gateways;

/**
 * What the FakeGateway can be told to do.
 */
enum FakeOutcome: string
{
    case Success = 'success';
    case CardDeclined = 'card_declined';
    case InsufficientFunds = 'insufficient_funds';
    case Timeout = 'timeout';

    /** The magic payment method token that triggers this outcome. */
    public function token(): string
    {
        return 'pm_fake_'.$this->value;
    }

    /** A member without a payment method is declined; an unknown token succeeds. */
    public static function fromToken(?string $token): self
    {
        if ($token === null || $token === '') {
            return self::CardDeclined;
        }

        foreach (self::cases() as $outcome) {
            if ($outcome->token() === $token) {
                return $outcome;
            }
        }

        return self::Success;
    }
}
