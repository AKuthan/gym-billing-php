<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Billing\VoidInvoice;
use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceResource;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class InvoiceController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $status = InvoiceStatus::tryFrom($request->string('status')->toString());

        $invoices = $this->club($request)->invoices()
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
            ->when($request->filled('subscription_id'), fn ($query) => $query->where('subscription_id', $request->integer('subscription_id')))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return InvoiceResource::collection($invoices);
    }

    public function show(Invoice $invoice): InvoiceResource
    {
        Gate::authorize('view', $invoice);

        return InvoiceResource::make($invoice->load(['lines', 'payment.attempts']));
    }

    public function void(Invoice $invoice, VoidInvoice $voidInvoice): InvoiceResource
    {
        Gate::authorize('update', $invoice);

        return InvoiceResource::make($voidInvoice->handle($invoice->id)->load('lines'));
    }
}
