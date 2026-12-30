<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\InvalidWebhookSignature;
use App\Services\Webhooks\WebhookSignature;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureTest extends TestCase
{
    private const PAYLOAD = '{"id":"evt_1","type":"payment.succeeded"}';

    private WebhookSignature $signature;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->signature = new WebhookSignature('unit-test-secret', 300);
        $this->now = CarbonImmutable::parse('2026-03-01 09:00:00', 'UTC');
    }

    public function test_a_correct_signature_is_accepted(): void
    {
        $header = $this->signature->sign(self::PAYLOAD, $this->now->getTimestamp());

        $this->signature->verify(self::PAYLOAD, $header, $this->now);

        self::assertMatchesRegularExpression('/^t=\d+,v1=[0-9a-f]{64}$/', $header);
    }

    public function test_a_changed_body_is_rejected(): void
    {
        $header = $this->signature->sign(self::PAYLOAD, $this->now->getTimestamp());

        $this->expectException(InvalidWebhookSignature::class);

        $this->signature->verify(str_replace('succeeded', 'failed', self::PAYLOAD), $header, $this->now);
    }

    public function test_a_signature_made_with_another_secret_is_rejected(): void
    {
        $header = (new WebhookSignature('some-other-secret'))->sign(self::PAYLOAD, $this->now->getTimestamp());

        $this->expectException(InvalidWebhookSignature::class);

        $this->signature->verify(self::PAYLOAD, $header, $this->now);
    }

    public function test_a_changed_timestamp_is_rejected(): void
    {
        $header = $this->signature->sign(self::PAYLOAD, $this->now->getTimestamp());
        $forged = preg_replace('/^t=\d+/', 't='.($this->now->getTimestamp() + 1), $header);

        $this->expectException(InvalidWebhookSignature::class);

        $this->signature->verify(self::PAYLOAD, $forged, $this->now);
    }

    public function test_an_old_but_valid_signature_is_rejected_as_a_replay(): void
    {
        $header = $this->signature->sign(self::PAYLOAD, $this->now->subSeconds(301)->getTimestamp());

        $this->expectException(InvalidWebhookSignature::class);

        $this->signature->verify(self::PAYLOAD, $header, $this->now);
    }

    public function test_a_signature_inside_the_tolerance_window_is_accepted(): void
    {
        $header = $this->signature->sign(self::PAYLOAD, $this->now->subSeconds(299)->getTimestamp());

        $this->signature->verify(self::PAYLOAD, $header, $this->now);

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function malformedHeaders(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'no timestamp' => ['v1='.str_repeat('a', 64)];
        yield 'no signature' => ['t=1772355600'];
        yield 'short signature' => ['t=1772355600,v1=abc'];
        yield 'not hex' => ['t=1772355600,v1='.str_repeat('z', 64)];
    }

    #[DataProvider('malformedHeaders')]
    public function test_a_malformed_header_is_rejected(?string $header): void
    {
        $this->expectException(InvalidWebhookSignature::class);

        $this->signature->verify(self::PAYLOAD, $header, $this->now);
    }

    public function test_nothing_verifies_without_a_configured_secret(): void
    {
        $unconfigured = new WebhookSignature('');
        $header = $unconfigured->sign(self::PAYLOAD, $this->now->getTimestamp());

        $this->expectException(InvalidWebhookSignature::class);

        $unconfigured->verify(self::PAYLOAD, $header, $this->now);
    }
}
