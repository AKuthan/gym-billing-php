<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read Invoice $resource
 */
final class InvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'number' => $this->resource->number,
            'status' => $this->resource->status->value,
            'billing_reason' => $this->resource->billing_reason->value,
            'member_id' => $this->resource->member_id,
            'subscription_id' => $this->resource->subscription_id,
            'currency' => $this->resource->currency->value,
            'subtotal' => $this->resource->subtotal(),
            'tax' => $this->resource->tax(),
            'total' => $this->resource->total(),
            'tax_rate_bps' => $this->resource->tax_rate_bps,
            'period_start' => $this->resource->period_start->toDateString(),
            'period_end' => $this->resource->period_end->toDateString(),
            'due_date' => $this->resource->due_date->toDateString(),
            'attempt_count' => $this->resource->attempt_count,
            'next_attempt_at' => $this->resource->next_attempt_at?->toIso8601String(),
            'paid_at' => $this->resource->paid_at?->toIso8601String(),
            'voided_at' => $this->resource->voided_at?->toIso8601String(),
            // Amounts of lines are in the invoice currency, in minor units.
            'lines' => InvoiceLineResource::collection($this->whenLoaded('lines')),
            'payment' => PaymentResource::make($this->whenLoaded('payment')),
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
