<?php

declare(strict_types=1);

namespace App\Actions\Billing;

use App\Enums\InvoiceStatus;
use App\Exceptions\IllegalStateTransition;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Voids an unpaid invoice and stops its dunning.
 */
final class VoidInvoice
{
    public function handle(int $invoiceId): Invoice
    {
        return DB::transaction(function () use ($invoiceId): Invoice {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoiceId);

            if (! $invoice->status->canTransitionTo(InvoiceStatus::Void)) {
                throw IllegalStateTransition::between('invoice', $invoice->status, InvoiceStatus::Void);
            }

            $invoice->status = InvoiceStatus::Void;
            $invoice->voided_at = CarbonImmutable::now();
            $invoice->next_attempt_at = null;
            $invoice->save();

            return $invoice;
        });
    }
}
