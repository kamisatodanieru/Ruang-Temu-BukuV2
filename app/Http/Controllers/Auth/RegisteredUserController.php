<?php

namespace App\Http\Controllers\Auth;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\MemberVerificationService;
use App\Support\EmailNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class RegisteredUserController extends Controller
{
    public function create(): Response
    {
        return response()
            ->view('auth.register')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    /**
     * Proses registrasi publik.
     * Selalu menetapkan role 'anggota' dan status 'pending_verification' dari sisi server.
     */
    public function store(RegisterRequest $request, MemberVerificationService $verificationService): RedirectResponse
    {
        $validated = $request->safe()->only(['name', 'email', 'identity_number', 'password']);
        $normalizedEmail = EmailNormalizer::normalize((string) $validated['email']);
        $normalizedIdentity = $verificationService->normalizeIdentityNumber((string) $validated['identity_number']);
        $identityHash = $verificationService->hashIdentityNumber($normalizedIdentity);
        $identityMasked = $verificationService->maskIdentityNumber($normalizedIdentity);

        try {
            DB::transaction(function () use ($validated, $normalizedEmail, $identityHash, $identityMasked, $request): User {
                $anggotaRole = Role::query()->firstOrCreate([
                    'name' => RoleName::Anggota->value,
                ]);

                $user = new User([
                    'name' => $validated['name'],
                    'email' => $normalizedEmail,
                    'password' => Hash::make($validated['password']),
                ]);

                // Ditetapkan secara eksplisit di server, tidak pernah dari input request
                $user->role_id = $anggotaRole->id;
                $user->status = UserStatus::PendingVerification;
                $user->identity_hash = $identityHash;
                $user->identity_masked = $identityMasked;
                $user->member_verified_at = null;
                $user->save();

                ActivityLogger::record(
                    action: 'user.registered',
                    description: "Registrasi akun anggota baru (menunggu verifikasi KTM): {$user->email}",
                    subject: $user,
                    actor: $user,
                    request: $request,
                );

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            if (User::query()->where('identity_hash', $identityHash)->exists()) {
                throw ValidationException::withMessages([
                    'identity_number' => 'Nomor KTM / identitas sudah terdaftar pada akun lain.',
                ]);
            }

            throw ValidationException::withMessages([
                'email' => 'Alamat email sudah terdaftar.',
            ]);
        }

        return redirect()->route('login')->with('status', 'Registrasi berhasil! Silakan masuk untuk mengunggah foto KTM dan menyelesaikan verifikasi keanggotaan.');
    }
}
