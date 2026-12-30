<?php

declare(strict_types=1);

namespace App\Actions\Subscriptions;

use App\Enums\BillingReason;
use App\Enums\InvoiceLineType;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\BillingRuleViolation;
use App\Jobs\CollectInvoicePayment;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Billing\DraftLine;
use App\Services\Billing\InvoiceIssuer;
use App\Services\Billing\ProrationCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Moves a subscription to another plan, prorating the current period.
 *
 * - Upgrade (net amount > 0): a plan-change invoice with a credit line and a
 *   charge line is issued and collected immediately.
 * - Downgrade (net amount <= 0): no invoice; the difference is kept as credit
 *   on the subscription and deducted from the next cycle invoice.
 * - Different billing interval: the unused time is credited, the new plan is
 *   charged in full and a new period starts on the day of the change.
 * - During a trial nothing has been paid yet, so the plan is simply swapped.
 */
final class ChangeSubscriptionPlan
{
    public function __construct(
        private readonly ProrationCalculator $calculator,
        private readonly InvoiceIssuer $issuer,
    ) {}

    public function handle(int $subscriptionId, int $newPlanId, CarbonImmutable $on, ?string $idempotencyKey = null): PlanChangeResult
    {
        $on = $on->startOfDay();

        $result = DB::transaction(function () use ($subscriptionId, $newPlanId, $on, $idempotencyKey): PlanChangeResult {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscriptionId);

            $invoiceKey = sprintf('sub:%d:plan-change:%s', $subscription->id, $idempotencyKey ?? (string) Str::ulid());

            // A retried request with the same Idempotency-Key gets the original outcome back.
            $existing = Invoice::query()->where('idempotency_key', $invoiceKey)->first();

            if ($existing !== null) {
                return new PlanChangeResult($subscription, $existing);
            }

            $oldPlan = $subscription->plan;
            $newPlan = Plan::query()->findOrFail($newPlanId);

            $this->guard($subscription, $oldPlan, $newPlan);

            $periodStart = $subscription->current_period_start;
            $periodEnd = $subscription->current_period_end;

            $subscription->plan_id = $newPlan->id;
            $subscription->setRelation('plan', $newPlan);

            // Outside a paid period (trial, or the period has not been invoiced yet)
            // there is nothing to prorate.
            if (
                $subscription->status !== SubscriptionStatus::Active
                || $periodStart === null
                || $periodEnd === null
                || $on->lessThan($periodStart)
                || $on->greaterThanOrEqualTo($periodEnd)
            ) {
                $subscription->save();

                return new PlanChangeResult($subscription, null);
            }

            $sameInterval = $oldPlan->billing_interval === $newPlan->billing_interval;
            $proration = $this->calculator->calculate($oldPlan->price(), $newPlan->price(), $periodStart, $periodEnd, $on);

            $credit = $proration->credit;
            $charge = $sameInterval ? $proration->charge : $newPlan->price();
            $newPeriodEnd = $sameInterval ? $periodEnd : $newPlan->billing_interval->advance($on);

            if (! $sameInterval) {
                $subscription->current_period_start = $on;
                $subscription->current_period_end = $newPeriodEnd;
                $subscription->next_billing_at = $newPeriodEnd;
            }

            $net = $charge->minus($credit);

            if (! $net->isPositive()) {
                $subscription->credit_amount += -$net->amount;
                $subscription->save();

                return new PlanChangeResult($subscription, null);
            }

            $subscription->save();

            $invoice = $this->issuer->issue(
                subscription: $subscription,
                reason: BillingReason::PlanChange,
                periodStart: $on,
                periodEnd: $newPeriodEnd,
                lines: [
                    new DraftLine(
                        type: InvoiceLineType::ProrationCredit,
                        description: sprintf(
                            'Unused time on %s (%d of %d days)',
                            $oldPlan->name,
                            $proration->remainingDays,
                            $proration->totalDays,
                        ),
                        amount: $credit->negated(),
                        planId: $oldPlan->id,
                        periodStart: $on,
                        periodEnd: $periodEnd,
                    ),
                    new DraftLine(
                        type: InvoiceLineType::ProrationCharge,
                        description: $sameInterval
                            ? sprintf('Remaining time on %s (%d of %d days)', $newPlan->name, $proration->remainingDays, $proration->totalDays)
                            : sprintf('%s, %s to %s', $newPlan->name, $on->toDateString(), $newPeriodEnd->subDay()->toDateString()),
                        amount: $charge,
                        planId: $newPlan->id,
                        periodStart: $on,
                        periodEnd: $newPeriodEnd,
                    ),
                ],
                idempotencyKey: $invoiceKey,
                issuedOn: $on,
            );

            return new PlanChangeResult($subscription, $invoice);
        });

        if ($result->invoice !== null && $result->invoice->status === InvoiceStatus::Open && $result->invoice->attempt_count === 0) {
            CollectInvoicePayment::dispatch($result->invoice->id, 1);
        }

        return $result;
    }

    private function guard(Subscription $subscription, Plan $oldPlan, Plan $newPlan): void
    {
        if (! $subscription->status->isBillable()) {
            throw new BillingRuleViolation(sprintf(
                'The plan of a %s subscription cannot be changed.',
                $subscription->status->value,
            ));
        }

        if ($newPlan->club_id !== $subscription->club_id) {
            throw new BillingRuleViolation('The plan belongs to a different club.');
        }

        if ($newPlan->id === $oldPlan->id) {
            throw new BillingRuleViolation('The subscription is already on this plan.');
        }

        if (! $newPlan->is_active) {
            throw new BillingRuleViolation('The plan is archived and cannot be subscribed to.');
        }

        if ($newPlan->currency !== $oldPlan->currency) {
            throw new BillingRuleViolation('Changing to a plan in another currency is not supported.');
        }
    }
}
