<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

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

    /**
     * Arahkan kembali hanya jika URL sebelumnya berasal dari origin aplikasi yang sah (anti-Open Redirect via Referer).
     */
    protected function safeRedirectBack(Request $request, string $fallbackUrl): RedirectResponse
    {
        $referer = trim((string) $request->headers->get('referer', ''));
        $candidate = $referer !== '' ? $referer : (string) $request->session()->previousUrl();

        if ($this->isSameOriginUrl($candidate, $request)) {
            return redirect()->to($candidate);
        }

        return redirect()->to($fallbackUrl);
    }

    /**
     * Verifikasi kepemilikan objek anggota; jika ditolak, catat audit log namun balas 404 seragam (anti-ID enumeration).
     */
    protected function authorizeOwnedResourceOrNotFound(Request $request, string $ability, Model $resource): void
    {
        if (Gate::allows($ability, $resource)) {
            return;
        }

        try {
            $actor = $request->user();
            $roleName = (string) ($actor?->role?->name ?? 'guest');
            ActivityLogger::record(
                action: ActivityLog::ACTION_ACCESS_DENIED,
                description: "Penolakan akses lintas kepemilikan (disamarkan 404) pada {$request->method()} /{$request->path()} oleh role {$roleName}.",
                subject: $resource,
                actor: $actor,
                request: $request,
            );
        } catch (Throwable) {
            // Jangan ganggu respons penolakan 404
        }

        abort(404);
    }

    private function isSameOriginUrl(string $url, Request $request): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }

        if (str_starts_with($trimmed, '/')) {
            return ! str_starts_with($trimmed, '//') && ! str_starts_with($trimmed, '/\\');
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parsed['user']) || isset($parsed['pass'])) {
            return false;
        }

        $allowedHosts = ['localhost', '127.0.0.1', '::1', '[::1]'];
        $appHost = parse_url((string) config('app.url', ''), PHP_URL_HOST);
        if (is_string($appHost) && $appHost !== '') {
            $allowedHosts[] = strtolower($appHost);
        } else {
            $requestHost = strtolower($request->getHost());
            if ($requestHost !== '') {
                $allowedHosts[] = $requestHost;
            }
        }

        return in_array($host, array_unique($allowedHosts), true);
    }
}
