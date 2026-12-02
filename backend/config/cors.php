<?php

/*
| Which web pages may call this API from a browser (CORS).
|
| Laravel's default allows ANY website ('*'). We only allow our own brand
| pages: http://<brand>.localhost:3000 (e.g. acme.localhost, orbit.localhost).
| A page on any other site gets no permission, so the browser blocks it.
|
| Login uses tokens in the Authorization header, not cookies, so
| supports_credentials stays false.
*/
return [

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => [],

    'allowed_origins_patterns' => [
        '#^http://[a-z][a-z0-9-]{1,19}\.localhost:3000$#',
    ],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With', 'X-Tenant'],

    'exposed_headers' => [],

    'max_age' => 600,

    'supports_credentials' => false,

];
