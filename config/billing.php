<?php

declare(strict_types=1);

return [

    'dunning' => [
        /*
         * Days after the first failed attempt on which a payment is retried.
         * After the last retry fails the invoice becomes uncollectible and the
         * subscription past_due.
         */
        'retry_days' => array_map('intval', explode(',', (string) env('DUNNING_RETRY_DAYS', '1,3,7'))),
    ],

];
