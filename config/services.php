<?php

declare(strict_types=1);

return [

    'gateway' => [
        // Only the in-process fake exists. A real provider would be one more driver here.
        'driver' => env('PAYMENT_GATEWAY', 'fake'),

        // Shared secret for the HMAC signature of incoming webhooks.
        'webhook_secret' => env('GATEWAY_WEBHOOK_SECRET', ''),
        'webhook_tolerance_seconds' => (int) env('GATEWAY_WEBHOOK_TOLERANCE', 300),
    ],

];
