<?php

declare(strict_types=1);

return [

    // Token-only API: no cookie/SPA authentication.
    'stateful' => [],

    'guard' => [],

    // Minutes until a token expires; null = tokens are valid until revoked.
    'expiration' => null,

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    'middleware' => [],

    // No SPA cookie endpoint.
    'routes' => false,

];
