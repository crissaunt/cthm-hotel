<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    // How long the browser remembers that the frontend may call an address, in seconds. Without it every read costs two
    // requests: the browser asks first, then sends the real one. Chrome keeps the answer for two hours at most.
    'max_age' => 7200,

    'supports_credentials' => false,

];
