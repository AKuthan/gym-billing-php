<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Billing\BillSubscription;
use App\Actions\Subscriptions\CreateSubscription;
use App\Enums\BillingReason;
use App\Enums\InvoiceLineType;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Gateways\FakeOutcome;
use App\Models\Club;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class BillingRunTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_invoices_a_due_subscription_with_vat_as_a_separate_line(): void
    {
        $subscription = Subscription::factory()->create();   // 30.00 EUR monthly, club VAT 20 %

        $this->command('billing:run')->assertSuccessful();

        $invoice = Invoice::query()->sole();

        self::assertSame('INV-000001', $invoice->number);
        self::assertSame(BillingReason::SubscriptionCycle, $invoice->billing_reason);
        self::assertSame(3000, $invoice->subtotal_amount);
        self::assertSame(600, $invoice->tax_amount);
        self::assertSame(3600, $invoice->total_amount);
        self::assertSame(2000, $invoice->tax_rate_bps);
        self::assertSame('2026-03-01', $invoice->period_start->toDateString());
        self::assertSame('2026-04-01', $invoice->period_end->toDateString());

        self::assertSame(
            [[InvoiceLineType::Subscription, 3000], [InvoiceLineType::Tax, 600]],
            $invoice->lines->map(fn ($line) => [$line->type, $line->amount])->all(),
        );
        self::assertSame('VAT 20%', $invoice->lines->last()?->description);

        // The default test member pays successfully and the queue runs inline.
        self::assertSame(InvoiceStatus::Paid, $invoice->status);

        $subscription->refresh();
        self::assertSame('2026-03-01', $subscription->current_period_start?->toDateString());
        self::assertSame('2026-04-01', $subscription->current_period_end?->toDateString());
        self::assertSame('2026-04-01', $subscription->next_billing_at?->toDateString());
    }

    public function test_running_twice_on_the_same_day_creates_no_duplicate_invoices(): void
    {
        Subscription::factory()->count(3)->create();

        $this->command('billing:run')->assertSuccessful();
        $this->command('billing:run')->assertSuccessful();
        $this->command('billing:run', ['--date' => '2026-03-01'])->assertSuccessful();

        self::assertSame(3, Invoice::query()->count());
        self::assertCount(3, $this->gateway()->charges());
    }

    public function test_billing_the_same_subscription_again_is_a_no_op(): void
    {
        $subscription = Subscription::factory()->create();
        $bill = $this->app->make(BillSubscription::class);

        self::assertNotNull($bill->handle($subscription->id, CarbonImmutable::today()));
        self::assertNull($bill->handle($subscription->id, CarbonImmutable::today()));

        self::assertSame(1, Invoice::query()->count());
    }

    public function test_an_existing_idempotency_key_stops_a_second_invoice_even_if_the_subscription_was_not_advanced(): void
    {
        $subscription = Subscription::factory()->create();

        Invoice::factory()->create([
            'subscription_id' => $subscription->id,
            'idempotency_key' => BillSubscription::idempotencyKey($subscription->id, CarbonImmutable::today()),
        ]);

        self::assertNull($this->app->make(BillSubscription::class)->handle($subscription->id, CarbonImmutable::today()));
        self::assertSame(1, Invoice::query()->count());
    }

    public function test_the_database_refuses_a_second_cycle_invoice_for_the_same_period(): void
    {
        $invoice = Invoice::factory()->create();

        try {
            // Nested transaction = savepoint, so the failed insert does not poison the test's transaction.
            DB::transaction(fn () => Invoice::factory()->create([
                'subscription_id' => $invoice->subscription_id,
                'period_start' => $invoice->period_start,
            ]));
            self::fail('The unique index should have rejected the duplicate cycle invoice.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(1, Invoice::query()->count());
        }

        // A plan-change invoice may share the period start; only cycle invoices are unique per period.
        Invoice::factory()->create([
            'subscription_id' => $invoice->subscription_id,
            'period_start' => $invoice->period_start,
            'billing_reason' => BillingReason::PlanChange,
        ]);

        self::assertSame(2, Invoice::query()->count());
    }

    public function test_the_database_refuses_a_duplicate_idempotency_key(): void
    {
        $invoice = Invoice::factory()->create();

        $this->expectException(UniqueConstraintViolationException::class);

        Invoice::factory()->create(['idempotency_key' => $invoice->idempotency_key]);
    }

    public function test_the_next_run_bills_the_next_period_with_the_next_number(): void
    {
        Subscription::factory()->create();

        $this->command('billing:run')->assertSuccessful();

        $this->travelTo(CarbonImmutable::parse('2026-03-31 09:00:00'));
        $this->command('billing:run')->assertSuccessful();
        self::assertSame(1, Invoice::query()->count(), 'Nothing is due the day before renewal.');

        $this->travelTo(CarbonImmutable::parse('2026-04-01 09:00:00'));
        $this->command('billing:run')->assertSuccessful();

        $second = Invoice::query()->orderByDesc('id')->firstOrFail();

        self::assertSame(2, Invoice::query()->count());
        self::assertSame('INV-000002', $second->number);
        self::assertSame('2026-04-01', $second->period_start->toDateString());
        self::assertSame('2026-05-01', $second->period_end->toDateString());
    }

    public function test_invoice_numbers_are_sequential_per_club(): void
    {
        $first = Subscription::factory()->create();
        $second = Subscription::factory()->create();
        Subscription::factory()->create(['club_id' => $first->club_id]);

        $this->command('billing:run')->assertSuccessful();

        self::assertSame(
            ['INV-000001', 'INV-000002'],
            Invoice::query()->where('club_id', $first->club_id)->orderBy('id')->pluck('number')->all(),
        );
        self::assertSame(
            ['INV-000001'],
            Invoice::query()->where('club_id', $second->club_id)->pluck('number')->all(),
        );
    }

    public function test_a_trial_is_not_billed_until_it_ends_and_then_becomes_active(): void
    {
        $club = Club::factory()->create();
        $plan = Plan::factory()->for($club)->withTrial(14)->create();
        $member = Member::factory()->for($club)->create();

        $subscription = $this->app->make(CreateSubscription::class)->handle($member, $plan, CarbonImmutable::today());

        self::assertSame(SubscriptionStatus::Trialing, $subscription->status);
        self::assertSame('2026-03-15', $subscription->trial_ends_at?->toDateString());

        $this->command('billing:run')->assertSuccessful();
        self::assertSame(0, Invoice::query()->count());

        $this->travelTo(CarbonImmutable::parse('2026-03-15 09:00:00'));
        $this->command('billing:run')->assertSuccessful();

        $invoice = Invoice::query()->sole();
        $subscription->refresh();

        self::assertSame(SubscriptionStatus::Active, $subscription->status);
        self::assertSame('2026-03-15', $invoice->period_start->toDateString());
        self::assertSame('2026-04-15', $invoice->period_end->toDateString());
    }

    /**
     * @return iterable<string, array{SubscriptionStatus}>
     */
    public static function statesThatAreNotBilled(): iterable
    {
        yield 'paused' => [SubscriptionStatus::Paused];
        yield 'past due' => [SubscriptionStatus::PastDue];
        yield 'cancelled' => [SubscriptionStatus::Cancelled];
    }

    #[DataProvider('statesThatAreNotBilled')]
    public function test_subscriptions_that_are_not_running_are_skipped(SubscriptionStatus $status): void
    {
        Subscription::factory()->status($status)->create();

        $this->command('billing:run')->assertSuccessful();

        self::assertSame(0, Invoice::query()->count());
    }

    public function test_a_subscription_due_in_the_future_is_skipped(): void
    {
        Subscription::factory()->create(['next_billing_at' => '2026-03-02']);

        $this->command('billing:run')->assertSuccessful();

        self::assertSame(0, Invoice::query()->count());
    }

    public function test_a_period_starting_on_the_31st_ends_on_the_last_day_of_a_shorter_month(): void
    {
        Subscription::factory()->create(['next_billing_at' => '2026-01-31']);

        $this->command('billing:run', ['--date' => '2026-01-31'])->assertSuccessful();

        $invoice = Invoice::query()->sole();

        self::assertSame('2026-01-31', $invoice->period_start->toDateString());
        self::assertSame('2026-02-28', $invoice->period_end->toDateString());
    }

    public function test_a_club_without_vat_gets_no_tax_line(): void
    {
        $club = Club::factory()->create(['vat_rate_bps' => 0]);
        Subscription::factory()->create(['club_id' => $club->id]);

        $this->command('billing:run')->assertSuccessful();

        $invoice = Invoice::query()->sole();

        self::assertSame(0, $invoice->tax_amount);
        self::assertSame(3000, $invoice->total_amount);
        self::assertSame([InvoiceLineType::Subscription], $invoice->lines->pluck('type')->all());
    }

    public function test_a_declined_first_charge_leaves_the_invoice_open_and_schedules_a_retry(): void
    {
        $club = Club::factory()->create();
        $member = Member::factory()->for($club)->paying(FakeOutcome::CardDeclined)->create();
        Subscription::factory()->create(['club_id' => $club->id, 'member_id' => $member->id]);

        $this->command('billing:run')->assertSuccessful();

        $invoice = Invoice::query()->sole();

        self::assertSame(InvoiceStatus::Open, $invoice->status);
        self::assertSame(1, $invoice->attempt_count);
        self::assertSame('2026-03-02 09:00:00', $invoice->next_attempt_at?->toDateTimeString());
    }

    public function test_an_invalid_date_option_is_rejected(): void
    {
        $this->command('billing:run', ['--date' => 'tomorrow'])->assertFailed();
    }
}
