<?php

/*
| Realtime broadcasting (decision D-07: Pusher Channels).
|
| Written by hand from Laravel's default (only the drivers we use are kept).
| BROADCAST_CONNECTION:
|   - "log"    until the Pusher Sandbox app is set up (events go to the log),
|   - "pusher" once the PUSHER_* keys are in .env,
|   - "null"   in automated tests (forced in phpunit.xml).
*/
return [

    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [

        'pusher' => [
            'driver' => 'pusher',
            'key' => env('PUSHER_APP_KEY'),
            'secret' => env('PUSHER_APP_SECRET'),
            'app_id' => env('PUSHER_APP_ID'),
            'options' => [
                'cluster' => env('PUSHER_APP_CLUSTER'),
                'host' => 'api-'.env('PUSHER_APP_CLUSTER', 'mt1').'.pusher.com',
                'port' => 443,
                'scheme' => 'https',
                'encrypted' => true,
                'useTLS' => true,
            ],
            'client_options' => [
                // Never let a slow Pusher call hang a worker for long.
                'timeout' => 5,
                'connect_timeout' => 3,
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
