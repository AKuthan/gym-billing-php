<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\BillingInterval;
use App\Enums\Currency;
use Illuminate\Validation\Rule;

final class StorePlanRequest extends ClubRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            // Minor units. "integer" rejects 19.99 on purpose: there are no float prices.
            'price_amount' => ['required', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['sometimes', Rule::enum(Currency::class)],
            'billing_interval' => ['required', Rule::enum(BillingInterval::class)],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
        ];
    }
}
