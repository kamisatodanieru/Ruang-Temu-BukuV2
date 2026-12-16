<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    /**
     * Pastikan akun pengguna yang sedang login masih berstatus aktif.
     * Jika status berubah menjadi inactive saat session aktif, paksa logout dan hapus session.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check() && $request->attributes->get('_rtb_active_verified') !== true) {
            $user = $request->user()?->fresh(['role']);

            if ($user === null || ! $user->canAuthenticate()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()
                    ->route('login')
                    ->withErrors(['email' => 'Akun Anda tidak aktif. Silakan hubungi administrator perpustakaan.']);
            }

            $request->attributes->set('_rtb_active_verified', true);
        }

        return $next($request);
    }
}
