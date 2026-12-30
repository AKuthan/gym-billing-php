<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Exceptions\InvalidWebhookSignature;
use Carbon\CarbonImmutable;

/**
 * Signs and verifies webhook bodies.
 *
 * Header format:  X-Gateway-Signature: t=<unix time>,v1=<hex hmac-sha256>
 * Signed string:  "<unix time>.<raw request body>"
 *
 * The timestamp is part of the signed string and must be recent, so a captured
 * request cannot be replayed later.
 */
final readonly class WebhookSignature
{
    public const HEADER = 'X-Gateway-Signature';

    public function __construct(
        private string $secret,
        private int $toleranceSeconds = 300,
    ) {}

    public function sign(string $payload, int $timestamp): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, $this->hmac($payload, $timestamp));
    }

    /**
     * @throws InvalidWebhookSignature
     */
    public function verify(string $payload, ?string $header, ?CarbonImmutable $now = null): void
    {
        if ($this->secret === '') {
            throw new InvalidWebhookSignature('Webhook signing secret is not configured.');
        }

        if ($header === null || preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/', $header, $matches) !== 1) {
            throw new InvalidWebhookSignature('Missing or malformed signature header.');
        }

        $timestamp = (int) $matches[1];

        // Constant-time comparison: do not leak how much of the signature matched.
        if (! hash_equals($this->hmac($payload, $timestamp), $matches[2])) {
            throw new InvalidWebhookSignature('Signature does not match the payload.');
        }

        $now ??= CarbonImmutable::now();

        if (abs($now->getTimestamp() - $timestamp) > $this->toleranceSeconds) {
            throw new InvalidWebhookSignature('Signature timestamp is outside the tolerance window.');
        }
    }

    private function hmac(string $payload, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$payload, $this->secret);
    }
}
