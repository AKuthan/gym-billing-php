<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\InvoiceStatus;
use App\Jobs\CollectInvoicePayment;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Safety net for dunning. Retries are normally delayed queue jobs; if one is
 * lost (queue flushed, worker down for days) this sweeper finds the invoice by
 * its next_attempt_at and dispatches the retry again. The job itself is
 * idempotent, so sweeping an invoice whose delayed job is still alive is harmless.
 */
final class RetryDuePayments extends Command
{
    protected $signature = 'billing:retry-due';

    protected $description = 'Dispatch payment retries for open invoices whose next attempt is due';

    public function handle(): int
    {
        $dispatched = 0;

        Invoice::query()
            ->where('status', InvoiceStatus::Open)
            ->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<=', CarbonImmutable::now())
            ->select(['id', 'attempt_count'])
            ->chunkById(200, function ($invoices) use (&$dispatched): void {
                foreach ($invoices as $invoice) {
                    CollectInvoicePayment::dispatch($invoice->id, $invoice->attempt_count + 1);
                    $dispatched++;
                }
            });

        $this->info(sprintf('%d payment retry job(s) dispatched.', $dispatched));

        return self::SUCCESS;
    }
}
