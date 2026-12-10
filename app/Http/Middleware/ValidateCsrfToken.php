<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken as BaseValidateCsrfToken;

class ValidateCsrfToken extends BaseValidateCsrfToken
{
    /**
     * Nonaktifkan pengiriman cookie XSRF-TOKEN untuk mengurangi fingerprint framework,
     * karena seluruh form & fetch aplikasi menggunakan @csrf dan <meta name="csrf-token">.
     *
     * @var bool
     */
    protected $addHttpCookie = false;

    /**
     * URI yang dikecualikan dari verifikasi CSRF (webhook server-to-server Midtrans).
     *
     * @var array<int, string>
     */
    protected $except = [
        'midtrans/notification',
    ];
}
