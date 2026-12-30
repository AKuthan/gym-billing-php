<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Member;
use Illuminate\Validation\Rule;

final class UpdateMemberRequest extends ClubRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $member = $this->route('member');

        return [
            'first_name' => ['sometimes', 'string', 'max:80'],
            'last_name' => ['sometimes', 'string', 'max:80'],
            'email' => [
                'sometimes', 'email', 'max:190',
                Rule::unique('members', 'email')
                    ->where('club_id', $this->club()->id)
                    ->ignore($member instanceof Member ? $member->id : null),
            ],
            'payment_method_token' => ['sometimes', 'nullable', 'string', 'max:190'],
        ];
    }
}
