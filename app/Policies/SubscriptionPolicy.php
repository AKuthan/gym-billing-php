<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Club;
use App\Models\Subscription;
use Illuminate\Auth\Access\Response;

final class SubscriptionPolicy
{
    use ChecksClubOwnership;

    public function view(Club $club, Subscription $subscription): Response
    {
        return $this->ownedBy($club, $subscription->club_id);
    }

    public function update(Club $club, Subscription $subscription): Response
    {
        return $this->ownedBy($club, $subscription->club_id);
    }
}
