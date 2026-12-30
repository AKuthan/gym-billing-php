<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\Enums\SubscriptionStatus;
use App\Exceptions\IllegalStateTransition;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

/**
 * The only place that changes a subscription's status.
 *
 * The transition table lives on the SubscriptionStatus enum; this class applies
 * a transition, keeps the bookkeeping timestamps in step and refuses anything
 * the table does not allow. Callers hold a row lock on the subscription.
 */
final class SubscriptionStateMachine
{
    public function transition(Subscription $subscription, SubscriptionStatus $to): Subscription
    {
        $from = $subscription->status;

        if (! $from->canTransitionTo($to)) {
            throw IllegalStateTransition::between('subscription', $from, $to);
        }

        $now = CarbonImmutable::now();

        $subscription->status = $to;
        $subscription->paused_at = $to === SubscriptionStatus::Paused ? $now : null;

        if ($to === SubscriptionStatus::Cancelled) {
            $subscription->cancelled_at = $now;
            $subscription->next_billing_at = null;
        }

        $subscription->save();

        return $subscription;
    }
}
