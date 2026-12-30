<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Club;
use App\Models\Member;
use Illuminate\Auth\Access\Response;

final class MemberPolicy
{
    use ChecksClubOwnership;

    public function view(Club $club, Member $member): Response
    {
        return $this->ownedBy($club, $member->club_id);
    }

    public function update(Club $club, Member $member): Response
    {
        return $this->ownedBy($club, $member->club_id);
    }

    public function delete(Club $club, Member $member): Response
    {
        return $this->ownedBy($club, $member->club_id);
    }
}
