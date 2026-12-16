<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\TwoFactorRecoveryCode;
use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TwoFactorService
{
    public const SESSION_PENDING_KEY = 'auth.2fa_pending';

    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function beginChallenge(Request $request, User $user, bool $allowRemember): void
    {
        $request->session()->forget('webauthn.authentication_challenge');
        $request->session()->regenerate();

        $ttl = max(60, (int) config('webauthn.pending_login_ttl', 300));

        $request->session()->put(self::SESSION_PENDING_KEY, [
            'challenge_id' => bin2hex(random_bytes(16)),
            'user_id' => $user->id,
            'remember' => $user->isAnggota() && $allowRemember,
            'expires_at' => now()->addSeconds($ttl)->getTimestamp(),
            'ua_hash' => hash('sha256', (string) $request->userAgent()),
            'pwd_hash' => $this->passwordFingerprint($user),
            'two_factor_epoch' => $user->two_factor_enabled_at?->getTimestamp() ?? 0,
            'attempts' => 0,
        ]);
    }

    /**
     * @return array{user: User, remember: bool, attempts: int}|null
     */
    public function resolvePendingState(Request $request): ?array
    {
        $pending = $request->session()->get(self::SESSION_PENDING_KEY);
        if (! is_array($pending)) {
            return null;
        }

        $challengeId = (string) ($pending['challenge_id'] ?? '');
        if ($challengeId === '' || Cache::has($this->closedChallengeCacheKey($challengeId))) {
            $this->clearPendingChallenge($request);

            return null;
        }

        $expiresAt = (int) ($pending['expires_at'] ?? 0);
        if ($expiresAt < now()->getTimestamp()) {
            $this->clearPendingChallenge($request);

            return null;
        }

        $maxAttempts = max(3, (int) config('webauthn.max_challenge_attempts', 5));
        $attempts = max(
            0,
            (int) ($pending['attempts'] ?? 0),
            (int) Cache::get($this->attemptCounterCacheKey($challengeId), 0),
        );
        if ($attempts >= $maxAttempts) {
            $this->clearPendingChallenge($request, markClosed: true);

            return null;
        }

        $expectedUaHash = (string) ($pending['ua_hash'] ?? '');
        $currentUaHash = hash('sha256', (string) $request->userAgent());
        if ($expectedUaHash === '' || ! hash_equals($expectedUaHash, $currentUaHash)) {
            $this->clearPendingChallenge($request);

            return null;
        }

        $userId = (int) ($pending['user_id'] ?? 0);
        if ($userId <= 0) {
            $this->clearPendingChallenge($request);

            return null;
        }

        $user = User::query()->with('role')->find($userId);
        if ($user === null || ! $user->isActive() || ! $user->hasTwoFactorEnabled()) {
            $this->clearPendingChallenge($request);

            return null;
        }

        $expectedPwdHash = (string) ($pending['pwd_hash'] ?? '');
        if ($expectedPwdHash === '' || ! hash_equals($expectedPwdHash, $this->passwordFingerprint($user))) {
            $this->clearPendingChallenge($request, markClosed: true);

            return null;
        }

        $expectedEpoch = (int) ($pending['two_factor_epoch'] ?? -1);
        $currentEpoch = $user->two_factor_enabled_at?->getTimestamp() ?? 0;
        if ($expectedEpoch !== $currentEpoch) {
            $this->clearPendingChallenge($request, markClosed: true);

            return null;
        }

        return [
            'user' => $user,
            'remember' => (bool) ($pending['remember'] ?? false) && $user->isAnggota(),
            'attempts' => $attempts,
        ];
    }

    /**
     * Catat kegagalan verifikasi 2FA; kembalikan true jika batas percobaan habis dan sesi pending dihapus.
     */
    public function recordFailedChallengeAttempt(Request $request, ?User $user, string $reason): bool
    {
        ActivityLogger::record(
            action: ActivityLog::ACTION_2FA_FAILED,
            description: $user !== null
                ? "Gagal verifikasi 2FA untuk akun {$user->email} ({$reason})."
                : "Gagal verifikasi 2FA ({$reason}).",
            subject: $user,
            actor: $user,
            request: $request,
        );

        $pending = $request->session()->get(self::SESSION_PENDING_KEY);
        if (! is_array($pending)) {
            return true;
        }

        $challengeId = (string) ($pending['challenge_id'] ?? '');
        $maxAttempts = max(3, (int) config('webauthn.max_challenge_attempts', 5));
        $remainingTtl = max(60, ((int) ($pending['expires_at'] ?? 0)) - now()->getTimestamp() + 30);

        $cacheAttempts = 0;
        if ($challengeId !== '') {
            $cacheKey = $this->attemptCounterCacheKey($challengeId);
            if (Cache::add($cacheKey, 1, $remainingTtl)) {
                $cacheAttempts = 1;
            } else {
                $inc = Cache::increment($cacheKey);
                if (is_int($inc)) {
                    $cacheAttempts = $inc;
                } else {
                    $cacheAttempts = ((int) ($pending['attempts'] ?? 0)) + 1;
                    Cache::put($cacheKey, $cacheAttempts, $remainingTtl);
                }
            }
        }

        $attempts = max($cacheAttempts, ((int) ($pending['attempts'] ?? 0)) + 1);

        if ($attempts >= $maxAttempts) {
            $this->clearPendingChallenge($request, markClosed: true);

            return true;
        }

        $pending['attempts'] = $attempts;
        $request->session()->put(self::SESSION_PENDING_KEY, $pending);

        return false;
    }

    public function completeChallengeLogin(
        Request $request,
        User $user,
        bool $remember,
        string $method,
        ?string $deviceName = null,
    ): void {
        $this->clearPendingChallenge($request, markClosed: true);

        $allowRemember = $user->isAnggota() && $remember;
        Auth::login($user, $allowRemember);

        $request->session()->regenerate();
        $request->session()->put([
            'auth.session_started_at' => now()->getTimestamp(),
            'auth.user_agent_hash' => hash('sha256', (string) $request->userAgent()),
            'auth.session_user_id' => $user->getAuthIdentifier(),
        ]);

        $user->last_login_at = now();
        $user->save();

        $methodDetail = $method === 'recovery_code'
            ? 'kode pemulihan sekali pakai'
            : ('biometrik/passkey'.($deviceName !== null ? " ({$deviceName})" : ''));

        ActivityLogger::record(
            action: ActivityLog::ACTION_2FA_VERIFIED,
            description: "Verifikasi 2FA berhasil menggunakan {$methodDetail}.",
            subject: $user,
            actor: $user,
            request: $request,
        );

        ActivityLogger::record(
            action: 'auth.login',
            description: 'Pengguna berhasil masuk.',
            subject: $user,
            actor: $user,
            request: $request,
        );
    }

    public function clearPendingChallenge(Request $request, bool $markClosed = false): void
    {
        $pending = $request->session()->get(self::SESSION_PENDING_KEY);
        if ($markClosed && is_array($pending)) {
            $challengeId = (string) ($pending['challenge_id'] ?? '');
            if ($challengeId !== '') {
                $remainingTtl = max(60, ((int) ($pending['expires_at'] ?? 0)) - now()->getTimestamp() + 30);
                Cache::put($this->closedChallengeCacheKey($challengeId), 1, $remainingTtl);
            }
        }

        $request->session()->forget([
            self::SESSION_PENDING_KEY,
            'webauthn.authentication_challenge',
        ]);
    }

    /**
     * @return list<string>
     */
    public function generateRecoveryCodes(User $user): array
    {
        $count = max(4, (int) config('webauthn.recovery_codes_count', 8));
        $plaintextCodes = [];

        for ($i = 0; $i < $count; $i++) {
            $plaintextCodes[] = $this->generateFormattedRecoveryCode();
        }

        DB::transaction(function () use ($user, $plaintextCodes): void {
            TwoFactorRecoveryCode::query()->where('user_id', $user->id)->delete();

            $now = now();
            foreach ($plaintextCodes as $code) {
                $record = new TwoFactorRecoveryCode;
                $record->user_id = $user->id;
                $record->code_hash = Hash::make($this->normalizeRecoveryCode($code));
                $record->created_at = $now;
                $record->save();
            }
        });

        return $plaintextCodes;
    }

    public function verifyAndConsumeRecoveryCode(User $user, string $inputCode): bool
    {
        $normalized = $this->normalizeRecoveryCode($inputCode);
        if (strlen($normalized) !== 8) {
            return false;
        }

        return DB::transaction(function () use ($user, $normalized): bool {
            $codes = TwoFactorRecoveryCode::query()
                ->where('user_id', $user->id)
                ->whereNull('used_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($codes as $codeRecord) {
                if (Hash::check($normalized, $codeRecord->code_hash)) {
                    $codeRecord->used_at = now();
                    $codeRecord->save();

                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Aktifkan 2FA saat perangkat pertama ditambahkan dan kembalikan 8 recovery code sekali lihat.
     *
     * @return list<string>|null
     */
    public function activateIfNeeded(User $user): ?array
    {
        if ($user->hasTwoFactorEnabled()) {
            return null;
        }

        return DB::transaction(function () use ($user): ?array {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($lockedUser->two_factor_enabled_at !== null) {
                return null;
            }

            $lockedUser->two_factor_enabled_at = now();
            $lockedUser->save();

            $user->two_factor_enabled_at = $lockedUser->two_factor_enabled_at;

            return $this->generateRecoveryCodes($lockedUser);
        });
    }

    public function deleteCredential(User $user, WebAuthnCredential $credential): void
    {
        DB::transaction(function () use ($user, $credential): void {
            $lockedUser = User::query()->with('role')->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $remainingCount = WebAuthnCredential::query()
                ->where('user_id', $lockedUser->id)
                ->lockForUpdate()
                ->count();

            if (
                $remainingCount <= 1
                && (bool) config('webauthn.enforce_for_privileged', true)
                && $lockedUser->isPrivilegedRole()
            ) {
                throw ValidationException::withMessages([
                    'two_factor' => 'Akun Admin dan Petugas wajib mempertahankan minimal 1 perangkat biometrik aktif. Daftarkan perangkat baru terlebih dahulu sebelum menghapus perangkat ini.',
                ]);
            }

            $deleted = WebAuthnCredential::query()
                ->where('user_id', $lockedUser->id)
                ->whereKey($credential->id)
                ->delete();

            if ($deleted === 0) {
                return;
            }

            $leftCount = WebAuthnCredential::query()
                ->where('user_id', $lockedUser->id)
                ->count();

            if ($leftCount === 0) {
                $lockedUser->two_factor_enabled_at = null;
                $lockedUser->save();
                TwoFactorRecoveryCode::query()->where('user_id', $lockedUser->id)->delete();
            }
        });
    }

    public function resetByAdmin(User $actor, User $target, Request $request): void
    {
        DB::transaction(function () use ($actor, $target, $request): void {
            $lockedTarget = User::query()->with('role')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            WebAuthnCredential::query()->where('user_id', $lockedTarget->id)->delete();
            TwoFactorRecoveryCode::query()->where('user_id', $lockedTarget->id)->delete();

            $lockedTarget->two_factor_enabled_at = null;
            $lockedTarget->setRememberToken(Str::random(60));
            $lockedTarget->save();

            DB::table('sessions')->where('user_id', $lockedTarget->id)->delete();

            ActivityLogger::record(
                action: ActivityLog::ACTION_2FA_RESET_BY_ADMIN,
                description: "Admin mereset 2FA akun {$lockedTarget->email} (role: {$lockedTarget->role?->name}) untuk pemulihan darurat.",
                subject: $lockedTarget,
                actor: $actor,
                request: $request,
            );
        });
    }

    private function generateFormattedRecoveryCode(): string
    {
        $alphabetLength = strlen(self::RECOVERY_ALPHABET);
        $raw = '';

        for ($i = 0; $i < 8; $i++) {
            $raw .= self::RECOVERY_ALPHABET[random_int(0, $alphabetLength - 1)];
        }

        return substr($raw, 0, 4).'-'.substr($raw, 4, 4);
    }

    private function normalizeRecoveryCode(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    private function passwordFingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->password, (string) config('app.key'));
    }

    private function attemptCounterCacheKey(string $challengeId): string
    {
        return 'rtb_2fa_attempts:'.hash('sha256', $challengeId);
    }

    private function closedChallengeCacheKey(string $challengeId): string
    {
        return 'rtb_2fa_closed:'.hash('sha256', $challengeId);
    }
}
