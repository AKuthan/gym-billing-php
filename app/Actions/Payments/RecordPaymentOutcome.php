<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\CollectInvoicePayment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\Subscription;
use App\Services\Payments\DunningSchedule;
use App\Services\Payments\PaymentOutcome;
use App\Services\Subscriptions\SubscriptionStateMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies the result of a payment attempt to the attempt, payment, invoice and
 * subscription. The single writer for payment results: the synchronous gateway
 * answer and the gateway webhooks both end up here.
 *
 * Safe against duplicates and out-of-order delivery:
 *  - success is final: nothing changes an attempt that has succeeded;
 *  - a second failure for a failed attempt is a no-op;
 *  - success after failure (a late webhook for a charge we counted as timed out)
 *    wins and settles the invoice, even if dunning already gave up on it;
 *  - a failure only drives dunning if it belongs to the invoice's latest attempt.
 *
 * Everything happens under a lock on the invoice row, which is the same lock
 * the payment job, "void" and "cancel" take.
 */
final class RecordPaymentOutcome
{
    public function __construct(
        private readonly DunningSchedule $schedule,
        private readonly SubscriptionStateMachine $stateMachine,
    ) {}

    /**
     * @return bool true if the outcome changed anything, false if it was a duplicate or stale.
     */
    public function handle(int $attemptId, PaymentOutcome $outcome): bool
    {
        return DB::transaction(function () use ($attemptId, $outcome): bool {
            $invoiceId = Payment::query()
                ->whereIn('id', PaymentAttempt::query()->select('payment_id')->where('id', $attemptId))
                ->value('invoice_id');

            if (! is_int($invoiceId)) {
                return false;
            }

            // Lock order: invoice -> payment rows -> subscription.
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);
            $attempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attemptId);
            $payment = Payment::query()->lockForUpdate()->findOrFail($attempt->payment_id);

            if ($attempt->status === PaymentAttemptStatus::Succeeded) {
                return false;
            }

            if (! $outcome->succeeded && $attempt->status === PaymentAttemptStatus::Failed) {
                return false;
            }

            $attempt->status = $outcome->succeeded ? PaymentAttemptStatus::Succeeded : PaymentAttemptStatus::Failed;
            $attempt->failure_code = $outcome->failureCode;
            $attempt->gateway_reference = $outcome->gatewayReference ?? $attempt->gateway_reference;
            $attempt->resolved_at = $outcome->occurredAt;
            $attempt->save();

            if ($outcome->succeeded) {
                $this->settle($invoice, $payment, $attempt, $outcome);

                return true;
            }

            // A failure of an older attempt, or on an invoice that is no longer
            // being collected, is recorded on the attempt and goes no further.
            if ($invoice->status === InvoiceStatus::Open && $attempt->attempt_number === $invoice->attempt_count) {
                $this->scheduleRetryOrGiveUp($invoice, $payment, $attempt);
            }

            return true;
        });
    }

    private function settle(Invoice $invoice, Payment $payment, PaymentAttempt $attempt, PaymentOutcome $outcome): void
    {
        if (! $invoice->status->canTransitionTo(InvoiceStatus::Paid)) {
            // Money arrived for an invoice that was voided (or paid by another attempt).
            // Refunds are out of scope, so make it loud for a human.
            Log::warning('Payment succeeded for an invoice that can no longer be paid.', [
                'invoice_id' => $invoice->id,
                'invoice_status' => $invoice->status->value,
                'attempt_id' => $attempt->id,
            ]);

            return;
        }

        $invoice->status = InvoiceStatus::Paid;
        $invoice->paid_at = $outcome->occurredAt;
        $invoice->next_attempt_at = null;
        $invoice->save();

        $payment->status = PaymentStatus::Succeeded;
        $payment->gateway_reference = $attempt->gateway_reference;
        $payment->paid_at = $outcome->occurredAt;
        $payment->save();

        $subscription = Subscription::query()->lockForUpdate()->find($invoice->subscription_id);

        if ($subscription !== null && $subscription->status === SubscriptionStatus::PastDue) {
            $this->stateMachine->transition($subscription, SubscriptionStatus::Active);
        }
    }

    private function scheduleRetryOrGiveUp(Invoice $invoice, Payment $payment, PaymentAttempt $attempt): void
    {
        $firstAttemptAt = $attempt->attempt_number === 1
            ? $attempt->attempted_at
            : PaymentAttempt::query()
                ->where('payment_id', $payment->id)
                ->where('attempt_number', 1)
                ->firstOrFail()
                ->attempted_at;

        $retryAt = $this->schedule->retryAt($firstAttemptAt, $attempt->attempt_number);

        if ($retryAt !== null) {
            $invoice->next_attempt_at = $retryAt;
            $invoice->save();

            CollectInvoicePayment::dispatch($invoice->id, $attempt->attempt_number + 1)->delay($retryAt);

            return;
        }

        // Dunning is exhausted.
        $invoice->status = InvoiceStatus::Uncollectible;
        $invoice->next_attempt_at = null;
        $invoice->save();

        $payment->status = PaymentStatus::Failed;
        $payment->save();

        $subscription = Subscription::query()->lockForUpdate()->find($invoice->subscription_id);

        if ($subscription !== null && $subscription->status->canTransitionTo(SubscriptionStatus::PastDue)) {
            $this->stateMachine->transition($subscription, SubscriptionStatus::PastDue);
        }
    }
}
