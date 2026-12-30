<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Enums\BillingReason;
use App\Enums\InvoiceLineType;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\CollectInvoicePayment;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\Billing\DraftLine;
use App\Services\Billing\InvoiceIssuer;
use App\Services\Subscriptions\SubscriptionStateMachine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Invoices one subscription for its next billing period, if that period is due.
 *
 * Idempotent on three levels:
 *  1. the subscription row is locked and "is it still due?" is re-checked under the lock,
 *  2. the invoice carries a deterministic idempotency key (subscription + period start),
 *  3. the database refuses a second cycle invoice for the same period (unique indexes).
 */
final class BillSubscription
{
    public function __construct(
        private readonly InvoiceIssuer $issuer,
        private readonly SubscriptionStateMachine $stateMachine,
    ) {}

    /**
     * @return Invoice|null The new invoice, or null when nothing was due.
     */
    public function handle(int $subscriptionId, CarbonImmutable $asOf): ?Invoice
    {
        $asOf = $asOf->startOfDay();

        $invoice = DB::transaction(function () use ($subscriptionId, $asOf): ?Invoice {
            $subscription = Subscription::query()->lockForUpdate()->find($subscriptionId);

            if ($subscription === null || ! $subscription->status->isBillable()) {
                return null;
            }

            $periodStart = $subscription->next_billing_at;

            if ($periodStart === null || $periodStart->greaterThan($asOf)) {
                return null;
            }

            $idempotencyKey = self::idempotencyKey($subscription->id, $periodStart);

            if (Invoice::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                return null;
            }

            $plan = $subscription->plan;
            $price = $plan->price();
            $periodEnd = $plan->billing_interval->advance($periodStart);

            $lines = [
                new DraftLine(
                    type: InvoiceLineType::Subscription,
                    description: sprintf(
                        '%s, %s to %s',
                        $plan->name,
                        $periodStart->toDateString(),
                        $periodEnd->subDay()->toDateString(),
                    ),
                    amount: $price,
                    planId: $plan->id,
                    periodStart: $periodStart,
                    periodEnd: $periodEnd,
                ),
            ];

            // Credit left over from a downgrade is used up before the member is charged.
            $credit = $subscription->credit()->min($price);

            if ($credit->isPositive()) {
                $lines[] = new DraftLine(
                    type: InvoiceLineType::Credit,
                    description: 'Credit from plan change',
                    amount: $credit->negated(),
                );
                $subscription->credit_amount -= $credit->amount;
            }

            $invoice = $this->issuer->issue(
                subscription: $subscription,
                reason: BillingReason::SubscriptionCycle,
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                lines: $lines,
                idempotencyKey: $idempotencyKey,
                issuedOn: $asOf,
            );

            if ($subscription->status === SubscriptionStatus::Trialing) {
                $this->stateMachine->transition($subscription, SubscriptionStatus::Active);
            }

            $subscription->current_period_start = $periodStart;
            $subscription->current_period_end = $periodEnd;
            $subscription->next_billing_at = $periodEnd;
            $subscription->save();

            return $invoice;
        });

        if ($invoice !== null && $invoice->status === InvoiceStatus::Open) {
            CollectInvoicePayment::dispatch($invoice->id, 1);
        }

        return $invoice;
    }

    public static function idempotencyKey(int $subscriptionId, CarbonImmutable $periodStart): string
    {
        return sprintf('sub:%d:cycle:%s', $subscriptionId, $periodStart->toDateString());
    }
}
