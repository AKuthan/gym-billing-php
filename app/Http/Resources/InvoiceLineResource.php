<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\InvoiceLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read InvoiceLine $resource
 */
final class InvoiceLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {

        return [
            'id' => $this->resource->id,
            'type' => $this->resource->type->value,
            'description' => $this->resource->description,
            'amount' => $this->resource->amount,
            'plan_id' => $this->resource->plan_id,
            'period_start' => $this->resource->period_start?->toDateString(),
            'period_end' => $this->resource->period_end?->toDateString(),
        ];
    }
}
