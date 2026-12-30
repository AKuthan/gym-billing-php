<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Actions\Payments\RecordPaymentOutcome;
use App\Enums\FailureCode;
use App\Enums\WebhookEventStatus;
use App\Exceptions\WebhookNotReady;
use App\Models\PaymentAttempt;
use App\Models\WebhookEvent;
use App\Services\Payments\PaymentOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Step two of webhook handling, run by the queue: apply a stored event.
 *
 * The event row is locked and its status checked first, so a job that is
 * delivered twice applies the event once. What "apply" means for payments,
 * including events that arrive late or in the wrong order, is decided in
 * RecordPaymentOutcome.
 */
final class ProcessGatewayEvent
{
    public const PAYMENT_SUCCEEDED = 'payment.succeeded';

    public const PAYMENT_FAILED = 'payment.failed';

    public function __construct(private readonly RecordPaymentOutcome $recordOutcome) {}

    public function handle(int $eventId): void
    {
        DB::transaction(function () use ($eventId): void {
            $event = WebhookEvent::query()->lockForUpdate()->find($eventId);

            if ($event === null || $event->status !== WebhookEventStatus::Received) {
                return;
            }

            [$status, $error] = match ($event->type) {
                self::PAYMENT_SUCCEEDED, self::PAYMENT_FAILED => $this->applyPaymentEvent($event),
                default => [WebhookEventStatus::Ignored, null],
            };

            $event->status = $status;
            $event->error = $error;
            $event->processed_at = CarbonImmutable::now();
            $event->save();
        });
    }

    /**
     * @return array{WebhookEventStatus, string|null}
     */
    private function applyPaymentEvent(WebhookEvent $event): array
    {
        $data = $event->payload['data'] ?? null;
        $idempotencyKey = is_array($data) ? ($data['idempotency_key'] ?? null) : null;

        if (! is_array($data) || ! is_string($idempotencyKey) || $idempotencyKey === '') {
            return [WebhookEventStatus::Failed, 'The event has no data.idempotency_key.'];
        }

        $attempt = PaymentAttempt::query()->with('payment')->where('idempotency_key', $idempotencyKey)->first();

        if ($attempt === null) {
            throw new WebhookNotReady(sprintf('No payment attempt with key "%s" yet.', $idempotencyKey));
        }

        $reference = is_string($data['gateway_reference'] ?? null) ? $data['gateway_reference'] : null;

        if ($event->type === self::PAYMENT_FAILED) {
            $failureCode = is_string($data['failure_code'] ?? null) ? FailureCode::tryFrom($data['failure_code']) : null;
            $outcome = PaymentOutcome::failed($failureCode ?? FailureCode::CardDeclined, $reference, $event->occurred_at);
        } else {
            // Never trust "succeeded" for a different amount than the one we asked for.
            $payment = $attempt->payment;

            if (($data['amount'] ?? null) !== $payment->amount || ($data['currency'] ?? null) !== $payment->currency->value) {
                return [WebhookEventStatus::Failed, 'Amount or currency does not match the payment.'];
            }

            $outcome = PaymentOutcome::succeeded($reference, $event->occurred_at);
        }

        $changed = $this->recordOutcome->handle($attempt->id, $outcome);

        return [$changed ? WebhookEventStatus::Processed : WebhookEventStatus::Ignored, null];
    }
}
