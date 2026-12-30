<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Billing\BillSubscription;
use App\Actions\Webhooks\ProcessGatewayEvent;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\WebhookEventStatus;
use App\Exceptions\WebhookNotReady;
use App\Gateways\FakeOutcome;
use App\Jobs\ProcessWebhookEvent;
use App\Models\Club;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\PaymentAttempt;
use App\Models\Subscription;
use App\Models\WebhookEvent;
use App\Services\Payments\DunningSchedule;
use App\Services\Webhooks\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Starting point of most tests: an open invoice whose first attempt timed out,
 * so we recorded it as failed without knowing what the gateway really did.
 */
final class WebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_request_with_a_wrong_signature_is_rejected_and_nothing_is_stored(): void
    {
        $attempt = $this->timedOutAttempt();
        $forged = (new WebhookSignature('not-the-real-secret'))->sign('{}', CarbonImmutable::now()->getTimestamp());

        $response = $this->postSignedWebhook($this->event('evt_1', 'payment.succeeded', $attempt), $forged);

        $response->assertStatus(401)->assertJsonPath('error.code', 'invalid_signature');
        self::assertSame(0, WebhookEvent::query()->count());
        self::assertSame(InvoiceStatus::Open, Invoice::query()->sole()->status);
    }

    public function test_a_request_without_a_signature_is_rejected(): void
    {
        $this->postJson('/api/v1/webhooks/gateway', ['id' => 'evt_1', 'type' => 'payment.succeeded'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'invalid_signature');

        self::assertSame(0, WebhookEvent::query()->count());
    }

    public function test_a_valid_signature_for_a_different_body_is_rejected(): void
    {
        $attempt = $this->timedOutAttempt();
        $signatureOfOtherBody = $this->app->make(WebhookSignature::class)
            ->sign('{"id":"evt_other"}', CarbonImmutable::now()->getTimestamp());

        $this->postSignedWebhook($this->event('evt_1', 'payment.succeeded', $attempt), $signatureOfOtherBody)
            ->assertStatus(401);

        self::assertSame(0, WebhookEvent::query()->count());
    }

    public function test_a_replayed_request_with_an_old_timestamp_is_rejected(): void
    {
        $payload = $this->event('evt_1', 'payment.succeeded', $this->timedOutAttempt());
        $oldSignature = $this->app->make(WebhookSignature::class)->sign(
            json_encode($payload, JSON_THROW_ON_ERROR),
            CarbonImmutable::now()->subMinutes(10)->getTimestamp(),
        );

        $this->postSignedWebhook($payload, $oldSignature)->assertStatus(401);

        self::assertSame(0, WebhookEvent::query()->count());
    }

    public function test_an_event_is_stored_first_and_processed_on_the_queue(): void
    {
        $attempt = $this->timedOutAttempt();
        Queue::fake();

        $this->postSignedWebhook($this->event('evt_1', 'payment.succeeded', $attempt))
            ->assertStatus(202)
            ->assertExactJson(['received' => true, 'duplicate' => false]);

        $event = WebhookEvent::query()->sole();

        // Stored and acknowledged, but not applied yet: that is the queue's job.
        self::assertSame(WebhookEventStatus::Received, $event->status);
        self::assertSame('evt_1', $event->gateway_event_id);
        self::assertSame('payment.succeeded', $event->type);
        self::assertSame($attempt->idempotency_key, $event->payload['data']['idempotency_key'] ?? null);
        self::assertSame(InvoiceStatus::Open, Invoice::query()->sole()->status);
        Queue::assertPushed(ProcessWebhookEvent::class, fn (ProcessWebhookEvent $job) => $job->webhookEventId === $event->id);
    }

    public function test_a_payment_succeeded_event_pays_the_invoice(): void
    {
        $attempt = $this->timedOutAttempt();

        $this->postSignedWebhook($this->event('evt_1', 'payment.succeeded', $attempt))->assertStatus(202);

        $event = WebhookEvent::query()->sole();
        $invoice = Invoice::query()->sole();

        self::assertSame(WebhookEventStatus::Processed, $event->status);
        self::assertNotNull($event->processed_at);
        self::assertSame(PaymentAttemptStatus::Succeeded, $attempt->refresh()->status);
        self::assertSame(InvoiceStatus::Paid, $invoice->status);
        self::assertNull($invoice->next_attempt_at, 'The pending dunning retry is cancelled.');
        self::assertSame('fake_ch_from_webhook', $invoice->payment?->gateway_reference);
    }

    public function test_a_duplicate_event_is_acknowledged_but_ignored(): void
    {
        $attempt = $this->timedOutAttempt();
        Queue::fake();

        $payload = $this->event('evt_1', 'payment.succeeded', $attempt);

        $this->postSignedWebhook($payload)->assertStatus(202)->assertJsonPath('duplicate', false);
        $this->postSignedWebhook($payload)->assertStatus(200)->assertJsonPath('duplicate', true);
        $this->postSignedWebhook($payload)->assertStatus(200)->assertJsonPath('duplicate', true);

        self::assertSame(1, WebhookEvent::query()->count());
        Queue::assertPushed(ProcessWebhookEvent::class, 1);
    }

    public function test_processing_the_same_stored_event_twice_applies_it_once(): void
    {
        $attempt = $this->timedOutAttempt();

        $this->postSignedWebhook($this->event('evt_1', 'payment.succeeded', $attempt))->assertStatus(202);

        $event = WebhookEvent::query()->sole();
        $processedAt = $event->processed_at;

        $this->travel(5)->minutes();
        $this->app->make(ProcessGatewayEvent::class)->handle($event->id);

        self::assertEquals($processedAt, $event->refresh()->processed_at);
        self::assertSame(WebhookEventStatus::Processed, $event->status);
    }

    public function test_out_of_order_a_failure_that_arrives_after_the_success_is_ignored(): void
    {
        $attempt = $this->timedOutAttempt();

        // The gateway sent "failed" at 09:01 and "succeeded" at 09:05, but they arrive the other way round.
        $this->postSignedWebhook($this->event('evt_success', 'payment.succeeded', $attempt, '2026-03-01T09:05:00Z'))->assertStatus(202);
        $this->postSignedWebhook($this->event('evt_failure', 'payment.failed', $attempt, '2026-03-01T09:01:00Z'))->assertStatus(202);

        self::assertSame(WebhookEventStatus::Processed, WebhookEvent::query()->where('gateway_event_id', 'evt_success')->sole()->status);
        self::assertSame(WebhookEventStatus::Ignored, WebhookEvent::query()->where('gateway_event_id', 'evt_failure')->sole()->status);
        self::assertSame(PaymentAttemptStatus::Succeeded, $attempt->refresh()->status);
        self::assertNull($attempt->failure_code);
        self::assertSame(InvoiceStatus::Paid, Invoice::query()->sole()->status);
    }

    public function test_out_of_order_a_failure_for_an_attempt_we_already_failed_changes_nothing(): void
    {
        $attempt = $this->timedOutAttempt();
        $retryAt = Invoice::query()->sole()->next_attempt_at;

        $this->postSignedWebhook($this->event('evt_1', 'payment.failed', $attempt))->assertStatus(202);

        $invoice = Invoice::query()->sole();

        self::assertSame(WebhookEventStatus::Ignored, WebhookEvent::query()->sole()->status);
        self::assertSame(InvoiceStatus::Open, $invoice->status);
        self::assertSame(1, $invoice->attempt_count);
        self::assertEquals($retryAt, $invoice->next_attempt_at, 'Dunning is not restarted or advanced.');
    }

    public function test_out_of_order_a_late_success_settles_an_invoice_dunning_already_gave_up_on(): void
    {
        // No retries: the first failure is final.
        $this->app->instance(DunningSchedule::class, new DunningSchedule([]));
        $attempt = $this->timedOutAttempt();

        $invoice = Invoice::query()->sole();
        self::assertSame(InvoiceStatus::Uncollectible, $invoice->status);
        self::assertSame(SubscriptionStatus::PastDue, $invoice->subscription->status);

        $this->postSignedWebhook($this->event('evt_1', 'payment.succeeded', $attempt))->assertStatus(202);

        $invoice->refresh();
        self::assertSame(InvoiceStatus::Paid, $invoice->status);
        self::assertSame(SubscriptionStatus::Active, $invoice->subscription->refresh()->status);
    }

    public function test_a_success_for_a_voided_invoice_does_not_resurrect_it(): void
    {
        $attempt = $this->timedOutAttempt();
        $invoice = Invoice::query()->sole();
        $invoice->status = InvoiceStatus::Void;
        $invoice->save();

        $this->postSignedWebhook($this->event('evt_1', 'payment.succeeded', $attempt))->assertStatus(202);

        self::assertSame(InvoiceStatus::Void, $invoice->refresh()->status);
        self::assertSame(PaymentAttemptStatus::Succeeded, $attempt->refresh()->status);
    }

    public function test_a_success_event_with_the_wrong_amount_is_not_applied(): void
    {
        $attempt = $this->timedOutAttempt();
        $payload = $this->event('evt_1', 'payment.succeeded', $attempt);
        $payload['data']['amount'] = 1;

        $this->postSignedWebhook($payload)->assertStatus(202);

        $event = WebhookEvent::query()->sole();

        self::assertSame(WebhookEventStatus::Failed, $event->status);
        self::assertSame('Amount or currency does not match the payment.', $event->error);
        self::assertSame(InvoiceStatus::Open, Invoice::query()->sole()->status);
    }

    public function test_an_unknown_event_type_is_stored_and_ignored(): void
    {
        $this->postSignedWebhook([
            'id' => 'evt_1',
            'type' => 'customer.updated',
            'occurred_at' => '2026-03-01T09:00:00Z',
            'data' => ['anything' => true],
        ])->assertStatus(202);

        self::assertSame(WebhookEventStatus::Ignored, WebhookEvent::query()->sole()->status);
    }

    public function test_an_event_without_the_required_envelope_is_a_validation_error(): void
    {
        $this->postSignedWebhook(['type' => 'payment.succeeded'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['details' => ['id', 'occurred_at', 'data']]]);

        self::assertSame(0, WebhookEvent::query()->count());
    }

    public function test_an_event_that_overtakes_our_own_commit_is_retried_and_finally_marked_failed(): void
    {
        Queue::fake();

        $this->postSignedWebhook([
            'id' => 'evt_1',
            'type' => 'payment.succeeded',
            'occurred_at' => '2026-03-01T09:00:00Z',
            'data' => ['idempotency_key' => 'inv:999:attempt:1', 'amount' => 3600, 'currency' => 'EUR'],
        ])->assertStatus(202);

        $event = WebhookEvent::query()->sole();

        try {
            $this->app->make(ProcessGatewayEvent::class)->handle($event->id);
            self::fail('Processing should ask for a retry.');
        } catch (WebhookNotReady) {
            // The exception rolls the transaction back, so the event is still waiting.
            self::assertSame(WebhookEventStatus::Received, $event->refresh()->status);
        }

        // What the queue does once all tries are used up.
        (new ProcessWebhookEvent($event->id))->failed(new WebhookNotReady('No payment attempt yet.'));

        $event->refresh();
        self::assertSame(WebhookEventStatus::Failed, $event->status);
        self::assertSame('No payment attempt yet.', $event->error);
    }

    private function timedOutAttempt(): PaymentAttempt
    {
        $club = Club::factory()->create();
        $member = Member::factory()->for($club)->paying(FakeOutcome::Timeout)->create();
        $subscription = Subscription::factory()->create(['club_id' => $club->id, 'member_id' => $member->id]);

        // The queue runs inline, so the first attempt has already happened when this returns.
        $this->app->make(BillSubscription::class)->handle($subscription->id, CarbonImmutable::today());

        $attempt = PaymentAttempt::query()->sole();

        self::assertSame(PaymentAttemptStatus::Failed, $attempt->status);

        return $attempt;
    }

    /**
     * @return array{id: string, type: string, occurred_at: string, data: array<string, mixed>}
     */
    private function event(string $id, string $type, PaymentAttempt $attempt, string $occurredAt = '2026-03-01T09:02:00Z'): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'occurred_at' => $occurredAt,
            'data' => [
                'idempotency_key' => $attempt->idempotency_key,
                'gateway_reference' => 'fake_ch_from_webhook',
                'amount' => 3600,
                'currency' => 'EUR',
                'failure_code' => $type === 'payment.failed' ? 'card_declined' : null,
            ],
        ];
    }
}
