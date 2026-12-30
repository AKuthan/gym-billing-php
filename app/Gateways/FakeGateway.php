<?php

declare(strict_types=1);

namespace App\Gateways;

use App\Enums\FailureCode;

/**
 * An in-process stand-in for a payment provider. No network, no keys.
 *
 * The outcome of a charge comes from, in this order:
 *  1. outcomes scripted with willRespond() (handy in tests),
 *  2. the member's payment method token: pm_fake_success, pm_fake_card_declined,
 *     pm_fake_insufficient_funds, pm_fake_timeout.
 *
 * Like a real provider it honours idempotency keys: replaying a key returns the
 * first result and does not "charge" again.
 */
final class FakeGateway implements PaymentGateway
{
    /** @var list<FakeOutcome> */
    private array $scripted = [];

    /** @var list<ChargeRequest> */
    private array $charges = [];

    /** @var array<string, ChargeResult> */
    private array $results = [];

    public function willRespond(FakeOutcome ...$outcomes): self
    {
        $this->scripted = [...$this->scripted, ...array_values($outcomes)];

        return $this;
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        if (isset($this->results[$request->idempotencyKey])) {
            return $this->results[$request->idempotencyKey];
        }

        $this->charges[] = $request;

        $outcome = array_shift($this->scripted) ?? FakeOutcome::fromToken($request->paymentMethodToken);

        if ($outcome === FakeOutcome::Timeout) {
            throw new GatewayTimeout('The fake gateway timed out.');
        }

        $reference = 'fake_ch_'.substr(hash('sha256', $request->idempotencyKey), 0, 24);

        $result = match ($outcome) {
            FakeOutcome::Success => ChargeResult::succeeded($reference),
            FakeOutcome::CardDeclined => ChargeResult::failed(FailureCode::CardDeclined, $reference),
            FakeOutcome::InsufficientFunds => ChargeResult::failed(FailureCode::InsufficientFunds, $reference),
        };

        return $this->results[$request->idempotencyKey] = $result;
    }

    /**
     * Every charge that reached the gateway, oldest first.
     *
     * @return list<ChargeRequest>
     */
    public function charges(): array
    {
        return $this->charges;
    }
}
