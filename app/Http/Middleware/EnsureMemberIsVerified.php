<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMemberIsVerified
{
    /**
     * Kunci fitur peminjaman dan pembayaran denda hingga Anggota terverifikasi oleh Petugas.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $user->loadMissing('role');

        if (! $user->requiresMemberVerification()) {
            return $next($request);
        }

        $message = 'Akun Anda belum terverifikasi. Silakan unggah foto KTM dan tunggu verifikasi Petugas sebelum mengajukan peminjaman.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'redirect' => route('member.verification.show'),
            ], 403);
        }

        return redirect()
            ->route('member.verification.show')
            ->with('error', $message);
    }
}
