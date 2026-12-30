<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BillingReason;
use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * An open invoice of 30.00 EUR + 20 % VAT. Real invoices are written by
 * InvoiceIssuer; this exists for tests that only need "an invoice".
 *
 * @extends Factory<Invoice>
 */
final class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $today = CarbonImmutable::today();

        return [
            'subscription_id' => Subscription::factory(),
            'club_id' => fn (array $attributes) => Subscription::query()->whereKey($attributes['subscription_id'])->firstOrFail()->club_id,
            'member_id' => fn (array $attributes) => Subscription::query()->whereKey($attributes['subscription_id'])->firstOrFail()->member_id,
            'number' => 'INV-'.Str::upper(Str::random(8)),
            'status' => InvoiceStatus::Open,
            'billing_reason' => BillingReason::SubscriptionCycle,
            'currency' => Currency::EUR,
            'subtotal_amount' => 3000,
            'tax_amount' => 600,
            'total_amount' => 3600,
            'tax_rate_bps' => 2000,
            'period_start' => $today,
            'period_end' => $today->addMonthNoOverflow(),
            'due_date' => $today,
            'idempotency_key' => 'test:'.Str::uuid()->toString(),
        ];
    }

    public function status(InvoiceStatus $status): self
    {
        return $this->state(['status' => $status]);
    }
}
