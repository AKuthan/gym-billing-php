<?php

declare(strict_types=1);
use App\Models\Club;

return [

    /*
     * The API is authenticated with Sanctum personal access tokens that belong
     * to a Club. There are no users, passwords or sessions.
     */
    'defaults' => [
        'guard' => 'sanctum',
        'passwords' => null,
    ],

    'guards' => [
        'sanctum' => [
            'driver' => 'sanctum',
            'provider' => 'clubs',
        ],
    ],

    'providers' => [
        'clubs' => [
            'driver' => 'eloquent',
            'model' => Club::class,
        ],
    ],

];
