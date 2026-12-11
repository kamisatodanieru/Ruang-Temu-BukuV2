<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Midtrans Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration options for Midtrans Payment Gateway.
    | Server Key and Client Key can be obtained from your Midtrans Dashboard.
    |
    */

    'server_key' => env('MIDTRANS_SERVER_KEY', ''),
    'client_key' => env('MIDTRANS_CLIENT_KEY', ''),
    'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
    'is_sanitized' => (bool) env('MIDTRANS_IS_SANITIZED', true),
    'is_3ds' => (bool) env('MIDTRANS_IS_3DS', true),
    'enabled_payments' => array_values(array_filter(array_map(
        static fn (string $channel): string => trim($channel),
        explode(',', (string) env('MIDTRANS_ENABLED_PAYMENTS', 'other_qris'))
    ))),
    'verify_webhook_via_api' => (bool) env('MIDTRANS_VERIFY_WEBHOOK_VIA_API', true),
];
