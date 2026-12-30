<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Club;
use App\Models\Invoice;
use Illuminate\Auth\Access\Response;

final class InvoicePolicy
{
    use ChecksClubOwnership;

    public function view(Club $club, Invoice $invoice): Response
    {
        return $this->ownedBy($club, $invoice->club_id);
    }

    public function update(Club $club, Invoice $invoice): Response
    {
        return $this->ownedBy($club, $invoice->club_id);
    }
}
