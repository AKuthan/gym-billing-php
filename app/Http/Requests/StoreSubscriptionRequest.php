<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

final class StoreSubscriptionRequest extends ClubRequest
{
    /**
     * The exists rules are scoped to the caller's club, so another club's
     * member or plan id is simply "not found" here.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $clubId = $this->club()->id;

        return [
            'member_id' => ['required', 'integer', Rule::exists('members', 'id')->where('club_id', $clubId)],
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')->where('club_id', $clubId)],
            'starts_on' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }
}
