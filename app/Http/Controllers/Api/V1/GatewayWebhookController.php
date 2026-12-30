<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Webhooks\StoreWebhookEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\GatewayWebhookRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

final class GatewayWebhookController extends Controller
{
    /**
     * Receives a gateway event. All this does is store it and acknowledge;
     * the work happens on the queue (ProcessWebhookEvent).
     */
    public function __invoke(GatewayWebhookRequest $request, StoreWebhookEvent $storeEvent): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        $isNew = $storeEvent->handle(
            gatewayEventId: $request->string('id')->toString(),
            type: $request->string('type')->toString(),
            occurredAt: CarbonImmutable::parse($request->string('occurred_at')->toString()),
            payload: $payload,
        );

        // A duplicate is acknowledged with 200 so the gateway stops resending it.
        return new JsonResponse(['received' => true, 'duplicate' => ! $isNew], $isNew ? 202 : 200);
    }
}
