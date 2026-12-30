<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PaymentAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read PaymentAttempt $resource
 */
final class PaymentAttemptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'attempt_number' => $this->resource->attempt_number,
            'status' => $this->resource->status->value,
            'failure_code' => $this->resource->failure_code?->value,
            'attempted_at' => $this->resource->attempted_at->toIso8601String(),
        ];
    }
}
