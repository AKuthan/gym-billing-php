<?php

declare(strict_types=1);

namespace App\Actions\Webhooks;

use App\Enums\WebhookEventStatus;
use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use Carbon\CarbonImmutable;

/**
 * Step one of webhook handling: persist the event, then queue it.
 *
 * The insert is "ON CONFLICT DO NOTHING" on the gateway's event id, so two
 * simultaneous deliveries of the same event cannot both get through, and the
 * endpoint can answer quickly whatever the event contains.
 */
final class StoreWebhookEvent
{
    /**
     * @param  array<string, mixed>  $payload  The decoded request body
     * @return bool true if the event is new, false if it was seen before.
     */
    public function handle(string $gatewayEventId, string $type, CarbonImmutable $occurredAt, array $payload): bool
    {
        $now = CarbonImmutable::now();

        $inserted = WebhookEvent::query()->insertOrIgnore([
            'gateway_event_id' => $gatewayEventId,
            'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'status' => WebhookEventStatus::Received->value,
            'occurred_at' => $occurredAt->utc()->toDateTimeString(),
            'created_at' => $now->toDateTimeString(),
            'updated_at' => $now->toDateTimeString(),
        ]);

        if ($inserted === 0) {
            return false;
        }

        $eventId = WebhookEvent::query()->where('gateway_event_id', $gatewayEventId)->value('id');

        if (is_int($eventId)) {
            ProcessWebhookEvent::dispatch($eventId);
        }

        return true;
    }
}
