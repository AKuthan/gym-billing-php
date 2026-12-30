<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FailureCode;
use App\Enums\PaymentAttemptStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $payment_id
 * @property int $attempt_number 1 = first charge, 2..n = dunning retries
 * @property PaymentAttemptStatus $status
 * @property FailureCode|null $failure_code
 * @property string|null $gateway_reference
 * @property string $idempotency_key Sent to the gateway and echoed back in its webhooks
 * @property CarbonImmutable $attempted_at
 * @property CarbonImmutable|null $resolved_at Gateway time of the outcome that was applied
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Payment $payment
 */
class PaymentAttempt extends Model
{
    protected $fillable = ['payment_id', 'attempt_number', 'status', 'idempotency_key', 'attempted_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'status' => PaymentAttemptStatus::class,
            'failure_code' => FailureCode::class,
            'attempted_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public static function idempotencyKeyFor(int $invoiceId, int $attemptNumber): string
    {
        return sprintf('inv:%d:attempt:%d', $invoiceId, $attemptNumber);
    }
}
