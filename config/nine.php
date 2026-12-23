<?php

return [
    'key' => env('NINE_API_KEY'),
    'lang' => env('NINE_LANG', 'ro'),
    'allow_paid' => env('NINE_ALLOW_PAID', false),
    'account' => env('NINE_ACCOUNT', 'default'),
    'timeout' => 30,
];
