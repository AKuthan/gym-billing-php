<?php

declare(strict_types=1);

namespace Tests;

use App\Gateways\FakeGateway;
use App\Gateways\PaymentGateway;
use App\Services\Webhooks\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

abstract class TestCase extends BaseTestCase
{
    /** Every test starts on Sunday 1 March 2026, 09:00 UTC. March has 31 days. */
    protected const NOW = '2026-03-01 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::NOW, 'UTC'));
    }

    protected function gateway(): FakeGateway
    {
        $gateway = $this->app->make(PaymentGateway::class);

        self::assertInstanceOf(FakeGateway::class, $gateway);

        return $gateway;
    }

    /**
     * Run an Artisan command and get the pending command to assert on.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function command(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);

        self::assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    /**
     * POST a gateway event to the webhook endpoint with a valid signature.
     *
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    protected function postSignedWebhook(array $payload, ?string $signature = null): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $signature ??= $this->app->make(WebhookSignature::class)->sign($body, CarbonImmutable::now()->getTimestamp());

        return $this->call(
            method: 'POST',
            uri: '/api/v1/webhooks/gateway',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_GATEWAY_SIGNATURE' => $signature,
            ],
            content: $body,
        );
    }
}
