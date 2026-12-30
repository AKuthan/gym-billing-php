<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Club;
use Illuminate\Auth\Access\Response;

trait ChecksClubOwnership
{
    /**
     * Another club's record is answered with 404, not 403: a caller must not
     * be able to find out which ids exist in somebody else's account.
     */
    private function ownedBy(Club $club, int $ownerClubId): Response
    {
        return $club->id === $ownerClubId ? Response::allow() : Response::denyAsNotFound();
    }
}
