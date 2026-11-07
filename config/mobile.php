<?php

return [
    'store_id' => env('POS_STORE_ID', hash('sha256', 'pos-store:'.env('APP_KEY', ''))),
    'token_days' => 90,
];
