<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingReason;
use App\Enums\InvoiceLineType;
use App\Enums\InvoiceStatus;
use App\Models\Club;
use App\Models\Invoice;
use App\Models\Subscription;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes an invoice: draft, lines, VAT line, totals, then finalises it.
 *
 * Must be called inside a database transaction; the caller already holds the
 * lock on the subscription.
 */
final class InvoiceIssuer
{
    /**
     * @param  non-empty-list<DraftLine>  $lines  Net lines; the VAT line is added here.
     */
    public function issue(
        Subscription $subscription,
        BillingReason $reason,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        array $lines,
        string $idempotencyKey,
        CarbonImmutable $issuedOn,
    ): Invoice {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Invoices must be issued inside a database transaction.');
        }

        // Locking the club row serialises number allocation, which keeps the
        // per-club invoice numbers sequential and free of gaps.
        $club = Club::query()->lockForUpdate()->findOrFail($subscription->club_id);
        $club->invoice_sequence++;
        $club->save();

        $currency = $lines[0]->amount->currency;

        $invoice = new Invoice([
            'club_id' => $club->id,
            'member_id' => $subscription->member_id,
            'subscription_id' => $subscription->id,
            'number' => sprintf('INV-%06d', $club->invoice_sequence),
            'status' => InvoiceStatus::Draft,
            'billing_reason' => $reason,
            'currency' => $currency,
            'tax_rate_bps' => $club->vat_rate_bps,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'due_date' => $issuedOn,
            'idempotency_key' => $idempotencyKey,
        ]);
        $invoice->save();

        $subtotal = Money::zero($currency);

        foreach ($lines as $line) {
            $this->writeLine($invoice, $line);
            $subtotal = $subtotal->plus($line->amount);
        }

        $tax = $subtotal->isPositive() ? $subtotal->basisPoints($club->vat_rate_bps) : Money::zero($currency);

        if ($club->vat_rate_bps > 0) {
            $this->writeLine($invoice, new DraftLine(
                type: InvoiceLineType::Tax,
                description: sprintf('VAT %s%%', $this->formatRate($club->vat_rate_bps)),
                amount: $tax,
            ));
        }

        $invoice->subtotal_amount = $subtotal->amount;
        $invoice->tax_amount = $tax->amount;
        $invoice->total_amount = $subtotal->plus($tax)->amount;
        $invoice->status = InvoiceStatus::Open;

        // Nothing to collect (fully covered by credit): settle it right away.
        if ($invoice->total_amount === 0) {
            $invoice->status = InvoiceStatus::Paid;
            $invoice->paid_at = CarbonImmutable::now();
        }

        $invoice->save();

        return $invoice;
    }

    private function writeLine(Invoice $invoice, DraftLine $line): void
    {
        $invoice->lines()->create([
            'plan_id' => $line->planId,
            'type' => $line->type,
            'description' => $line->description,
            'amount' => $line->amount->amount,
            'period_start' => $line->periodStart,
            'period_end' => $line->periodEnd,
        ]);
    }

    /** 2000 -> "20", 1850 -> "18.5" */
    private function formatRate(int $basisPoints): string
    {
        $fraction = rtrim(str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT), '0');

        return intdiv($basisPoints, 100).($fraction === '' ? '' : '.'.$fraction);
    }
}
