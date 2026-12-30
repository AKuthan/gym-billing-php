<?php

declare(strict_types=1);

namespace App\Actions\Subscriptions;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionStateMachine;
use Illuminate\Support\Facades\DB;

final class PauseSubscription
{
    public function __construct(private readonly SubscriptionStateMachine $stateMachine) {}

    public function handle(int $subscriptionId): Subscription
    {
        return DB::transaction(function () use ($subscriptionId): Subscription {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscriptionId);

            return $this->stateMachine->transition($subscription, SubscriptionStatus::Paused);
        });
    }
}
