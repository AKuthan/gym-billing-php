<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\Currency;
use App\Enums\FailureCode;
use App\Gateways\ChargeRequest;
use App\Gateways\FakeGateway;
use App\Gateways\FakeOutcome;
use App\Gateways\GatewayTimeout;
use App\ValueObjects\Money;
use PHPUnit\Framework\TestCase;

final class FakeGatewayTest extends TestCase
{
    public function test_the_payment_method_token_decides_the_outcome(): void
    {
        $gateway = new FakeGateway;

        self::assertTrue($gateway->charge($this->request('k1', 'pm_fake_success'))->succeeded);
        self::assertSame(FailureCode::CardDeclined, $gateway->charge($this->request('k2', 'pm_fake_card_declined'))->failureCode);
        self::assertSame(FailureCode::InsufficientFunds, $gateway->charge($this->request('k3', 'pm_fake_insufficient_funds'))->failureCode);
        self::assertSame(FailureCode::CardDeclined, $gateway->charge($this->request('k4', null))->failureCode);
    }

    public function test_it_can_time_out(): void
    {
        $this->expectException(GatewayTimeout::class);

        (new FakeGateway)->charge($this->request('k1', 'pm_fake_timeout'));
    }

    public function test_scripted_outcomes_take_precedence_and_are_used_in_order(): void
    {
        $gateway = (new FakeGateway)->willRespond(FakeOutcome::InsufficientFunds, FakeOutcome::Success);

        self::assertSame(FailureCode::InsufficientFunds, $gateway->charge($this->request('k1', 'pm_fake_success'))->failureCode);
        self::assertTrue($gateway->charge($this->request('k2', 'pm_fake_card_declined'))->succeeded);
        self::assertFalse($gateway->charge($this->request('k3', 'pm_fake_card_declined'))->succeeded);
    }

    public function test_replaying_an_idempotency_key_does_not_charge_twice(): void
    {
        $gateway = new FakeGateway;

        $first = $gateway->charge($this->request('same-key', 'pm_fake_success'));
        $second = $gateway->charge($this->request('same-key', 'pm_fake_success'));

        self::assertSame($first->gatewayReference, $second->gatewayReference);
        self::assertCount(1, $gateway->charges());
    }

    private function request(string $idempotencyKey, ?string $token): ChargeRequest
    {
        return new ChargeRequest($idempotencyKey, Money::of(3600, Currency::EUR), $token, 'Invoice INV-000001');
    }
}
