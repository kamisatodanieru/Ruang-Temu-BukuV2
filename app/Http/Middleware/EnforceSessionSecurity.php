<?php

namespace App\Http\Middleware;

use App\Services\ActivityLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceSessionSecurity
{
    /**
     * Terapkan proteksi anti-session-hijacking untuk pengguna terautentikasi:
     * - Blokir persistent remember-me pada peran istimewa (Admin & Petugas)
     * - Ikat sesi ke hash User-Agent
     * - Batas umur sesi absolut (absolute timeout)
     * - Paksa header no-store pada respons halaman terautentikasi
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check() || ! $request->hasSession()) {
            return $next($request);
        }

        $user = $request->user();
        $session = $request->session();

        if ($user === null) {
            return $next($request);
        }

        if (Auth::guard('web')->viaRemember() && ($user->isAdmin() || $user->isPetugas())) {
            ActivityLogger::record(
                action: 'auth.session_remember_blocked',
                description: 'Sesi persistent remember-me ditolak untuk akun istimewa.',
                subject: $user,
                actor: $user,
                request: $request,
            );

            return $this->terminateSession($request, 'Sesi Anda telah berakhir. Silakan masuk kembali.');
        }

        if ((bool) config('session.bind_user_agent', true)) {
            $currentUaHash = hash('sha256', (string) $request->userAgent());
            $storedUaHash = $session->get('auth.user_agent_hash');

            if (! is_string($storedUaHash) || $storedUaHash === '') {
                $session->put('auth.user_agent_hash', $currentUaHash);
            } elseif (! hash_equals($storedUaHash, $currentUaHash)) {
                ActivityLogger::record(
                    action: 'auth.session_hijack_suspected',
                    description: 'Terdeteksi perubahan User-Agent pada sesi aktif; sesi diputus otomatis.',
                    subject: $user,
                    actor: $user,
                    request: $request,
                );

                return $this->terminateSession(
                    $request,
                    'Sesi Anda diakhiri demi keamanan karena terdeteksi perubahan perangkat/peramban. Silakan masuk kembali.'
                );
            }
        }

        $nowTs = now()->getTimestamp();
        $startedAt = $session->get('auth.session_started_at');
        $maxSeconds = max(60, (int) config('session.absolute_lifetime', 480) * 60);

        if (! is_int($startedAt) && ! is_numeric($startedAt)) {
            $session->put('auth.session_started_at', $nowTs);
        } elseif (($nowTs - (int) $startedAt) >= $maxSeconds) {
            ActivityLogger::record(
                action: 'auth.session_expired',
                description: 'Sesi diakhiri karena mencapai batas waktu maksimum absolut.',
                subject: $user,
                actor: $user,
                request: $request,
            );

            return $this->terminateSession(
                $request,
                'Batas waktu maksimum sesi Anda telah berakhir. Silakan masuk kembali.'
            );
        }

        $session->put('auth.session_user_id', $user->getAuthIdentifier());

        $response = $next($request);

        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }

    private function terminateSession(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 401);
        }

        return redirect()
            ->route('login')
            ->withErrors(['email' => $message]);
    }
}
