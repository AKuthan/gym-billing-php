<?php

declare(strict_types=1);

namespace App\Actions\Subscriptions;

use App\Actions\Billing\BillSubscription;
use App\Enums\SubscriptionStatus;
use App\Exceptions\BillingRuleViolation;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

/**
 * Starts a subscription. Plans with trial days start in "trialing" and are
 * first invoiced when the trial ends; all others are invoiced immediately.
 */
final class CreateSubscription
{
    public function __construct(private readonly BillSubscription $billSubscription) {}

    public function handle(Member $member, Plan $plan, CarbonImmutable $startsOn): Subscription
    {
        if ($member->club_id !== $plan->club_id) {
            throw new BillingRuleViolation('Member and plan belong to different clubs.');
        }

        if (! $plan->is_active) {
            throw new BillingRuleViolation('The plan is archived and cannot be subscribed to.');
        }

        $startsOn = $startsOn->startOfDay();
        $trialEndsAt = $plan->trial_days > 0 ? $startsOn->addDays($plan->trial_days) : null;

        $subscription = Subscription::query()->create([
            'club_id' => $member->club_id,
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'status' => $trialEndsAt === null ? SubscriptionStatus::Active : SubscriptionStatus::Trialing,
            'trial_ends_at' => $trialEndsAt,
            'next_billing_at' => $trialEndsAt ?? $startsOn,
        ]);

        $this->billSubscription->handle($subscription->id, CarbonImmutable::today());

        return $subscription->refresh();
    }
}
