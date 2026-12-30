<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InvoiceLineType;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $invoice_id
 * @property int|null $plan_id
 * @property InvoiceLineType $type
 * @property string $description
 * @property int $amount Signed, minor units; credits are negative
 * @property CarbonImmutable|null $period_start
 * @property CarbonImmutable|null $period_end
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Invoice $invoice
 */
class InvoiceLine extends Model
{
    protected $fillable = ['invoice_id', 'plan_id', 'type', 'description', 'amount', 'period_start', 'period_end'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => InvoiceLineType::class,
            'amount' => 'integer',
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function money(): Money
    {
        return new Money($this->amount, $this->invoice->currency);
    }
}
