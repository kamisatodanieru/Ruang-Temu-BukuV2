<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CaptchaService;
use App\Support\EmailNormalizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidationValidator;

class PasswordResetLinkController extends Controller
{
    public const GENERIC_RESET_LINK_MESSAGE = 'Jika alamat email tersebut terdaftar, tautan atur ulang kata sandi telah dikirimkan.';

    public function create(): Response
    {
        return response()
            ->view('auth.forgot-password')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    /**
     * Proses permintaan tautan reset password dengan CAPTCHA dan respons generik
     * agar tidak membocorkan keberadaan akun (mencegah user enumeration & spam email).
     */
    public function store(Request $request, CaptchaService $captchaService): RedirectResponse
    {
        $rules = [
            'email' => ['required', 'string', 'email', 'max:150', EmailNormalizer::validationRule()],
        ];

        $messages = [
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'captcha.required' => 'Kode keamanan (CAPTCHA) wajib diisi.',
        ];

        $captchaEnabled = (bool) config('captcha.enabled', true);
        if ($captchaEnabled) {
            $rules['captcha'] = ['required', 'string', 'max:20'];
            $rules['captcha_token'] = ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'];
        }

        $validator = Validator::make($request->all(), $rules, $messages);

        if ($captchaEnabled) {
            $validator->after(function (ValidationValidator $v) use ($request, $captchaService): void {
                $rawToken = $request->input('captcha_token');
                $captchaToken = is_string($rawToken) ? $rawToken : null;

                if ($v->errors()->has('captcha')) {
                    $captchaService->forget($request, CaptchaService::CONTEXT_FORGOT_PASSWORD, $captchaToken);

                    return;
                }

                if (! $captchaService->verifyAndConsume($request, CaptchaService::CONTEXT_FORGOT_PASSWORD, $request->input('captcha'), $captchaToken)) {
                    $v->errors()->add('captcha', 'Kode keamanan (CAPTCHA) tidak sesuai atau sudah kedaluwarsa. Silakan coba lagi.');
                }
            });
        }

        if ($validator->fails()) {
            throw (new ValidationException($validator))->redirectTo(route('password.request'));
        }

        $email = EmailNormalizer::normalize((string) $request->input('email'));
        $timeboxMicroseconds = max(0, (int) config('auth.timing_equalization_ms', 500)) * 1000;

        (new Timebox)->call(static function () use ($email): void {
            $user = User::query()->where('email', $email)->first();
            if ($user !== null && $user->isActive()) {
                Password::sendResetLink(['email' => $email]);
            }
        }, $timeboxMicroseconds);

        return redirect()
            ->route('password.request')
            ->with('status', self::GENERIC_RESET_LINK_MESSAGE);
    }
}
