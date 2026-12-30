<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Club;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read Club $resource
 */
final class ClubResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'slug' => $this->resource->slug,
            'currency' => $this->resource->currency->value,
            'vat_rate_bps' => $this->resource->vat_rate_bps,
        ];
    }
}
