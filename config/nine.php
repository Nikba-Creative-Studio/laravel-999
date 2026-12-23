<?php

return [
    'key' => env('NINE_API_KEY'),
    'lang' => env('NINE_LANG', 'ro'),
    'allow_paid' => env('NINE_ALLOW_PAID', false),
    'account' => env('NINE_ACCOUNT', 'default'),
    'cache_store' => env('NINE_CACHE_STORE'),
    'catalog_ttl' => (int) env('NINE_CATALOG_TTL', 3600),
    'rate_limit' => (int) env('NINE_RATE_LIMIT', 5),
    'rate_window' => (int) env('NINE_RATE_WINDOW', 10),
    'adapter' => env('NINE_ADAPTER'),
    'auto_sync' => env('NINE_AUTO_SYNC', false),
    'queue' => env('NINE_QUEUE'),
    'timeout' => 30,
];
