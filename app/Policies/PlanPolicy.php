<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Club;
use App\Models\Plan;
use Illuminate\Auth\Access\Response;

final class PlanPolicy
{
    use ChecksClubOwnership;

    public function view(Club $club, Plan $plan): Response
    {
        return $this->ownedBy($club, $plan->club_id);
    }

    public function update(Club $club, Plan $plan): Response
    {
        return $this->ownedBy($club, $plan->club_id);
    }

    public function delete(Club $club, Plan $plan): Response
    {
        return $this->ownedBy($club, $plan->club_id);
    }
}
