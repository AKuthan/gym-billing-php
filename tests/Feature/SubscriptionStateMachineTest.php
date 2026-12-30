<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Exceptions\IllegalStateTransition;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SubscriptionStateMachineTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_legal_transition_is_applied_and_saved(): void
    {
        $subscription = Subscription::factory()->create();

        (new SubscriptionStateMachine)->transition($subscription, SubscriptionStatus::Paused);

        $subscription->refresh();
        self::assertSame(SubscriptionStatus::Paused, $subscription->status);
        self::assertSame('2026-03-01 09:00:00', $subscription->paused_at?->toDateTimeString());
    }

    public function test_leaving_paused_clears_the_pause_timestamp(): void
    {
        $subscription = Subscription::factory()->create();
        $machine = new SubscriptionStateMachine;

        $machine->transition($subscription, SubscriptionStatus::Paused);
        $machine->transition($subscription, SubscriptionStatus::Active);

        self::assertNull($subscription->refresh()->paused_at);
    }

    public function test_cancelling_records_when_and_stops_billing(): void
    {
        $subscription = Subscription::factory()->create();

        (new SubscriptionStateMachine)->transition($subscription, SubscriptionStatus::Cancelled);

        $subscription->refresh();
        self::assertSame(SubscriptionStatus::Cancelled, $subscription->status);
        self::assertNotNull($subscription->cancelled_at);
        self::assertNull($subscription->next_billing_at);
    }

    /**
     * @return iterable<string, array{SubscriptionStatus, SubscriptionStatus}>
     */
    public static function illegalTransitions(): iterable
    {
        yield 'cancelled cannot be revived' => [SubscriptionStatus::Cancelled, SubscriptionStatus::Active];
        yield 'cancelled cannot be paused' => [SubscriptionStatus::Cancelled, SubscriptionStatus::Paused];
        yield 'a trial cannot be paused' => [SubscriptionStatus::Trialing, SubscriptionStatus::Paused];
        yield 'a trial cannot go past due' => [SubscriptionStatus::Trialing, SubscriptionStatus::PastDue];
        yield 'paused cannot go past due' => [SubscriptionStatus::Paused, SubscriptionStatus::PastDue];
        yield 'past due cannot be paused' => [SubscriptionStatus::PastDue, SubscriptionStatus::Paused];
        yield 'active cannot go back to trialing' => [SubscriptionStatus::Active, SubscriptionStatus::Trialing];
        yield 'active to active is not a transition' => [SubscriptionStatus::Active, SubscriptionStatus::Active];
    }

    #[DataProvider('illegalTransitions')]
    public function test_an_illegal_transition_is_rejected_and_nothing_changes(SubscriptionStatus $from, SubscriptionStatus $to): void
    {
        $subscription = Subscription::factory()->status($from)->create();

        try {
            (new SubscriptionStateMachine)->transition($subscription, $to);
            self::fail('The transition should have been rejected.');
        } catch (IllegalStateTransition $exception) {
            self::assertSame('illegal_state_transition', $exception->errorCode());
            self::assertSame(409, $exception->httpStatus());
            self::assertStringContainsString($from->value, $exception->getMessage());
        }

        self::assertSame($from, $subscription->refresh()->status);
    }
}
