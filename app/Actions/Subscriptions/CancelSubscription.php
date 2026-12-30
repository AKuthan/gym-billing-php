<?php

declare(strict_types=1);

namespace App\Actions\Subscriptions;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionStateMachine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a subscription immediately and voids its unpaid invoices, which also
 * stops any dunning that is still running for them.
 */
final class CancelSubscription
{
    public function __construct(private readonly SubscriptionStateMachine $stateMachine) {}

    public function handle(int $subscriptionId): Subscription
    {
        return DB::transaction(function () use ($subscriptionId): Subscription {
            // Lock order everywhere is invoice -> subscription -> club, so the
            // invoices are locked first. Taking them the other way round could
            // deadlock against a payment result arriving at the same moment.
            $invoices = Invoice::query()
                ->where('subscription_id', $subscriptionId)
                ->whereIn('status', [InvoiceStatus::Open, InvoiceStatus::Uncollectible])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscriptionId);

            $this->stateMachine->transition($subscription, SubscriptionStatus::Cancelled);

            foreach ($invoices as $invoice) {
                $invoice->status = InvoiceStatus::Void;
                $invoice->voided_at = CarbonImmutable::now();
                $invoice->next_attempt_at = null;
                $invoice->save();
            }

            return $subscription;
        });
    }
}
