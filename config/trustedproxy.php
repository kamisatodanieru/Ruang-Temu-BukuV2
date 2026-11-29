<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxy IP Addresses
    |--------------------------------------------------------------------------
    |
    | Daftar IP atau CIDR reverse proxy yang dipercaya untuk meneruskan header
    | X-Forwarded-* (mis. Cloudflare Tunnel lokal pada 127.0.0.1 / ::1).
    |
    */
    'proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1'))
    ))),
];
