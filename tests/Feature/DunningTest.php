<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Billing\BillSubscription;
use App\Actions\Billing\VoidInvoice;
use App\Actions\Payments\AttemptInvoicePayment;
use App\Enums\FailureCode;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Gateways\FakeOutcome;
use App\Jobs\CollectInvoicePayment;
use App\Models\Club;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\PaymentAttempt;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The queue is faked here so every attempt is run explicitly, at a chosen time.
 * Schedule under test: retries 1, 3 and 7 days after the first attempt.
 */
final class DunningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_issuing_an_invoice_queues_the_first_payment_attempt(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::Success);

        self::assertSame(InvoiceStatus::Open, $invoice->status);
        Queue::assertPushed(
            CollectInvoicePayment::class,
            fn (CollectInvoicePayment $job) => $job->invoiceId === $invoice->id && $job->attemptNumber === 1,
        );
    }

    public function test_a_successful_first_attempt_pays_the_invoice(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::Success);

        $attempt = $this->attempt($invoice, 1);

        self::assertSame(PaymentAttemptStatus::Succeeded, $attempt?->status);

        $invoice->refresh();
        self::assertSame(InvoiceStatus::Paid, $invoice->status);
        self::assertSame('2026-03-01 09:00:00', $invoice->paid_at?->toDateTimeString());
        self::assertNull($invoice->next_attempt_at);
        self::assertSame(PaymentStatus::Succeeded, $invoice->payment?->status);
        self::assertSame(3600, $invoice->payment->amount);
        self::assertNotNull($invoice->payment->gateway_reference);
        Queue::assertPushed(CollectInvoicePayment::class, 1);
    }

    public function test_step_1_a_failed_first_attempt_schedules_a_retry_on_day_1(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);

        $attempt = $this->attempt($invoice, 1);

        self::assertSame(PaymentAttemptStatus::Failed, $attempt?->status);
        self::assertSame(FailureCode::CardDeclined, $attempt->failure_code);

        $invoice->refresh();
        self::assertSame(InvoiceStatus::Open, $invoice->status);
        self::assertSame(1, $invoice->attempt_count);
        self::assertSame('2026-03-02 09:00:00', $invoice->next_attempt_at?->toDateTimeString());
        self::assertSame(PaymentStatus::Pending, $invoice->payment?->status);
        self::assertSame(SubscriptionStatus::Active, $invoice->subscription->status);
        $this->assertRetryQueued($invoice, 2, '2026-03-02 09:00:00');
    }

    public function test_step_2_a_failed_day_1_retry_schedules_the_next_one_on_day_3(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::InsufficientFunds);
        $this->failAttempts($invoice, 1);

        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00:00'));
        $attempt = $this->attempt($invoice, 2);

        self::assertSame(FailureCode::InsufficientFunds, $attempt?->failure_code);

        $invoice->refresh();
        self::assertSame(InvoiceStatus::Open, $invoice->status);
        self::assertSame(2, $invoice->attempt_count);
        self::assertSame('2026-03-04 09:00:00', $invoice->next_attempt_at?->toDateTimeString());
        self::assertSame(SubscriptionStatus::Active, $invoice->subscription->status);
        $this->assertRetryQueued($invoice, 3, '2026-03-04 09:00:00');
    }

    public function test_step_3_a_failed_day_3_retry_schedules_the_last_one_on_day_7(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);
        $this->failAttempts($invoice, 2);

        $this->travelTo(CarbonImmutable::parse('2026-03-04 09:00:00'));
        $this->attempt($invoice, 3);

        $invoice->refresh();
        self::assertSame(InvoiceStatus::Open, $invoice->status);
        self::assertSame(3, $invoice->attempt_count);
        self::assertSame('2026-03-08 09:00:00', $invoice->next_attempt_at?->toDateTimeString());
        self::assertSame(SubscriptionStatus::Active, $invoice->subscription->status);
        $this->assertRetryQueued($invoice, 4, '2026-03-08 09:00:00');
    }

    public function test_step_4_a_failed_day_7_retry_makes_the_invoice_uncollectible_and_the_subscription_past_due(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);
        $this->failAttempts($invoice, 3);

        $this->travelTo(CarbonImmutable::parse('2026-03-08 09:00:00'));
        $this->attempt($invoice, 4);

        $invoice->refresh();
        self::assertSame(InvoiceStatus::Uncollectible, $invoice->status);
        self::assertSame(4, $invoice->attempt_count);
        self::assertNull($invoice->next_attempt_at);
        self::assertSame(PaymentStatus::Failed, $invoice->payment?->status);
        self::assertSame(SubscriptionStatus::PastDue, $invoice->subscription->status);

        self::assertSame(
            [PaymentAttemptStatus::Failed, PaymentAttemptStatus::Failed, PaymentAttemptStatus::Failed, PaymentAttemptStatus::Failed],
            PaymentAttempt::query()->orderBy('attempt_number')->get()->map(fn (PaymentAttempt $a) => $a->status)->all(),
        );
        self::assertCount(4, $this->gateway()->charges());
        Queue::assertNotPushed(CollectInvoicePayment::class, fn (CollectInvoicePayment $job) => $job->attemptNumber === 5);
    }

    public function test_a_past_due_subscription_is_not_invoiced_again(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);
        $this->failAttempts($invoice, 3);
        $this->travelTo(CarbonImmutable::parse('2026-03-08 09:00:00'));
        $this->attempt($invoice, 4);

        $this->travelTo(CarbonImmutable::parse('2026-04-01 09:00:00'));
        $this->command('billing:run')->assertSuccessful();

        self::assertSame(1, Invoice::query()->count());
    }

    public function test_a_retry_that_succeeds_pays_the_invoice_and_ends_dunning(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::Success);
        $this->gateway()->willRespond(FakeOutcome::CardDeclined, FakeOutcome::InsufficientFunds);
        $this->failAttempts($invoice, 2);

        $this->travelTo(CarbonImmutable::parse('2026-03-04 09:00:00'));
        $attempt = $this->attempt($invoice, 3);

        self::assertSame(PaymentAttemptStatus::Succeeded, $attempt?->status);

        $invoice->refresh();
        self::assertSame(InvoiceStatus::Paid, $invoice->status);
        self::assertNull($invoice->next_attempt_at);
        self::assertSame(PaymentStatus::Succeeded, $invoice->payment?->status);
        self::assertSame(SubscriptionStatus::Active, $invoice->subscription->status);
        Queue::assertNotPushed(CollectInvoicePayment::class, fn (CollectInvoicePayment $job) => $job->attemptNumber === 4);
    }

    public function test_a_gateway_timeout_counts_as_a_failed_attempt(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::Timeout);

        $attempt = $this->attempt($invoice, 1);

        self::assertSame(PaymentAttemptStatus::Failed, $attempt?->status);
        self::assertSame(FailureCode::Timeout, $attempt->failure_code);
        self::assertSame('2026-03-02 09:00:00', $invoice->refresh()->next_attempt_at?->toDateTimeString());
    }

    public function test_a_duplicate_job_for_the_same_attempt_does_not_charge_twice(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);

        self::assertNotNull($this->attempt($invoice, 1));
        self::assertNull($this->attempt($invoice, 1));

        self::assertSame(1, PaymentAttempt::query()->count());
        self::assertCount(1, $this->gateway()->charges());
    }

    public function test_a_retry_that_fires_before_it_is_due_is_dropped(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);
        $this->failAttempts($invoice, 1);

        $this->travelTo(CarbonImmutable::parse('2026-03-02 08:59:59'));

        self::assertNull($this->attempt($invoice, 2));
        self::assertSame(1, PaymentAttempt::query()->count());
    }

    public function test_an_attempt_that_skips_ahead_is_dropped(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);

        self::assertNull($this->attempt($invoice, 3));
        self::assertSame(0, PaymentAttempt::query()->count());
    }

    public function test_voiding_the_invoice_stops_dunning(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);
        $this->failAttempts($invoice, 1);

        $this->app->make(VoidInvoice::class)->handle($invoice->id);

        $this->travelTo(CarbonImmutable::parse('2026-03-02 09:00:00'));

        self::assertNull($this->attempt($invoice, 2));
        self::assertSame(InvoiceStatus::Void, $invoice->refresh()->status);
        self::assertCount(1, $this->gateway()->charges());
    }

    public function test_the_sweeper_redispatches_retries_that_are_due(): void
    {
        $invoice = $this->issueInvoice(FakeOutcome::CardDeclined);
        $this->failAttempts($invoice, 1);

        $this->command('billing:retry-due')->expectsOutputToContain('0 payment retry job(s)')->assertSuccessful();

        $this->travelTo(CarbonImmutable::parse('2026-03-02 10:00:00'));
        $this->command('billing:retry-due')->expectsOutputToContain('1 payment retry job(s)')->assertSuccessful();

        // One delayed job from the failed attempt plus one from the sweeper.
        Queue::assertPushed(
            CollectInvoicePayment::class,
            fn (CollectInvoicePayment $job) => $job->invoiceId === $invoice->id && $job->attemptNumber === 2 && $job->delay === null,
        );
    }

    private function issueInvoice(FakeOutcome $memberPays): Invoice
    {
        $club = Club::factory()->create();
        $member = Member::factory()->for($club)->paying($memberPays)->create();
        $subscription = Subscription::factory()->create(['club_id' => $club->id, 'member_id' => $member->id]);

        $invoice = $this->app->make(BillSubscription::class)->handle($subscription->id, CarbonImmutable::today());

        self::assertNotNull($invoice);

        return $invoice;
    }

    private function attempt(Invoice $invoice, int $attemptNumber): ?PaymentAttempt
    {
        return $this->app->make(AttemptInvoicePayment::class)->handle($invoice->id, $attemptNumber);
    }

    /** Run the first $count attempts, each on its scheduled day, and let them fail. */
    private function failAttempts(Invoice $invoice, int $count): void
    {
        $days = [0, 1, 3, 7];

        for ($number = 1; $number <= $count; $number++) {
            $this->travelTo(CarbonImmutable::parse(self::NOW)->addDays($days[$number - 1]));

            $attempt = $this->attempt($invoice, $number);

            self::assertSame(PaymentAttemptStatus::Failed, $attempt?->status);
        }
    }

    private function assertRetryQueued(Invoice $invoice, int $attemptNumber, string $at): void
    {
        Queue::assertPushed(
            CollectInvoicePayment::class,
            fn (CollectInvoicePayment $job) => $job->invoiceId === $invoice->id
                && $job->attemptNumber === $attemptNumber
                && $job->delay instanceof DateTimeInterface
                && $job->delay->format('Y-m-d H:i:s') === $at,
        );
    }
}
