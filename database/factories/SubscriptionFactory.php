<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SubscriptionStatus;
use App\Models\Club;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A subscription that is active and due for its first invoice today.
 * Member and plan are created in the same club as the subscription.
 *
 * @extends Factory<Subscription>
 */
final class SubscriptionFactory extends Factory
{
    protected $model = Subscription::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'club_id' => Club::factory(),
            'member_id' => fn (array $attributes) => Member::factory()->state(['club_id' => $attributes['club_id']]),
            'plan_id' => fn (array $attributes) => Plan::factory()->state(['club_id' => $attributes['club_id']]),
            'status' => SubscriptionStatus::Active,
            'next_billing_at' => CarbonImmutable::today(),
        ];
    }

    public function status(SubscriptionStatus $status): self
    {
        return $this->state(['status' => $status]);
    }
}
