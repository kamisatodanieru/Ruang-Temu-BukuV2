<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Relying Party (WebAuthn)
    |--------------------------------------------------------------------------
    |
    | Nama dan RP ID aplikasi untuk autentikasi biometrik / passkey (FIDO2).
    | Jika WEBAUTHN_RP_ID kosong, host diambil otomatis dari APP_URL sehingga
    | pindah dari localhost/Quick Tunnel ke domain tetap cukup lewat .env.
    |
    */
    'rp_name' => env('WEBAUTHN_RP_NAME', env('APP_NAME', 'Ruang Temu Buku')),

    'rp_id' => env('WEBAUTHN_RP_ID'),

    /*
    |--------------------------------------------------------------------------
    | Kebijakan Penegakan 2FA Peran Istimewa
    |--------------------------------------------------------------------------
    |
    | Jika aktif, Admin dan Petugas wajib mendaftarkan minimal 1 perangkat
    | biometrik sebelum dapat mengakses menu operasional.
    |
    */
    'enforce_for_privileged' => filter_var(env('WEBAUTHN_ENFORCE_PRIVILEGED', true), FILTER_VALIDATE_BOOLEAN),

    'challenge_ttl' => max(30, (int) env('WEBAUTHN_CHALLENGE_TTL', 120)),

    'pending_login_ttl' => max(60, (int) env('WEBAUTHN_PENDING_LOGIN_TTL', 300)),

    'max_challenge_attempts' => max(3, (int) env('WEBAUTHN_MAX_ATTEMPTS', 5)),

    'recovery_codes_count' => 8,

    'user_verification' => env('WEBAUTHN_USER_VERIFICATION', 'required'),

    'timeout_ms' => 60000,
];
