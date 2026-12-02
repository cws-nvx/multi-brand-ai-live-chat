<?php

return [

    /*
    | Request header that carries the brand, e.g. "X-Tenant: acme".
    */
    'header' => 'X-Tenant',

    /*
    | Base domains for subdomain detection: "acme.localhost" -> "acme".
    | Only one label in front of a base domain counts as a brand.
    */
    'base_domains' => ['localhost'],

];
