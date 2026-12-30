<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Enums\PaymentStatus;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The collection of one invoice. It has one row per invoice and one
 * PaymentAttempt per try (first charge plus dunning retries).
 *
 * @property int $id
 * @property int $club_id
 * @property int $invoice_id
 * @property int $amount
 * @property Currency $currency
 * @property PaymentStatus $status
 * @property string|null $gateway_reference Reference of the successful charge
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Invoice $invoice
 * @property-read Collection<int, PaymentAttempt> $attempts
 */
class Payment extends Model
{
    protected $fillable = ['club_id', 'invoice_id', 'amount', 'currency', 'status'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'currency' => Currency::class,
            'status' => PaymentStatus::class,
            'paid_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return HasMany<PaymentAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class)->orderBy('attempt_number');
    }

    public function money(): Money
    {
        return new Money($this->amount, $this->currency);
    }
}
