<?php

declare(strict_types=1);

namespace App\Actions\Subscriptions;

use App\Enums\SubscriptionStatus;
use App\Exceptions\IllegalStateTransition;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionStateMachine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ResumeSubscription
{
    public function __construct(private readonly SubscriptionStateMachine $stateMachine) {}

    public function handle(int $subscriptionId): Subscription
    {
        return DB::transaction(function () use ($subscriptionId): Subscription {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscriptionId);

            // past_due -> active is also a legal transition, but only a payment may take it.
            if ($subscription->status !== SubscriptionStatus::Paused) {
                throw IllegalStateTransition::between('subscription', $subscription->status, SubscriptionStatus::Active);
            }

            $this->stateMachine->transition($subscription, SubscriptionStatus::Active);

            // Billing dates that passed during the pause are not billed retroactively.
            $today = CarbonImmutable::today();

            if ($subscription->next_billing_at !== null && $subscription->next_billing_at->lessThan($today)) {
                $subscription->next_billing_at = $today;
                $subscription->save();
            }

            return $subscription;
        });
    }
}
