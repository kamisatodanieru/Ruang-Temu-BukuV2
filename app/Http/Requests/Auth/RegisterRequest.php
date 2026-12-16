<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Services\CaptchaService;
use App\Services\MemberVerificationService;
use App\Support\EmailNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:150', EmailNormalizer::validationRule(), Rule::unique(User::class, 'email')],
            'identity_number' => ['required', 'string', 'min:5', 'max:32', 'regex:/^[A-Za-z0-9\s-]+$/'],
            'password' => ['required', 'string', 'confirmed', 'min:15', 'max:64', Password::min(15)->max(64)],
        ];

        if ((bool) config('captcha.enabled', true)) {
            $rules['captcha'] = ['required', 'string', 'max:20'];
            $rules['captcha_token'] = ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama lengkap wajib diisi.',
            'name.max' => 'Nama lengkap maksimal 150 karakter.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'email.unique' => 'Alamat email sudah terdaftar.',
            'identity_number.required' => 'Nomor KTM / identitas wajib diisi.',
            'identity_number.min' => 'Nomor KTM / identitas minimal 5 karakter.',
            'identity_number.max' => 'Nomor KTM / identitas maksimal 32 karakter.',
            'identity_number.regex' => 'Nomor KTM / identitas hanya boleh berisi huruf, angka, spasi, atau tanda hubung.',
            'password.required' => 'Kata sandi wajib diisi.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
            'password.min' => 'Kata sandi minimal 15 karakter.',
            'password.max' => 'Kata sandi maksimal 64 karakter.',
            'captcha.required' => 'Kode keamanan (CAPTCHA) wajib diisi.',
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $validator->errors()->has('identity_number')) {
                    $verificationService = app(MemberVerificationService::class);
                    $normalizedIdentity = $verificationService->normalizeIdentityNumber((string) $this->input('identity_number', ''));

                    if (strlen($normalizedIdentity) < 5) {
                        $validator->errors()->add('identity_number', 'Nomor KTM / identitas minimal 5 karakter alfanumerik.');
                    } else {
                        $identityHash = $verificationService->hashIdentityNumber($normalizedIdentity);
                        if (User::query()->where('identity_hash', $identityHash)->exists()) {
                            $validator->errors()->add('identity_number', 'Nomor KTM / identitas sudah terdaftar pada akun lain.');
                        }
                    }
                }

                if (! (bool) config('captcha.enabled', true)) {
                    return;
                }

                $captchaService = app(CaptchaService::class);
                $rawToken = $this->input('captcha_token');
                $captchaToken = is_string($rawToken) ? $rawToken : null;

                if ($validator->errors()->has('captcha')) {
                    $captchaService->forget($this, CaptchaService::CONTEXT_REGISTER, $captchaToken);

                    return;
                }

                if (! $captchaService->verifyAndConsume($this, CaptchaService::CONTEXT_REGISTER, $this->input('captcha'), $captchaToken)) {
                    $validator->errors()->add('captcha', 'Kode keamanan (CAPTCHA) tidak sesuai atau sudah kedaluwarsa. Silakan coba lagi.');
                }
            },
        ];
    }
}
