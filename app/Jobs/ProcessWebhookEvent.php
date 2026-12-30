<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Webhooks\ProcessGatewayEvent;
use App\Enums\WebhookEventStatus;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

final class ProcessWebhookEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    public function __construct(public readonly int $webhookEventId)
    {
        $this->afterCommit();
    }

    /**
     * An event can overtake our own commit (see WebhookNotReady), so retries back off.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    public function handle(ProcessGatewayEvent $processEvent): void
    {
        $processEvent->handle($this->webhookEventId);
    }

    /** Called once all tries are used up: keep the reason on the event for whoever investigates. */
    public function failed(?Throwable $exception): void
    {
        WebhookEvent::query()
            ->whereKey($this->webhookEventId)
            ->where('status', WebhookEventStatus::Received)
            ->update([
                'status' => WebhookEventStatus::Failed,
                'error' => Str::limit($exception?->getMessage() ?? 'Unknown error', 1000),
            ]);
    }
}
