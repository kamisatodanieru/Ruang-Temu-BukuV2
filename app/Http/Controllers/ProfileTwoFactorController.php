<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\WebAuthnCredential;
use App\Services\ActivityLogger;
use App\Services\TwoFactorService;
use App\Services\WebAuthnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProfileTwoFactorController extends Controller
{
    public function __construct(
        private readonly WebAuthnService $webAuthnService,
        private readonly TwoFactorService $twoFactorService,
    ) {}

    public function registrationOptions(Request $request): JsonResponse
    {
        $user = $request->user();
        Gate::authorize('updateProfile', $user);

        if (! $this->hasRecentPasswordConfirmation($request)) {
            $request->session()->put('url.intended', route('profile.edit').'#keamanan-2fa');

            return response()->json([
                'message' => 'Konfirmasi kata sandi diperlukan sebelum mendaftarkan perangkat biometrik.',
                'confirm_url' => route('password.confirm'),
            ], 423);
        }

        $options = $this->webAuthnService->createRegistrationOptions($user, $request);

        return response()->json($options);
    }

    public function storeCredential(Request $request): JsonResponse
    {
        $user = $request->user();
        Gate::authorize('updateProfile', $user);

        if (! $this->hasRecentPasswordConfirmation($request)) {
            $request->session()->put('url.intended', route('profile.edit').'#keamanan-2fa');

            return response()->json([
                'message' => 'Konfirmasi kata sandi diperlukan sebelum menyimpan perangkat biometrik.',
                'confirm_url' => route('password.confirm'),
            ], 423);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'clientDataJSON' => ['required', 'string', 'max:4096'],
            'attestationObject' => ['required', 'string', 'max:16384'],
            'transports' => ['nullable', 'array', 'max:5'],
            'transports.*' => ['string', 'max:20'],
        ], [
            'name.required' => 'Nama perangkat wajib diisi.',
            'name.min' => 'Nama perangkat minimal 2 karakter.',
            'name.max' => 'Nama perangkat maksimal 100 karakter.',
            'clientDataJSON.required' => 'Data pendaftaran WebAuthn tidak lengkap.',
            'attestationObject.required' => 'Objek atestasi WebAuthn tidak lengkap.',
        ]);

        try {
            $credential = $this->webAuthnService->verifyAndStoreRegistration(
                user: $user,
                request: $request,
                payload: $validated,
                deviceName: (string) $validated['name'],
            );
        } catch (ValidationException $e) {
            return response()->json([
                'message' => $e->validator->errors()->first() ?: 'Gagal mendaftarkan perangkat biometrik.',
            ], 422);
        }

        $generatedCodes = $this->twoFactorService->activateIfNeeded($user);

        ActivityLogger::record(
            action: ActivityLog::ACTION_2FA_CREDENTIAL_REGISTERED,
            description: "Perangkat biometrik '{$credential->name}' didaftarkan untuk akun {$user->email}.",
            subject: $user,
            actor: $user,
            request: $request,
        );

        if ($generatedCodes !== null) {
            $request->session()->flash('two_factor_recovery_codes', $generatedCodes);
            $request->session()->flash('success', '2FA Biometrik aktif! Simpan 8 kode pemulihan di bawah ini di tempat aman.');
        } else {
            $request->session()->flash('success', "Perangkat biometrik '{$credential->name}' berhasil ditambahkan.");
        }

        return response()->json([
            'message' => 'Perangkat biometrik berhasil didaftarkan.',
            'reload' => true,
        ]);
    }

    public function destroyCredential(Request $request, WebAuthnCredential $credential): RedirectResponse
    {
        $user = $request->user()->loadMissing('role');
        Gate::authorize('updateProfile', $user);

        if ($credential->user_id !== $user->id) {
            ActivityLogger::record(
                action: ActivityLog::ACTION_ACCESS_DENIED,
                description: "Penolakan akses lintas kepemilikan saat menghapus kredensial WebAuthn #{$credential->id}.",
                subject: $credential,
                actor: $user,
                request: $request,
            );

            abort(404);
        }

        if (! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('profile.edit').'#keamanan-2fa',
                'Konfirmasi kata sandi diperlukan sebelum menghapus perangkat biometrik.',
            );
        }

        $deviceName = $credential->name;

        try {
            $this->twoFactorService->deleteCredential($user, $credential);
        } catch (ValidationException $e) {
            return redirect()
                ->to(route('profile.edit').'#keamanan-2fa')
                ->withErrors($e->errors());
        }

        ActivityLogger::record(
            action: ActivityLog::ACTION_2FA_CREDENTIAL_DELETED,
            description: "Perangkat biometrik '{$deviceName}' dihapus dari akun {$user->email}.",
            subject: $user,
            actor: $user,
            request: $request,
        );

        return redirect()
            ->to(route('profile.edit').'#keamanan-2fa')
            ->with('success', "Perangkat biometrik '{$deviceName}' berhasil dihapus.");
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $user = $request->user();
        Gate::authorize('updateProfile', $user);

        if (! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('profile.edit').'#keamanan-2fa',
                'Konfirmasi kata sandi diperlukan sebelum membuat ulang kode pemulihan 2FA.',
            );
        }

        if (! $user->hasTwoFactorEnabled()) {
            return redirect()
                ->to(route('profile.edit').'#keamanan-2fa')
                ->with('error', 'Aktifkan minimal 1 perangkat biometrik sebelum membuat kode pemulihan.');
        }

        $codes = $this->twoFactorService->generateRecoveryCodes($user);

        ActivityLogger::record(
            action: ActivityLog::ACTION_2FA_RECOVERY_REGENERATED,
            description: "Pengguna membuat ulang kode pemulihan 2FA untuk akun {$user->email}.",
            subject: $user,
            actor: $user,
            request: $request,
        );

        return redirect()
            ->to(route('profile.edit').'#keamanan-2fa')
            ->with('two_factor_recovery_codes', $codes)
            ->with('success', 'Kode pemulihan baru berhasil dibuat. Seluruh kode lama kini tidak berlaku.');
    }
}
