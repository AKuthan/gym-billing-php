<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ClubController;
use App\Http\Controllers\Api\V1\GatewayWebhookController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\PlanController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Middleware\VerifyGatewaySignature;
use Illuminate\Support\Facades\Route;

/*
 * All routes here are served under /api/v1 (see bootstrap/app.php).
 */

// Authenticated by HMAC signature instead of an API token.
Route::post('webhooks/gateway', GatewayWebhookController::class)
    ->middleware(VerifyGatewaySignature::class)
    ->name('webhooks.gateway');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('club', [ClubController::class, 'show'])->name('club.show');

    Route::apiResource('plans', PlanController::class);
    Route::apiResource('members', MemberController::class);

    Route::apiResource('subscriptions', SubscriptionController::class)->only(['index', 'store', 'show']);
    Route::post('subscriptions/{subscription}/change-plan', [SubscriptionController::class, 'changePlan'])->name('subscriptions.change-plan');
    Route::post('subscriptions/{subscription}/pause', [SubscriptionController::class, 'pause'])->name('subscriptions.pause');
    Route::post('subscriptions/{subscription}/resume', [SubscriptionController::class, 'resume'])->name('subscriptions.resume');
    Route::post('subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel'])->name('subscriptions.cancel');

    Route::apiResource('invoices', InvoiceController::class)->only(['index', 'show']);
    Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void'])->name('invoices.void');
});
