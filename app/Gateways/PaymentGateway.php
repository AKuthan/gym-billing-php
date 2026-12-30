<?php

declare(strict_types=1);

namespace App\Gateways;

/**
 * The only thing the billing code knows about a payment provider.
 */
interface PaymentGateway
{
    /**
     * Charge a stored payment method.
     *
     * Implementations must treat the request's idempotency key as such: the
     * same key never moves money twice.
     *
     * @throws GatewayTimeout when the provider did not answer in time; the outcome is then unknown.
     */
    public function charge(ChargeRequest $request): ChargeResult;
}
