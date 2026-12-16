<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\UserInvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rules\Password;

class InvitationController extends Controller
{
    public function show(string $token, UserInvitationService $invitationService): Response
    {
        $invitation = $invitationService->findValidInvitationByToken($token);
        $statusCode = $invitation !== null ? 200 : 410;

        return response()
            ->view('auth.invitation-accept', [
                'token' => $token,
                'invitation' => $invitation,
            ], $statusCode)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function accept(Request $request, string $token, UserInvitationService $invitationService): RedirectResponse
    {
        $validated = $request->validate([
            'activation_code' => ['required', 'string', 'min:8', 'max:16'],
            'password' => ['required', 'string', 'confirmed', 'min:15', 'max:64', Password::min(15)->max(64)],
        ], [
            'activation_code.required' => 'Kode aktivasi out-of-band wajib diisi.',
            'activation_code.min' => 'Kode aktivasi minimal 8 karakter.',
            'activation_code.max' => 'Kode aktivasi maksimal 16 karakter.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'password.min' => 'Kata sandi minimal 15 karakter.',
            'password.max' => 'Kata sandi maksimal 64 karakter.',
        ]);

        $invitationService->acceptInvitation(
            plainToken: $token,
            rawActivationCode: (string) $validated['activation_code'],
            newPassword: (string) $validated['password'],
            request: $request,
        );

        return redirect()
            ->route('login')
            ->with('status', 'Akun Anda berhasil diaktifkan! Silakan masuk menggunakan kata sandi baru Anda.');
    }
}
