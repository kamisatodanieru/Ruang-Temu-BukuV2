<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\PasswordRecoveryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rules\Password;

class PasswordRecoveryController extends Controller
{
    public function show(string $token, PasswordRecoveryService $recoveryService): Response
    {
        $recoveryToken = $recoveryService->findValidToken($token);
        $statusCode = $recoveryToken !== null ? 200 : 410;

        return response()
            ->view('auth.password-recovery', [
                'token' => $token,
                'recoveryToken' => $recoveryToken,
            ], $statusCode)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request, string $token, PasswordRecoveryService $recoveryService): RedirectResponse
    {
        $validated = $request->validate([
            'confirmation_code' => ['required', 'string', 'min:8', 'max:16'],
            'password' => ['required', 'string', 'confirmed', 'min:15', 'max:64', Password::min(15)->max(64)],
        ], [
            'confirmation_code.required' => 'Kode konfirmasi out-of-band wajib diisi.',
            'confirmation_code.min' => 'Kode konfirmasi minimal 8 karakter.',
            'confirmation_code.max' => 'Kode konfirmasi maksimal 16 karakter.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'password.min' => 'Kata sandi baru minimal 15 karakter.',
            'password.max' => 'Kata sandi baru maksimal 64 karakter.',
        ]);

        $recoveryService->redeemRecoveryToken(
            plainToken: $token,
            rawCode: (string) $validated['confirmation_code'],
            newPassword: (string) $validated['password'],
            request: $request,
        );

        return redirect()
            ->route('login')
            ->with('status', 'Kata sandi Anda berhasil diatur ulang. Seluruh sesi lama telah dihentikan; silakan masuk dengan kata sandi baru.');
    }
}
