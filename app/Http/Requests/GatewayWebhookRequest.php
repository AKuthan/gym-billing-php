<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The envelope every gateway event must have. Authentication is the HMAC
 * signature, checked by middleware before this request is built.
 */
final class GatewayWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'string', 'max:190'],
            'type' => ['required', 'string', 'max:64'],
            'occurred_at' => ['required', 'date'],
            'data' => ['required', 'array'],
        ];
    }
}
