<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Payments\AttemptInvoicePayment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One payment attempt for one invoice. Dispatched right after an invoice is
 * issued (attempt 1) and, delayed, after each failed attempt (dunning retries).
 */
final class CollectInvoicePayment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public readonly int $invoiceId,
        public readonly int $attemptNumber,
    ) {
        // Never let a worker pick the job up before the invoice is committed.
        $this->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(AttemptInvoicePayment $attemptPayment): void
    {
        $attemptPayment->handle($this->invoiceId, $this->attemptNumber);
    }
}
