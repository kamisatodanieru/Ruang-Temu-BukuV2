<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user()->loadMissing('role');
        Gate::authorize('updateProfile', $user);

        $credentials = $user->webAuthnCredentials()
            ->select(['id', 'user_id', 'name', 'transports', 'last_used_at', 'created_at'])
            ->latest('id')
            ->get();

        $unusedRecoveryCodesCount = $user->unusedRecoveryCodes()->count();
        $isPrivilegedTwoFactorRequired = (bool) config('webauthn.enforce_for_privileged', true)
            && $user->isPrivilegedRole();

        return view('profile.edit', [
            'user' => $user,
            'credentials' => $credentials,
            'unusedRecoveryCodesCount' => $unusedRecoveryCodesCount,
            'passwordConfirmedRecently' => $this->hasRecentPasswordConfirmation($request),
            'isPrivilegedTwoFactorRequired' => $isPrivilegedTwoFactorRequired,
            'requiresTwoFactorSetup' => $user->requiresTwoFactorSetup(),
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        Gate::authorize('updateProfile', $user);

        $validated = $request->safe()->only(['name', 'email', 'password']);

        $oldEmail = $user->email;
        $emailChanged = mb_strtolower($validated['email']) !== mb_strtolower($oldEmail);
        $passwordChanged = isset($validated['password']) && is_string($validated['password']) && trim($validated['password']) !== '';

        $user->name = $validated['name'];
        $user->email = $validated['email'];

        if ($passwordChanged) {
            $user->password = Hash::make($validated['password']);
        }

        if ($emailChanged || $passwordChanged) {
            $user->remember_token = Str::random(60);
        }

        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => 'Alamat email sudah digunakan oleh akun lain.',
            ]);
        }

        if ($emailChanged || $passwordChanged) {
            DB::table('password_reset_tokens')
                ->whereIn('email', array_values(array_unique([
                    mb_strtolower($oldEmail),
                    mb_strtolower($user->email),
                ])))
                ->delete();

            DB::table('password_recovery_tokens')
                ->where('user_id', $user->id)
                ->delete();

            $request->session()->regenerate();

            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        ActivityLogger::record(
            action: 'profile.updated',
            description: 'Pengguna memperbarui data profil.',
            subject: $user,
            actor: $user,
            request: $request,
        );

        return redirect()->route('profile.edit')->with('success', 'Profil Anda berhasil diperbarui.');
    }
}
