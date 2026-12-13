<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Bakong KHQR Integration Settings
    |--------------------------------------------------------------------------
    |
    | Set BAKONG_API_TOKEN and BAKONG_MERCHANT_ACCOUNT_ID in your backend .env
    | file to enable live National Bank of Cambodia Bakong Open API checks.
    | Never expose BAKONG_API_TOKEN in React / Vite frontend code.
    |
    */

    'enabled' => (bool) env('BAKONG_ENABLED', false),

    'env' => env('BAKONG_ENV', 'sandbox'), // 'sandbox' | 'production'

    'api_base_url' => rtrim(
        (string) env('BAKONG_API_BASE_URL', 'https://api-bakong.nbc.gov.kh/v1'),
        '/'
    ),

    'api_token' => env('BAKONG_API_TOKEN'),

    'merchant_account_id' => env('BAKONG_MERCHANT_ACCOUNT_ID', 'roast_till@dev'),

    'merchant_name' => env('BAKONG_MERCHANT_NAME', 'Roast & Till Coffee'),

    'merchant_city' => env('BAKONG_MERCHANT_CITY', 'Phnom Penh'),

    'default_currency' => strtoupper((string) env('BAKONG_CURRENCY', 'USD')), // 'USD' | 'KHR'

    'qr_ttl_seconds' => (int) env('BAKONG_QR_TTL_SECONDS', 300),

    'exchange_rate_khr' => (int) env('EXCHANGE_RATE_KHR', 4100),

    /*
    |--------------------------------------------------------------------------
    | Local Sandbox Simulation
    |--------------------------------------------------------------------------
    |
    | When live Bakong credentials are not configured, allow explicit sandbox
    | testing from the checkout screen. Always forced off in production live
    | mode when BAKONG_ENABLED=true.
    |
    */
    'sandbox_mode' => (bool) env('BAKONG_SANDBOX_MODE', true),
];
