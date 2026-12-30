<?php

declare(strict_types=1);

namespace App\Actions\Subscriptions;

use App\Models\Invoice;
use App\Models\Subscription;

final readonly class PlanChangeResult
{
    public function __construct(
        public Subscription $subscription,
        /** The proration invoice, or null when the change produced a credit or happened during a trial. */
        public ?Invoice $invoice,
    ) {}
}
