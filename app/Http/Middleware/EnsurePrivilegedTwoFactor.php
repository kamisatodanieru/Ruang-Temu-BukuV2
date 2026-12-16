<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePrivilegedTwoFactor
{
    /**
     * Kunci menu operasional bagi Admin & Petugas sampai minimal 1 perangkat biometrik terdaftar.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $user->loadMissing('role');

        if (! $user->requiresTwoFactorSetup()) {
            return $next($request);
        }

        if ($request->routeIs(
            'profile.edit',
            'profile.two-factor.*',
            'password.confirm',
            'password.confirm.store',
            'logout',
        )) {
            return $next($request);
        }

        $message = 'Akun Admin dan Petugas wajib mengaktifkan 2FA Biometrik sebelum dapat mengakses menu operasional.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'redirect' => route('profile.edit').'#keamanan-2fa',
            ], 403);
        }

        return redirect()
            ->to(route('profile.edit').'#keamanan-2fa')
            ->with('error', $message);
    }
}
