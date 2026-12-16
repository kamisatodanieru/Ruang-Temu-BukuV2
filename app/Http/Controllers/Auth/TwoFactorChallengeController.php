<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\TwoFactorService;
use App\Services\WebAuthnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly TwoFactorService $twoFactorService,
        private readonly WebAuthnService $webAuthnService,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $state = $this->twoFactorService->resolvePendingState($request);
        if ($state === null) {
            return redirect()
                ->route('login')
                ->withErrors(['email' => 'Sesi verifikasi dua faktor tidak ditemukan atau telah berakhir. Silakan masuk kembali.']);
        }

        $user = $state['user'];

        return response()
            ->view('auth.two-factor-challenge', [
                'maskedEmail' => $this->maskEmail($user->email),
                'deviceCount' => $user->webAuthnCredentials()->count(),
                'hasRecoveryCodes' => $user->unusedRecoveryCodes()->exists(),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    public function webauthnOptions(Request $request): JsonResponse
    {
        $state = $this->twoFactorService->resolvePendingState($request);
        if ($state === null) {
            return response()->json([
                'message' => 'Sesi verifikasi dua faktor telah berakhir. Silakan masuk kembali.',
                'redirect' => route('login'),
            ], 401);
        }

        try {
            $options = $this->webAuthnService->createAuthenticationOptions($state['user'], $request);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->validator->errors()->first() ?: 'Perangkat biometrik tidak tersedia.',
            ], 422);
        }

        return response()->json($options);
    }

    public function verifyWebAuthn(Request $request): JsonResponse
    {
        $state = $this->twoFactorService->resolvePendingState($request);
        if ($state === null) {
            return response()->json([
                'message' => 'Sesi verifikasi dua faktor telah berakhir. Silakan masuk kembali.',
                'redirect' => route('login'),
            ], 401);
        }

        $validated = $request->validate([
            'id' => ['required', 'string', 'max:1024'],
            'rawId' => ['nullable', 'string', 'max:1024'],
            'clientDataJSON' => ['required', 'string', 'max:4096'],
            'authenticatorData' => ['required', 'string', 'max:4096'],
            'signature' => ['required', 'string', 'max:4096'],
        ], [
            'id.required' => 'Data kredensial biometrik tidak lengkap.',
            'clientDataJSON.required' => 'Data klien WebAuthn tidak lengkap.',
            'authenticatorData.required' => 'Data autentikator tidak lengkap.',
            'signature.required' => 'Tanda tangan kriptografi tidak lengkap.',
        ]);

        $user = $state['user'];

        try {
            $credential = $this->webAuthnService->verifyAuthentication($user, $request, $validated);
        } catch (ValidationException $e) {
            $reason = $e->validator->errors()->first() ?: 'verifikasi WebAuthn gagal';
            $terminated = $this->twoFactorService->recordFailedChallengeAttempt($request, $user, $reason);

            if ($terminated) {
                return response()->json([
                    'message' => 'Terlalu banyak percobaan verifikasi gagal. Silakan masuk ulang dari awal.',
                    'redirect' => route('login'),
                ], 401);
            }

            return response()->json([
                'message' => $reason,
            ], 422);
        }

        $this->twoFactorService->completeChallengeLogin(
            request: $request,
            user: $user,
            remember: $state['remember'],
            method: 'webauthn',
            deviceName: $credential->name,
        );

        $intended = redirect()->intended(route('dashboard'))->getTargetUrl();

        return response()->json([
            'message' => 'Verifikasi biometrik berhasil.',
            'redirect' => $intended,
        ]);
    }

    public function verifyRecoveryCode(Request $request): RedirectResponse
    {
        $state = $this->twoFactorService->resolvePendingState($request);
        if ($state === null) {
            return redirect()
                ->route('login')
                ->withErrors(['email' => 'Sesi verifikasi dua faktor telah berakhir. Silakan masuk kembali.']);
        }

        $validated = $request->validate([
            'recovery_code' => ['required', 'string', 'max:32'],
        ], [
            'recovery_code.required' => 'Kode pemulihan wajib diisi.',
        ]);

        $user = $state['user'];

        if (! $this->twoFactorService->verifyAndConsumeRecoveryCode($user, (string) $validated['recovery_code'])) {
            $terminated = $this->twoFactorService->recordFailedChallengeAttempt($request, $user, 'kode pemulihan tidak valid');

            if ($terminated) {
                return redirect()
                    ->route('login')
                    ->withErrors(['email' => 'Terlalu banyak percobaan verifikasi gagal. Silakan masuk ulang dari awal.']);
            }

            return redirect()
                ->route('two-factor.challenge')
                ->withInput(['tab' => 'recovery'])
                ->withErrors(['recovery_code' => 'Kode pemulihan tidak valid atau sudah pernah digunakan.']);
        }

        $this->twoFactorService->completeChallengeLogin(
            request: $request,
            user: $user,
            remember: $state['remember'],
            method: 'recovery_code',
        );

        return redirect()->intended(route('dashboard'));
    }

    public function cancel(Request $request): RedirectResponse
    {
        $this->twoFactorService->clearPendingChallenge($request, markClosed: true);

        return redirect()->route('login')->with('status', 'Proses masuk dibatalkan.');
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '***';
        }

        [$local, $domain] = $parts;
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.'***@'.$domain;
    }
}
