<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\ActivityLogger;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class AuthenticatedSessionController extends Controller
{
    public function create(): Response
    {
        return response()
            ->view('auth.login')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    /**
     * Proses autentikasi dan regenerasi session (atau arahkan ke verifikasi 2FA jika aktif).
     */
    public function store(LoginRequest $request, TwoFactorService $twoFactorService): RedirectResponse
    {
        $user = $request->validateCredentials();
        $allowRemember = $user->isAnggota() && $request->boolean('remember');

        if ($user->hasTwoFactorEnabled()) {
            $twoFactorService->beginChallenge($request, $user, $allowRemember);

            return redirect()->route('two-factor.challenge');
        }

        Auth::login($user, $allowRemember);
        $request->session()->regenerate();

        $request->session()->put([
            'auth.session_started_at' => now()->getTimestamp(),
            'auth.user_agent_hash' => hash('sha256', (string) $request->userAgent()),
            'auth.session_user_id' => $user->getAuthIdentifier(),
        ]);

        $user->last_login_at = now();
        $user->save();

        ActivityLogger::record(
            action: 'auth.login',
            description: 'Pengguna berhasil masuk.',
            subject: $user,
            actor: $user,
            request: $request,
        );

        if ($user->requiresTwoFactorSetup()) {
            return redirect()
                ->to(route('profile.edit').'#keamanan-2fa')
                ->with('error', 'Akun Admin dan Petugas wajib mengaktifkan 2FA Biometrik sebelum dapat mengakses menu operasional.');
        }

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Akhiri session yang terautentikasi (wajib melalui metode POST).
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user !== null) {
            ActivityLogger::record(
                action: 'auth.logout',
                description: 'Pengguna keluar dari sistem.',
                subject: $user,
                actor: $user,
                request: $request,
            );
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Anda telah berhasil keluar.');
    }
}
