<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read Payment $resource
 */
final class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'status' => $this->resource->status->value,
            'amount' => $this->resource->money(),
            'paid_at' => $this->resource->paid_at?->toIso8601String(),
            'attempts' => PaymentAttemptResource::collection($this->whenLoaded('attempts')),
        ];
    }
}
