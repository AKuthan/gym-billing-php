<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Subscriptions\ChangeSubscriptionPlan;
use App\Actions\Subscriptions\CreateSubscription;
use App\Actions\Subscriptions\PlanChangeResult;
use App\Enums\BillingReason;
use App\Enums\Currency;
use App\Enums\InvoiceLineType;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\BillingRuleViolation;
use App\Models\Club;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * All scenarios: subscription starts on 1 March 2026, period [1 Mar, 1 Apr) = 31 days,
 * club VAT 20 %, Basic = 30.00 EUR, Premium = 60.00 EUR.
 */
final class PlanChangeTest extends TestCase
{
    use RefreshDatabase;

    private Club $club;

    private Member $member;

    private Plan $basic;

    private Plan $premium;

    protected function setUp(): void
    {
        parent::setUp();

        $this->club = Club::factory()->create();
        $this->member = Member::factory()->for($this->club)->create();
        $this->basic = Plan::factory()->for($this->club)->create(['name' => 'Basic', 'price_amount' => 3000]);
        $this->premium = Plan::factory()->for($this->club)->create(['name' => 'Premium', 'price_amount' => 6000]);
    }

    public function test_an_upgrade_mid_cycle_invoices_the_prorated_difference(): void
    {
        $subscription = $this->subscribeTo($this->basic);

        $this->travelTo(CarbonImmutable::parse('2026-03-16 14:30:00'));
        $result = $this->changePlan($subscription, $this->premium);

        $invoice = $result->invoice?->refresh();
        self::assertNotNull($invoice);

        // 16 of 31 days remain: credit 3000 x 16/31 = 1548, charge 6000 x 16/31 = 3097.
        self::assertSame(BillingReason::PlanChange, $invoice->billing_reason);
        self::assertSame(
            [
                [InvoiceLineType::ProrationCredit, -1548],
                [InvoiceLineType::ProrationCharge, 3097],
                [InvoiceLineType::Tax, 310],
            ],
            $invoice->lines->map(fn ($line) => [$line->type, $line->amount])->all(),
        );
        self::assertSame(1549, $invoice->subtotal_amount);
        self::assertSame(310, $invoice->tax_amount);
        self::assertSame(1859, $invoice->total_amount);
        self::assertSame(InvoiceStatus::Paid, $invoice->status, 'The difference is collected immediately.');
        self::assertSame('Unused time on Basic (16 of 31 days)', $invoice->lines->first()?->description);

        $subscription->refresh();
        self::assertSame($this->premium->id, $subscription->plan_id);
        self::assertSame('2026-04-01', $subscription->next_billing_at?->toDateString(), 'The billing date does not move.');
        self::assertSame(0, $subscription->credit_amount);
    }

    public function test_the_cycle_after_an_upgrade_is_billed_at_the_new_price(): void
    {
        $subscription = $this->subscribeTo($this->basic);

        $this->travelTo(CarbonImmutable::parse('2026-03-16 09:00:00'));
        $this->changePlan($subscription, $this->premium);

        $this->travelTo(CarbonImmutable::parse('2026-04-01 09:00:00'));
        $this->command('billing:run')->assertSuccessful();

        $invoice = Invoice::query()->orderByDesc('id')->firstOrFail();

        self::assertSame(3, Invoice::query()->count());
        self::assertSame(6000, $invoice->subtotal_amount);
        self::assertSame(7200, $invoice->total_amount);
    }

    public function test_a_downgrade_creates_no_invoice_and_keeps_the_difference_as_credit(): void
    {
        $subscription = $this->subscribeTo($this->premium);

        $this->travelTo(CarbonImmutable::parse('2026-03-16 09:00:00'));
        $result = $this->changePlan($subscription, $this->basic);

        self::assertNull($result->invoice);
        self::assertSame(1, Invoice::query()->count());

        $subscription->refresh();
        self::assertSame($this->basic->id, $subscription->plan_id);
        self::assertSame(1549, $subscription->credit_amount);   // 3097 - 1548
    }

    public function test_credit_from_a_downgrade_reduces_the_next_invoice(): void
    {
        $subscription = $this->subscribeTo($this->premium);

        $this->travelTo(CarbonImmutable::parse('2026-03-16 09:00:00'));
        $this->changePlan($subscription, $this->basic);

        $this->travelTo(CarbonImmutable::parse('2026-04-01 09:00:00'));
        $this->command('billing:run')->assertSuccessful();

        $invoice = Invoice::query()->orderByDesc('id')->firstOrFail();

        self::assertSame(
            [
                [InvoiceLineType::Subscription, 3000],
                [InvoiceLineType::Credit, -1549],
                [InvoiceLineType::Tax, 290],            // 20 % of 1451 = 290.2
            ],
            $invoice->lines->map(fn ($line) => [$line->type, $line->amount])->all(),
        );
        self::assertSame(1451, $invoice->subtotal_amount);
        self::assertSame(1741, $invoice->total_amount);
        self::assertSame(0, $subscription->refresh()->credit_amount);
    }

    public function test_credit_larger_than_the_price_settles_the_invoice_without_a_charge(): void
    {
        $cheap = Plan::factory()->for($this->club)->create(['name' => 'Off-peak', 'price_amount' => 1000]);
        $subscription = $this->subscribeTo($this->premium);

        // 30 of 31 days remain: credit 5806, charge 968, so 4838 stays as credit.
        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00:00'));
        $this->changePlan($subscription, $cheap);
        self::assertSame(4838, $subscription->refresh()->credit_amount);

        $chargesBefore = count($this->gateway()->charges());

        $this->travelTo(CarbonImmutable::parse('2026-04-01 09:00:00'));
        $this->command('billing:run')->assertSuccessful();

        $invoice = Invoice::query()->orderByDesc('id')->firstOrFail();

        self::assertSame(0, $invoice->total_amount);
        self::assertSame(InvoiceStatus::Paid, $invoice->status);
        self::assertNull($invoice->payment);
        self::assertCount($chargesBefore, $this->gateway()->charges(), 'A zero invoice never reaches the gateway.');
        self::assertSame(3838, $subscription->refresh()->credit_amount);
    }

    public function test_changing_to_another_billing_interval_starts_a_new_period(): void
    {
        $yearly = Plan::factory()->for($this->club)->yearly()->create(['price_amount' => 30000]);
        $subscription = $this->subscribeTo($this->basic);

        $this->travelTo(CarbonImmutable::parse('2026-03-16 09:00:00'));
        $invoice = $this->changePlan($subscription, $yearly)->invoice?->refresh();

        self::assertNotNull($invoice);
        self::assertSame(
            [
                [InvoiceLineType::ProrationCredit, -1548],
                [InvoiceLineType::ProrationCharge, 30000],
                [InvoiceLineType::Tax, 5690],           // 20 % of 28452 = 5690.4
            ],
            $invoice->lines->map(fn ($line) => [$line->type, $line->amount])->all(),
        );
        self::assertSame(34142, $invoice->total_amount);

        $subscription->refresh();
        self::assertSame('2026-03-16', $subscription->current_period_start?->toDateString());
        self::assertSame('2027-03-16', $subscription->current_period_end?->toDateString());
        self::assertSame('2027-03-16', $subscription->next_billing_at?->toDateString());
    }

    public function test_during_a_trial_the_plan_is_swapped_without_proration(): void
    {
        $trial = Plan::factory()->for($this->club)->withTrial(14)->create();
        $subscription = $this->subscribeTo($trial);

        $this->travelTo(CarbonImmutable::parse('2026-03-05 09:00:00'));
        $result = $this->changePlan($subscription, $this->premium);

        self::assertNull($result->invoice);
        self::assertSame(0, Invoice::query()->count());

        $subscription->refresh();
        self::assertSame(SubscriptionStatus::Trialing, $subscription->status);
        self::assertSame($this->premium->id, $subscription->plan_id);
        self::assertSame(0, $subscription->credit_amount);
    }

    public function test_a_retry_with_the_same_idempotency_key_does_not_prorate_twice(): void
    {
        $subscription = $this->subscribeTo($this->basic);
        $this->travelTo(CarbonImmutable::parse('2026-03-16 09:00:00'));

        $first = $this->changePlan($subscription, $this->premium, 'request-42');
        $second = $this->changePlan($subscription, $this->premium, 'request-42');

        self::assertNotNull($first->invoice);
        self::assertSame($first->invoice->id, $second->invoice?->id);
        self::assertSame(2, Invoice::query()->count());     // first cycle + one plan change
        self::assertCount(2, $this->gateway()->charges());
    }

    public function test_changing_to_the_current_plan_is_rejected(): void
    {
        $subscription = $this->subscribeTo($this->basic);

        $this->expectException(BillingRuleViolation::class);

        $this->changePlan($subscription, $this->basic);
    }

    public function test_changing_to_a_plan_in_another_currency_is_rejected(): void
    {
        $subscription = $this->subscribeTo($this->basic);
        $dollars = Plan::factory()->for($this->club)->create(['currency' => Currency::USD]);

        $this->expectException(BillingRuleViolation::class);

        $this->changePlan($subscription, $dollars);
    }

    public function test_changing_to_a_plan_of_another_club_is_rejected(): void
    {
        $subscription = $this->subscribeTo($this->basic);
        $foreign = Plan::factory()->create();

        $this->expectException(BillingRuleViolation::class);

        $this->changePlan($subscription, $foreign);
    }

    public function test_the_plan_of_a_cancelled_subscription_cannot_be_changed(): void
    {
        $subscription = Subscription::factory()->status(SubscriptionStatus::Cancelled)->create([
            'club_id' => $this->club->id,
            'member_id' => $this->member->id,
            'plan_id' => $this->basic->id,
        ]);

        $this->expectException(BillingRuleViolation::class);

        $this->changePlan($subscription, $this->premium);
    }

    private function subscribeTo(Plan $plan): Subscription
    {
        return $this->app->make(CreateSubscription::class)->handle($this->member, $plan, CarbonImmutable::today());
    }

    private function changePlan(Subscription $subscription, Plan $plan, ?string $idempotencyKey = null): PlanChangeResult
    {
        return $this->app->make(ChangeSubscriptionPlan::class)
            ->handle($subscription->id, $plan->id, CarbonImmutable::today(), $idempotencyKey);
    }
}
