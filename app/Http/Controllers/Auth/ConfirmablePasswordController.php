<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ConfirmablePasswordController extends Controller
{
    public function show(): View
    {
        return view('auth.confirm-password');
    }

    /**
     * Validasi ulang kata sandi pengguna sebelum mengakses aksi sensitif.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'string', 'max:64'],
        ], [
            'password.required' => 'Kata sandi wajib diisi.',
        ]);

        $user = $request->user();

        if ($user === null || ! Auth::guard('web')->validate([
            'email' => $user->email,
            'password' => (string) $request->input('password'),
        ])) {
            ActivityLogger::record(
                action: 'auth.password_confirm_failed',
                description: 'Gagal mengonfirmasi ulang kata sandi untuk aksi sensitif.',
                subject: $user,
                actor: $user,
                request: $request,
            );

            throw ValidationException::withMessages([
                'password' => 'Kata sandi yang Anda masukkan tidak sesuai.',
            ]);
        }

        $request->session()->put('auth.password_confirmed_at', time());

        ActivityLogger::record(
            action: 'auth.password_confirmed',
            description: 'Berhasil mengonfirmasi ulang kata sandi.',
            subject: $user,
            actor: $user,
            request: $request,
        );

        return redirect()->intended(route('dashboard'));
    }
}
