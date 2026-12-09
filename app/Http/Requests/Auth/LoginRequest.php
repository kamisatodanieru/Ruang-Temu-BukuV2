<?php

namespace App\Http\Requests\Auth;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CaptchaService;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class LoginRequest extends FormRequest
{
    public const MAX_ATTEMPTS = 3;

    /**
     * Batas percobaan gagal global per alamat IP untuk mencegah password spraying lintas akun.
     */
    public const MAX_IP_ATTEMPTS = 20;

    /**
     * Batas percobaan gagal global per email lintas IP untuk menahan serangan terdistribusi.
     */
    public const MAX_GLOBAL_EMAIL_ATTEMPTS = 15;

    /**
     * Cache hash dummy per bcrypt cost factor agar waktu komputasi setara akun nyata.
     *
     * @var array<int, string>
     */
    private static array $dummyHashes = [];

    /**
     * Masa berlaku jendela perhitungan percobaan gagal (1 jam).
     */
    private const ATTEMPT_DECAY_SECONDS = 3600;

    /**
     * Masa berlaku jendela percobaan gagal per IP (10 menit) dan durasi blokir IP (15 menit).
     */
    private const IP_DECAY_SECONDS = 600;

    private const IP_LOCKOUT_SECONDS = 900;

    /**
     * Masa berlaku jendela percobaan gagal per email lintas IP (15 menit) dan durasi blokir (5 menit).
     */
    private const GLOBAL_EMAIL_DECAY_SECONDS = 900;

    private const GLOBAL_EMAIL_LOCKOUT_SECONDS = 300;

    /**
     * Masa berlaku penyimpanan riwayat tier hukuman (24 jam).
     */
    private const TIER_DECAY_SECONDS = 86400;

    /**
     * Durasi timeout bertingkat berdasarkan level tier (dalam detik):
     * Tier 1 = 60 detik (1 menit)
     * Tier 2 = 300 detik (5 menit)
     * Tier 3 = 900 detik (15 menit)
     * Tier 4+ = 3600 detik (1 jam)
     *
     * @var array<int, int>
     */
    private const LOCKOUT_TIERS = [
        1 => 60,
        2 => 300,
        3 => 900,
        4 => 3600,
    ];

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
            'email' => ['required', 'string', 'email', 'max:150'],
            'password' => ['required', 'string'],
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
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'password.required' => 'Password wajib diisi.',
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
                if (! (bool) config('captcha.enabled', true)) {
                    return;
                }

                $captchaService = app(CaptchaService::class);
                $rawToken = $this->input('captcha_token');
                $captchaToken = is_string($rawToken) ? $rawToken : null;

                if ($validator->errors()->has('captcha')) {
                    $captchaService->forget($this, CaptchaService::CONTEXT_LOGIN, $captchaToken);

                    return;
                }

                if (! $captchaService->verifyAndConsume($this, CaptchaService::CONTEXT_LOGIN, $this->input('captcha'), $captchaToken)) {
                    $validator->errors()->add('captcha', 'Kode keamanan (CAPTCHA) tidak sesuai atau sudah kedaluwarsa. Silakan coba lagi.');
                }
            },
        ];
    }

    /**
     * Autentikasi kredensial request dengan progressive rate limiting (3x gagal -> 1m, 15m, 1j),
     * pesan generik, dan pemeriksaan status akun.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $email = Str::lower((string) $this->string('email'));
        $password = (string) $this->string('password');

        $user = User::query()->with('role')->where('email', $email)->first();

        if ($user === null) {
            Hash::check($password, $this->dummyPasswordHash());
            $this->recordFailedAttempt(
                email: $email,
                reason: 'email tidak terdaftar',
            );
        }

        if (! Hash::check($password, $user->password)) {
            $this->recordFailedAttempt(
                email: $email,
                reason: 'password salah',
                subject: $user,
            );
        }

        if (! $user->isActive()) {
            $this->recordFailedAttempt(
                email: $email,
                reason: 'akun tidak aktif',
                subject: $user,
                customMessage: 'Akun Anda tidak aktif. Silakan hubungi administrator perpustakaan.',
            );
        }

        // Larang cookie "Ingat saya" persisten untuk peran istimewa (Admin & Petugas)
        $allowRemember = $user->isAnggota() && $this->boolean('remember');
        Auth::login($user, $allowRemember);

        $this->clearRateLimitingState();
        Cache::put($this->knownIpCacheKey(), true, now()->addDays(30));
    }

    /**
     * Bangkitkan dan cache dummy bcrypt hash dengan rounds yang sama persis seperti akun terdaftar.
     */
    public function dummyPasswordHash(): string
    {
        $rounds = (int) config('hashing.bcrypt.rounds', 12);

        return self::$dummyHashes[$rounds] ??= Hash::make('rtb-dummy-timing-equalizer-secret-key', [
            'rounds' => $rounds,
        ]);
    }

    /**
     * Pastikan percobaan login tidak sedang berada dalam masa lockout (baik per IP, per akun|IP, maupun lintas IP).
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (RateLimiter::tooManyAttempts($this->ipLockoutKey(), 1)) {
            event(new Lockout($this));

            $this->logThrottledLockoutAttempt($this->ipLockoutKey(), 'alamat IP sedang diblokir sementara');

            $seconds = RateLimiter::availableIn($this->ipLockoutKey());

            throw ValidationException::withMessages([
                'email' => $this->formatLockoutMessage($seconds),
            ]);
        }

        if (RateLimiter::tooManyAttempts($this->lockoutKey(), 1)) {
            event(new Lockout($this));

            $this->logThrottledLockoutAttempt($this->lockoutKey(), 'akun sedang dikunci sementara karena terlalu banyak percobaan');

            $seconds = RateLimiter::availableIn($this->lockoutKey());

            throw ValidationException::withMessages([
                'email' => $this->formatLockoutMessage($seconds),
            ]);
        }

        if (RateLimiter::tooManyAttempts($this->globalEmailLockoutKey(), 1) && ! Cache::has($this->knownIpCacheKey())) {
            event(new Lockout($this));

            $this->logThrottledLockoutAttempt($this->globalEmailLockoutKey(), 'email sedang dikunci sementara karena percobaan lintas IP');

            $seconds = RateLimiter::availableIn($this->globalEmailLockoutKey());

            throw ValidationException::withMessages([
                'email' => $this->formatLockoutMessage($seconds),
            ]);
        }
    }

    /**
     * Catat kegagalan login dan aktifkan timeout bertingkat apabila sudah mencapai 3 kali gagal.
     *
     * @throws ValidationException
     */
    private function recordFailedAttempt(
        string $email,
        string $reason,
        ?User $subject = null,
        ?string $customMessage = null,
    ): never {
        $ipAttempts = RateLimiter::hit($this->ipThrottleKey(), self::IP_DECAY_SECONDS);
        $attempts = RateLimiter::hit($this->throttleKey(), self::ATTEMPT_DECAY_SECONDS);
        $globalEmailAttempts = RateLimiter::hit($this->globalEmailThrottleKey(), self::GLOBAL_EMAIL_DECAY_SECONDS);

        if ($attempts >= self::MAX_ATTEMPTS) {
            $tier = ((int) Cache::get($this->tierKey(), 0)) + 1;
            Cache::put($this->tierKey(), $tier, self::TIER_DECAY_SECONDS);

            $lockoutSeconds = self::LOCKOUT_TIERS[min($tier, 4)];

            RateLimiter::clear($this->throttleKey());
            RateLimiter::hit($this->lockoutKey(), $lockoutSeconds);

            event(new Lockout($this));

            $this->logFailedLogin($email, "{$reason}; akun dikunci sementara", $subject);

            $seconds = RateLimiter::availableIn($this->lockoutKey());

            throw ValidationException::withMessages([
                'email' => $this->formatLockoutMessage($seconds),
            ]);
        }

        if ($ipAttempts >= self::MAX_IP_ATTEMPTS) {
            RateLimiter::clear($this->ipThrottleKey());
            RateLimiter::hit($this->ipLockoutKey(), self::IP_LOCKOUT_SECONDS);

            event(new Lockout($this));

            $this->logFailedLogin($email, "{$reason}; alamat IP diblokir sementara", $subject);

            $seconds = RateLimiter::availableIn($this->ipLockoutKey());

            throw ValidationException::withMessages([
                'email' => $this->formatLockoutMessage($seconds),
            ]);
        }

        if ($globalEmailAttempts >= self::MAX_GLOBAL_EMAIL_ATTEMPTS) {
            RateLimiter::clear($this->globalEmailThrottleKey());
            RateLimiter::hit($this->globalEmailLockoutKey(), self::GLOBAL_EMAIL_LOCKOUT_SECONDS);

            if (! Cache::has($this->knownIpCacheKey())) {
                event(new Lockout($this));

                $this->logFailedLogin($email, "{$reason}; email dikunci sementara (lintas IP)", $subject);

                $seconds = RateLimiter::availableIn($this->globalEmailLockoutKey());

                throw ValidationException::withMessages([
                    'email' => $this->formatLockoutMessage($seconds),
                ]);
            }
        }

        $this->logFailedLogin($email, $reason, $subject);

        throw ValidationException::withMessages([
            'email' => $customMessage ?? 'Email atau password yang Anda masukkan salah.',
        ]);
    }

    private function logFailedLogin(string $email, string $reason, ?User $subject = null): void
    {
        ActivityLogger::record(
            action: ActivityLog::ACTION_LOGIN_FAILED,
            description: "Gagal login untuk email {$email} ({$reason}).",
            subject: $subject,
            actor: null,
            request: $this,
        );
    }

    private function logThrottledLockoutAttempt(string $lockoutKey, string $reason): void
    {
        if (! Cache::add($lockoutKey.'|logged', true, 60)) {
            return;
        }

        $email = Str::lower((string) $this->string('email'));

        $this->logFailedLogin($email, $reason);
    }

    private function clearRateLimitingState(): void
    {
        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear($this->lockoutKey());
        RateLimiter::clear($this->globalEmailThrottleKey());
        RateLimiter::clear($this->globalEmailLockoutKey());
        Cache::forget($this->tierKey());
        Cache::forget($this->lockoutKey().'|logged');
        Cache::forget($this->globalEmailLockoutKey().'|logged');
    }

    private function formatLockoutMessage(int $seconds): string
    {
        if ($seconds >= 60) {
            $minutes = (int) ceil($seconds / 60);

            return "Terlalu banyak percobaan login. Silakan coba lagi dalam {$seconds} detik ({$minutes} menit).";
        }

        return "Terlalu banyak percobaan login. Silakan coba lagi dalam {$seconds} detik.";
    }

    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->input('email', '')).'|'.$this->ip());
    }

    public function lockoutKey(): string
    {
        return $this->throttleKey().'|lockout';
    }

    public function tierKey(): string
    {
        return $this->throttleKey().'|tier';
    }

    public function ipThrottleKey(): string
    {
        return 'login-ip|'.$this->ip();
    }

    public function ipLockoutKey(): string
    {
        return $this->ipThrottleKey().'|lockout';
    }

    public function globalEmailThrottleKey(): string
    {
        return 'login-email|'.Str::transliterate(Str::lower((string) $this->input('email', '')));
    }

    public function globalEmailLockoutKey(): string
    {
        return $this->globalEmailThrottleKey().'|lockout';
    }

    public function knownIpCacheKey(): string
    {
        return 'login-known-ip|'.hash_hmac(
            'sha256',
            Str::lower((string) $this->input('email', '')).'|'.$this->ip(),
            (string) config('app.key', 'rtb-fallback-key'),
        );
    }
}
