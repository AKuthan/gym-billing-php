<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ClubResource;
use Illuminate\Http\Request;

final class ClubController extends Controller
{
    /** The club the API token belongs to. */
    public function show(Request $request): ClubResource
    {
        return ClubResource::make($this->club($request));
    }
}
