<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Support\EmailNormalizer;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;

class NewPasswordController extends Controller
{
    public function create(Request $request): Response
    {
        return response()
            ->view('auth.reset-password', ['request' => $request])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    /**
     * Proses penyimpanan password baru menggunakan token broker Laravel.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:150', EmailNormalizer::validationRule()],
            'password' => ['required', 'string', 'confirmed', 'min:15', 'max:64', Rules\Password::min(15)->max(64)],
        ], [
            'token.required' => 'Token atur ulang kata sandi tidak valid.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'password.min' => 'Kata sandi minimal 15 karakter.',
            'password.max' => 'Kata sandi maksimal 64 karakter.',
        ]);

        $credentials = [
            'email' => EmailNormalizer::normalize((string) $request->input('email')),
            'password' => (string) $request->input('password'),
            'password_confirmation' => (string) $request->input('password_confirmation'),
            'token' => (string) $request->input('token'),
        ];

        $timeboxMicroseconds = max(0, (int) config('auth.timing_equalization_ms', 500)) * 1000;

        $status = (new Timebox)->call(function (Timebox $timebox) use ($credentials, $request): string {
            $targetUser = User::query()->where('email', $credentials['email'])->first();
            if ($targetUser === null || ! $targetUser->isActive()) {
                return (string) Password::INVALID_USER;
            }

            $result = Password::reset(
                $credentials,
                function (User $user) use ($request): void {
                    $user->forceFill([
                        'password' => Hash::make((string) $request->string('password')),
                        'remember_token' => Str::random(60),
                    ])->save();

                    // Akhiri seluruh session aktif pengguna dan hanguskan token pemulihan out-of-band yang masih tertunda
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                    DB::table('password_recovery_tokens')->where('user_id', $user->id)->delete();

                    event(new PasswordReset($user));

                    ActivityLogger::record(
                        action: 'auth.password_reset',
                        description: 'Password akun berhasil diatur ulang melalui token.',
                        subject: $user,
                        actor: $user,
                        request: $request,
                    );
                }
            );

            if ($result === Password::PASSWORD_RESET) {
                $timebox->returnEarly();
            }

            return (string) $result;
        }, $timeboxMicroseconds);

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('status', 'Kata sandi Anda berhasil diperbarui. Silakan masuk dengan kata sandi baru.');
        }

        throw ValidationException::withMessages([
            'email' => ['Token atur ulang kata sandi tidak valid atau sudah kedaluwarsa.'],
        ]);
    }
}
