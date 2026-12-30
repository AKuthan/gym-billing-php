<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Club;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Base class for requests made with a club's API token.
 * Ownership of the addressed resource is checked by policies in the controller.
 */
abstract class ClubRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function club(): Club
    {
        $club = $this->user();

        if (! $club instanceof Club) {
            throw new AuthenticationException;
        }

        return $club;
    }
}
