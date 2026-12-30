<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Enums\FailureCode;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatus;
use App\Gateways\ChargeRequest;
use App\Gateways\GatewayTimeout;
use App\Gateways\PaymentGateway;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Services\Payments\PaymentOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Runs one payment attempt for an invoice: the first charge or a dunning retry.
 *
 * Three steps, on purpose:
 *  1. short transaction: lock the invoice, check the attempt is still wanted,
 *     write the attempt as "pending";
 *  2. call the gateway with no transaction and no lock held, because a slow
 *     provider must never block the billing run or a webhook;
 *  3. short transaction: record the outcome (RecordPaymentOutcome).
 *
 * Safe to run twice for the same attempt number: the second run finds the
 * invoice's attempt counter already moved on and does nothing.
 */
final class AttemptInvoicePayment
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly RecordPaymentOutcome $recordOutcome,
    ) {}

    public function handle(int $invoiceId, int $attemptNumber): ?PaymentAttempt
    {
        $prepared = DB::transaction(fn (): ?array => $this->begin($invoiceId, $attemptNumber));

        if ($prepared === null) {
            return null;
        }

        [$attempt, $request] = $prepared;

        try {
            $result = $this->gateway->charge($request);

            $outcome = $result->succeeded
                ? PaymentOutcome::succeeded($result->gatewayReference, CarbonImmutable::now())
                : PaymentOutcome::failed(
                    $result->failureCode ?? FailureCode::CardDeclined,
                    $result->gatewayReference,
                    CarbonImmutable::now(),
                );
        } catch (GatewayTimeout) {
            // The charge may or may not have gone through. Count it as failed and
            // let dunning retry; if a "succeeded" webhook turns up later it wins.
            $outcome = PaymentOutcome::failed(FailureCode::Timeout, null, CarbonImmutable::now());
        }

        $this->recordOutcome->handle($attempt->id, $outcome);

        return $attempt->refresh();
    }

    /**
     * @return array{PaymentAttempt, ChargeRequest}|null
     */
    private function begin(int $invoiceId, int $attemptNumber): ?array
    {
        $invoice = Invoice::query()->lockForUpdate()->find($invoiceId);

        if ($invoice === null || $invoice->status !== InvoiceStatus::Open) {
            return null;
        }

        $idempotencyKey = PaymentAttempt::idempotencyKeyFor($invoice->id, $attemptNumber);
        $attempt = PaymentAttempt::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($attempt !== null) {
            // The attempt already exists. If it has an outcome this job is a duplicate.
            // If it is still pending, a worker died between step 1 and step 3: ask the
            // gateway again. The idempotency key makes that safe.
            if ($attempt->status !== PaymentAttemptStatus::Pending) {
                return null;
            }
        } else {
            // Stale job: an earlier attempt has not run yet, or a later one already has.
            if ($attemptNumber !== $invoice->attempt_count + 1) {
                return null;
            }

            // A retry that fires early is dropped; the sweeper dispatches it again when it is due.
            if ($attemptNumber > 1 && ($invoice->next_attempt_at === null || $invoice->next_attempt_at->isFuture())) {
                return null;
            }

            $payment = Payment::query()->firstOrCreate(
                ['invoice_id' => $invoice->id],
                [
                    'club_id' => $invoice->club_id,
                    'amount' => $invoice->total_amount,
                    'currency' => $invoice->currency,
                    'status' => PaymentStatus::Pending,
                ],
            );

            $attempt = PaymentAttempt::query()->create([
                'payment_id' => $payment->id,
                'attempt_number' => $attemptNumber,
                'status' => PaymentAttemptStatus::Pending,
                'idempotency_key' => $idempotencyKey,
                'attempted_at' => CarbonImmutable::now(),
            ]);

            $invoice->attempt_count = $attemptNumber;
            $invoice->next_attempt_at = null;
            $invoice->save();
        }

        $request = new ChargeRequest(
            idempotencyKey: $attempt->idempotency_key,
            amount: $invoice->total(),
            paymentMethodToken: $invoice->member->payment_method_token,
            description: sprintf('Invoice %s', $invoice->number),
        );

        return [$attempt, $request];
    }
}
