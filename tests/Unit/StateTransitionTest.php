<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StateTransitionTest extends TestCase
{
    /** The complete set of legal subscription transitions, written out by hand. */
    private const LEGAL_SUBSCRIPTION_TRANSITIONS = [
        'trialing>active',
        'trialing>cancelled',
        'active>past_due',
        'active>paused',
        'active>cancelled',
        'past_due>active',
        'past_due>cancelled',
        'paused>active',
        'paused>cancelled',
    ];

    /**
     * Every ordered pair of subscription states, including a state to itself.
     *
     * @return iterable<string, array{SubscriptionStatus, SubscriptionStatus}>
     */
    public static function subscriptionStatePairs(): iterable
    {
        foreach (SubscriptionStatus::cases() as $from) {
            foreach (SubscriptionStatus::cases() as $to) {
                yield $from->value.'>'.$to->value => [$from, $to];
            }
        }
    }

    #[DataProvider('subscriptionStatePairs')]
    public function test_subscription_transition_table(SubscriptionStatus $from, SubscriptionStatus $to): void
    {
        $expected = in_array($from->value.'>'.$to->value, self::LEGAL_SUBSCRIPTION_TRANSITIONS, true);

        self::assertSame($expected, $from->canTransitionTo($to));
    }

    public function test_cancelled_is_terminal(): void
    {
        self::assertSame([], SubscriptionStatus::Cancelled->allowedTransitions());
    }

    public function test_only_trialing_and_active_subscriptions_are_billed(): void
    {
        self::assertTrue(SubscriptionStatus::Trialing->isBillable());
        self::assertTrue(SubscriptionStatus::Active->isBillable());
        self::assertFalse(SubscriptionStatus::PastDue->isBillable());
        self::assertFalse(SubscriptionStatus::Paused->isBillable());
        self::assertFalse(SubscriptionStatus::Cancelled->isBillable());
    }

    public function test_invoice_transitions(): void
    {
        self::assertTrue(InvoiceStatus::Draft->canTransitionTo(InvoiceStatus::Open));
        self::assertTrue(InvoiceStatus::Open->canTransitionTo(InvoiceStatus::Paid));
        self::assertTrue(InvoiceStatus::Open->canTransitionTo(InvoiceStatus::Uncollectible));
        self::assertTrue(InvoiceStatus::Uncollectible->canTransitionTo(InvoiceStatus::Paid));

        self::assertFalse(InvoiceStatus::Paid->canTransitionTo(InvoiceStatus::Void));
        self::assertFalse(InvoiceStatus::Paid->canTransitionTo(InvoiceStatus::Open));
        self::assertFalse(InvoiceStatus::Void->canTransitionTo(InvoiceStatus::Paid));
        self::assertFalse(InvoiceStatus::Draft->canTransitionTo(InvoiceStatus::Paid));
    }
}
