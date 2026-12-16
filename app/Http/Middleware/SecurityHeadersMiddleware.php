<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    /**
     * Tambahkan security headers dasar yang aman untuk aplikasi web.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        if (function_exists('header_remove')) {
            @header_remove('X-Powered-By');
        }
        $response->headers->remove('X-Powered-By');
        $response->headers->remove('X-RateLimit-Limit');
        $response->headers->remove('X-RateLimit-Remaining');
        if ($response->getStatusCode() === 405) {
            $response->headers->remove('Allow');
        }

        // Hanya sertakan origin Midtrans di CSP pada halaman pembayaran denda agar tidak membocorkan vendor/mode di halaman publik
        $allowMidtrans = $request->routeIs('member.loans.show');
        $isMidtransProduction = (bool) config('midtrans.is_production', false);
        $midtransAppOrigin = $isMidtransProduction ? 'https://app.midtrans.com' : 'https://app.sandbox.midtrans.com';
        $midtransApiOrigin = $isMidtransProduction ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';

        $scriptSrc = $allowMidtrans
            ? "script-src 'self' 'nonce-{$nonce}' {$midtransAppOrigin} {$midtransApiOrigin}"
            : "script-src 'self' 'nonce-{$nonce}'";
        $frameSrc = $allowMidtrans
            ? "frame-src 'self' {$midtransAppOrigin}"
            : "frame-src 'self'";
        $connectSrc = $allowMidtrans
            ? "connect-src 'self' {$midtransAppOrigin} {$midtransApiOrigin}"
            : "connect-src 'self'";

        $csp = implode('; ', [
            "default-src 'self'",
            $scriptSrc,
            "style-src 'self' 'nonce-{$nonce}'",
            "font-src 'self' data:",
            "img-src 'self' data: blob:",
            $frameSrc,
            $connectSrc,
            "frame-ancestors 'self'",
            "form-action 'self'",
            "base-uri 'self'",
            "object-src 'none'",
        ]);

        $response->headers->set('Content-Security-Policy', $csp);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        // Pastikan seluruh cookie respons memiliki flag HttpOnly dan Secure pada koneksi HTTPS
        foreach ($response->headers->getCookies() as $cookie) {
            $updatedCookie = $cookie;
            if (! $updatedCookie->isHttpOnly()) {
                $updatedCookie = $updatedCookie->withHttpOnly(true);
            }
            if (($request->isSecure() || (bool) config('session.secure')) && ! $updatedCookie->isSecure()) {
                $updatedCookie = $updatedCookie->withSecure(true);
            }
            if ($updatedCookie !== $cookie) {
                $response->headers->setCookie($updatedCookie);
            }
        }

        // Cegah Open Redirect lintas domain pada respons 3xx dan kosongkan body untuk mencegah Big Redirect Detected
        if ($response->isRedirection()) {
            $location = $response->headers->get('Location');
            if (is_string($location) && ! $this->isSafeRedirectLocation($location, $request)) {
                $response->headers->set('Location', url('/'));
            }
            $response->setContent('');
        }

        return $response;
    }

    /**
     * Pastikan tujuan redirect tetap same-origin (mencegah Open Redirect via Referer / Host spoofing).
     */
    private function isSafeRedirectLocation(string $location, Request $request): bool
    {
        $trimmed = trim($location);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }

        // Path relatif internal aman (tolak protocol-relative //evil.com dan /\evil.com)
        if (str_starts_with($trimmed, '/')) {
            return ! str_starts_with($trimmed, '//') && ! str_starts_with($trimmed, '/\\');
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed)) {
            return false;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        // Tolak URL dengan userinfo (mis. https://trusted.test@evil.com)
        if (isset($parsed['user']) || isset($parsed['pass'])) {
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
