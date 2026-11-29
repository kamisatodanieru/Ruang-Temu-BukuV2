<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Konfigurasi CAPTCHA Autentikasi Publik (Login & Registrasi)
    |--------------------------------------------------------------------------
    |
    | Mengaktifkan tantangan CAPTCHA gambar mandiri (tanpa layanan pihak ketiga)
    | untuk mencegah serangan bot otomatis, credential stuffing, dan spam akun.
    |
    */

    'enabled' => (bool) env('CAPTCHA_ENABLED', true),

    'length' => (int) env('CAPTCHA_LENGTH', 6),

    'ttl_seconds' => (int) env('CAPTCHA_TTL_SECONDS', 300),
];
