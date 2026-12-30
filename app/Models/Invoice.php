<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillingReason;
use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $club_id
 * @property int $member_id
 * @property int $subscription_id
 * @property string $number Per-club sequential number
 * @property InvoiceStatus $status
 * @property BillingReason $billing_reason
 * @property Currency $currency
 * @property int $subtotal_amount Net, minor units
 * @property int $tax_amount
 * @property int $total_amount
 * @property int $tax_rate_bps VAT rate applied, snapshot of the club's rate
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $period_end
 * @property CarbonImmutable $due_date
 * @property string $idempotency_key
 * @property int $attempt_count Payment attempts started so far
 * @property CarbonImmutable|null $next_attempt_at When dunning retries next
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $voided_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Club $club
 * @property-read Member $member
 * @property-read Subscription $subscription
 * @property-read Collection<int, InvoiceLine> $lines
 * @property-read Payment|null $payment
 */
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    protected $fillable = [
        'club_id', 'member_id', 'subscription_id', 'number', 'status', 'billing_reason', 'currency',
        'subtotal_amount', 'tax_amount', 'total_amount', 'tax_rate_bps',
        'period_start', 'period_end', 'due_date', 'idempotency_key',
    ];

    protected $attributes = [
        'subtotal_amount' => 0,
        'tax_amount' => 0,
        'total_amount' => 0,
        'tax_rate_bps' => 0,
        'attempt_count' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'billing_reason' => BillingReason::class,
            'currency' => Currency::class,
            'subtotal_amount' => 'integer',
            'tax_amount' => 'integer',
            'total_amount' => 'integer',
            'tax_rate_bps' => 'integer',
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'due_date' => 'immutable_date',
            'attempt_count' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Club, $this> */
    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('id');
    }

    /** @return HasOne<Payment, $this> */
    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function subtotal(): Money
    {
        return new Money($this->subtotal_amount, $this->currency);
    }

    public function tax(): Money
    {
        return new Money($this->tax_amount, $this->currency);
    }

    public function total(): Money
    {
        return new Money($this->total_amount, $this->currency);
    }
}
