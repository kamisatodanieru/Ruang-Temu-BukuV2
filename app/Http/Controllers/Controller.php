<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Ambil nilai query string secara aman (menolak input array/objek dan membatasi panjang karakter).
     */
    protected function queryScalar(Request $request, string $key, int $maxLength = 150): string
    {
        $value = $request->query($key, '');

        if (! is_scalar($value)) {
            return '';
        }

        return mb_substr(trim((string) $value), 0, $maxLength);
    }

    /**
     * Periksa apakah pengguna baru saja mengonfirmasi ulang kata sandinya dalam batas timeout.
     */
    protected function hasRecentPasswordConfirmation(Request $request): bool
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        $timeout = (int) config('auth.password_timeout', 1800);

        return $confirmedAt > 0 && (time() - $confirmedAt) <= $timeout;
    }

    /**
     * Arahkan ke halaman konfirmasi kata sandi dengan intended URL GET yang aman.
     */
    protected function redirectForPasswordConfirmation(Request $request, string $intendedUrl, string $message): RedirectResponse
    {
        $request->session()->put('url.intended', $intendedUrl);

        return redirect()->route('password.confirm')->with('error', $message);
    }
}
