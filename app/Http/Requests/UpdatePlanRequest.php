<?php

declare(strict_types=1);

namespace App\Http\Requests;

final class UpdatePlanRequest extends ClubRequest
{
    /**
     * Currency and billing interval are fixed once a plan exists; create a new plan instead.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:120'],
            'price_amount' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'is_active' => ['sometimes', 'boolean'],
            'currency' => ['prohibited'],
            'billing_interval' => ['prohibited'],
        ];
    }
}
