<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BillingInterval;
use App\Enums\Currency;
use App\Models\Club;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Plan>
 */
final class PlanFactory extends Factory
{
    protected $model = Plan::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'club_id' => Club::factory(),
            'name' => 'Standard Monthly',
            'price_amount' => 3000,
            'currency' => Currency::EUR,
            'billing_interval' => BillingInterval::Monthly,
            'trial_days' => 0,
            'is_active' => true,
        ];
    }

    public function yearly(): self
    {
        return $this->state(['billing_interval' => BillingInterval::Yearly, 'name' => 'Standard Yearly']);
    }

    public function withTrial(int $days): self
    {
        return $this->state(['trial_days' => $days]);
    }
}
