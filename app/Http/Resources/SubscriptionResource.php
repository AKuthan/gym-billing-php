<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read Subscription $resource
 */
final class SubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'status' => $this->resource->status->value,
            'member_id' => $this->resource->member_id,
            'plan_id' => $this->resource->plan_id,
            'plan' => PlanResource::make($this->whenLoaded('plan')),
            'member' => MemberResource::make($this->whenLoaded('member')),
            'trial_ends_at' => $this->resource->trial_ends_at?->toDateString(),
            'current_period_start' => $this->resource->current_period_start?->toDateString(),
            'current_period_end' => $this->resource->current_period_end?->toDateString(),
            'next_billing_at' => $this->resource->next_billing_at?->toDateString(),
            'credit' => $this->whenLoaded('plan', fn () => $this->resource->credit()),
            'paused_at' => $this->resource->paused_at?->toIso8601String(),
            'cancelled_at' => $this->resource->cancelled_at?->toIso8601String(),
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
