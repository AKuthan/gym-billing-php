<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Subscriptions\CreateSubscription;
use App\Enums\BillingInterval;
use App\Enums\Currency;
use App\Enums\SubscriptionStatus;
use App\Gateways\FakeOutcome;
use App\Models\Club;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Two fictional clubs with plans, members and subscriptions in every state.
 *
 * Nothing is inserted as "already paid": subscriptions are created through the
 * same actions the API uses, so the invoices, payments and dunning state in the
 * demo database are produced by the real billing code.
 *
 * Safe to run more than once: it does nothing if a club already exists.
 */
final class DemoSeeder extends Seeder
{
    public function run(CreateSubscription $createSubscription): void
    {
        if (Club::query()->exists()) {
            $this->command->info('Demo data already present, skipping.');

            return;
        }

        $today = CarbonImmutable::today();

        foreach ($this->clubs() as $definition) {
            $club = Club::query()->create($definition['club']);

            $plans = [];
            foreach ($definition['plans'] as $key => $plan) {
                $plans[$key] = $club->plans()->create([...$plan, 'currency' => $club->currency]);
            }

            // Most members pay without trouble.
            Member::factory()->count(12)->for($club)->create()->each(
                function (Member $member, int $index) use ($createSubscription, $plans, $today): void {
                    $plan = $index % 4 === 0 ? $plans['yearly'] : ($index % 2 === 0 ? $plans['premium'] : $plans['basic']);
                    $createSubscription->handle($member, $plan, $today);
                },
            );

            // One member is still in the trial of the plan that has one.
            $createSubscription->handle(Member::factory()->for($club)->create(), $plans['trial'], $today);

            // Two members whose card fails: their invoices are open and in dunning.
            foreach ([FakeOutcome::CardDeclined, FakeOutcome::InsufficientFunds] as $outcome) {
                $createSubscription->handle(Member::factory()->for($club)->paying($outcome)->create(), $plans['basic'], $today);
            }

            // One member whose subscription is due today but not invoiced yet,
            // so "php artisan billing:run" has something to do.
            Subscription::query()->create([
                'club_id' => $club->id,
                'member_id' => Member::factory()->for($club)->create()->id,
                'plan_id' => $plans['basic']->id,
                'status' => SubscriptionStatus::Active,
                'next_billing_at' => $today,
            ]);

            $token = $club->createToken('demo')->plainTextToken;
            $this->command->info(sprintf('%s (%s) API token: %s', $club->name, $club->slug, $token));
        }
    }

    /**
     * @return list<array{club: array<string, mixed>, plans: array<string, array<string, mixed>>}>
     */
    private function clubs(): array
    {
        return [
            [
                'club' => ['name' => 'Demo Club Northgate', 'slug' => 'demo-northgate', 'currency' => Currency::EUR, 'vat_rate_bps' => 2000],
                'plans' => [
                    'basic' => ['name' => 'Basic Monthly', 'price_amount' => 2900, 'billing_interval' => BillingInterval::Monthly],
                    'premium' => ['name' => 'Premium Monthly', 'price_amount' => 4900, 'billing_interval' => BillingInterval::Monthly],
                    'yearly' => ['name' => 'Basic Yearly', 'price_amount' => 29000, 'billing_interval' => BillingInterval::Yearly],
                    'trial' => ['name' => 'Premium Monthly with 14-day trial', 'price_amount' => 4900, 'billing_interval' => BillingInterval::Monthly, 'trial_days' => 14],
                ],
            ],
            [
                'club' => ['name' => 'Demo Club Harbourside', 'slug' => 'demo-harbourside', 'currency' => Currency::TRY, 'vat_rate_bps' => 1000],
                'plans' => [
                    'basic' => ['name' => 'Standart Aylık', 'price_amount' => 120000, 'billing_interval' => BillingInterval::Monthly],
                    'premium' => ['name' => 'Premium Aylık', 'price_amount' => 190000, 'billing_interval' => BillingInterval::Monthly],
                    'yearly' => ['name' => 'Standart Yıllık', 'price_amount' => 1200000, 'billing_interval' => BillingInterval::Yearly],
                    'trial' => ['name' => 'Premium Aylık, 7 gün deneme', 'price_amount' => 190000, 'billing_interval' => BillingInterval::Monthly, 'trial_days' => 7],
                ],
            ],
        ];
    }
}
