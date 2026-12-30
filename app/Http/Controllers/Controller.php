<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Club;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

abstract class Controller
{
    private const DEFAULT_PAGE_SIZE = 25;

    private const MAX_PAGE_SIZE = 100;

    /**
     * The club that owns the API token of this request.
     */
    protected function club(Request $request): Club
    {
        $club = $request->user();

        if (! $club instanceof Club) {
            throw new AuthenticationException;
        }

        return $club;
    }

    protected function perPage(Request $request): int
    {
        return min(max($request->integer('per_page', self::DEFAULT_PAGE_SIZE), 1), self::MAX_PAGE_SIZE);
    }
}
