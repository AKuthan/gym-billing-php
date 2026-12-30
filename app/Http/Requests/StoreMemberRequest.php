<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

final class StoreMemberRequest extends ClubRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'email' => [
                'required', 'email', 'max:190',
                Rule::unique('members', 'email')->where('club_id', $this->club()->id),
            ],
            'payment_method_token' => ['sometimes', 'nullable', 'string', 'max:190'],
        ];
    }
}
