<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\PasswordRecoveryToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordRecoveryService
{
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Terbitkan tautan pemulihan kata sandi sekali pakai + kode konfirmasi out-of-band.
     *
     * @return array{
     *     user: User,
     *     token: string,
     *     url: string,
     *     confirmation_code: string,
     *     raw_confirmation_code: string,
     *     expires_at: Carbon
     * }
     *
     * @throws ValidationException
     */
    public function issueRecoveryLink(User $target, ?User $issuer = null, ?Request $request = null): array
    {
        $target->loadMissing('role');

        if (! $target->canAuthenticate()) {
            throw ValidationException::withMessages([
                'recovery' => 'Tautan pemulihan hanya dapat diterbitkan untuk akun yang aktif atau menunggu verifikasi KTM.',
            ]);
        }

        if ($issuer !== null) {
            $issuer->loadMissing('role');

            $allowed = $issuer->id !== $target->id && (
                ($issuer->isPetugas() && $target->isAnggota()) ||
                ($issuer->isAdmin() && $target->isPetugas())
            );

            if (! $allowed) {
                throw ValidationException::withMessages([
                    'recovery' => 'Anda tidak berwenang menerbitkan tautan pemulihan untuk akun ini.',
                ]);
            }
        }

        $plainToken = bin2hex(random_bytes(32));
        $rawCode = $this->generateCode();
        $ttlMinutes = max(5, (int) config('library.password_recovery.ttl_minutes', 15));
        $expiresAt = now()->addMinutes($ttlMinutes);

        $lockedUser = DB::transaction(function () use ($target, $issuer, $request, $plainToken, $rawCode, $expiresAt): User {
            $locked = User::query()->with('role')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            if (! $locked->canAuthenticate()) {
                throw ValidationException::withMessages([
                    'recovery' => 'Akun tidak berada pada status yang dapat dipulihkan.',
                ]);
            }

            PasswordRecoveryToken::query()->where('user_id', $locked->id)->delete();

            $recoveryToken = new PasswordRecoveryToken;
            $recoveryToken->user_id = $locked->id;
            $recoveryToken->issued_by = $issuer?->id;
            $recoveryToken->token_hash = hash('sha256', $plainToken);
            $recoveryToken->confirmation_code_hash = $this->hashCode($locked->id, $rawCode);
            $recoveryToken->attempts = 0;
            $recoveryToken->expires_at = $expiresAt;
            $recoveryToken->save();

            $issuerLabel = $issuer?->email ?? 'CLI break-glass';
            ActivityLogger::record(
                action: ActivityLog::ACTION_PASSWORD_RECOVERY_ISSUED,
                description: "Tautan pemulihan kata sandi sekali pakai diterbitkan untuk {$locked->email} oleh {$issuerLabel}.",
                subject: $locked,
                actor: $issuer,
                request: $request,
            );

            return $locked;
        });

        return [
            'user' => $lockedUser,
            'token' => $plainToken,
            'url' => $this->canonicalRecoveryUrl($plainToken),
            'confirmation_code' => $this->formatCode($rawCode),
            'raw_confirmation_code' => $rawCode,
            'expires_at' => $expiresAt,
        ];
    }

    public function findValidToken(string $plainToken): ?PasswordRecoveryToken
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $plainToken) !== 1) {
            return null;
        }

        $tokenHash = hash('sha256', strtolower($plainToken));
        $record = PasswordRecoveryToken::query()
            ->with('user.role')
            ->where('token_hash', $tokenHash)
            ->first();

        if ($record === null || $record->isExpired()) {
            return null;
        }

        if ($record->user === null || ! $record->user->canAuthenticate()) {
            return null;
        }

        return $record;
    }

    /**
     * Validasi kode konfirmasi out-of-band, simpan kata sandi baru, hentikan semua sesi aktif, dan hapus token.
     *
     * @throws ValidationException
     */
    public function redeemRecoveryToken(
        string $plainToken,
        string $rawCode,
        string $newPassword,
        ?Request $request = null,
    ): User {
        if (preg_match('/^[a-f0-9]{64}$/i', $plainToken) !== 1) {
            throw ValidationException::withMessages([
                'recovery' => 'Tautan pemulihan kata sandi tidak valid atau sudah kedaluwarsa.',
            ]);
        }

        $tokenHash = hash('sha256', strtolower($plainToken));
        $normalizedCode = $this->normalizeCode($rawCode);
        $maxAttempts = max(3, (int) config('library.password_recovery.max_attempts', 5));

        $outcome = DB::transaction(function () use ($tokenHash, $normalizedCode, $newPassword, $maxAttempts, $request): array {
            $lockedToken = PasswordRecoveryToken::query()
                ->where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if ($lockedToken === null || $lockedToken->isExpired()) {
                return ['status' => 'invalid_token'];
            }

            $lockedUser = User::query()
                ->with('role')
                ->whereKey($lockedToken->user_id)
                ->lockForUpdate()
                ->first();

            if ($lockedUser === null || ! $lockedUser->canAuthenticate()) {
                return ['status' => 'invalid_token'];
            }

            $expectedHash = $this->hashCode($lockedUser->id, $normalizedCode);

            if (! hash_equals($lockedToken->confirmation_code_hash, $expectedHash)) {
                $attempts = (int) $lockedToken->attempts + 1;
                $voided = $attempts >= $maxAttempts;

                if ($voided) {
                    $lockedToken->delete();
                } else {
                    $lockedToken->attempts = $attempts;
                    $lockedToken->save();
                }

                ActivityLogger::record(
                    action: ActivityLog::ACTION_PASSWORD_RECOVERY_FAILED,
                    description: $voided
                        ? "Kode konfirmasi pemulihan sandi untuk {$lockedUser->email} salah {$attempts}x dan tautan dihanguskan."
                        : "Percobaan kode pemulihan sandi gagal ({$attempts}/{$maxAttempts}) untuk {$lockedUser->email}.",
                    subject: $lockedUser,
                    actor: null,
                    request: $request,
                );

                return [
                    'status' => 'invalid_code',
                    'voided' => $voided,
                    'remaining' => max(0, $maxAttempts - $attempts),
                ];
            }

            $lockedUser->password = Hash::make($newPassword);
            $lockedUser->setRememberToken(Str::random(60));
            $lockedUser->save();

            DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
            DB::table('password_reset_tokens')->where('email', mb_strtolower($lockedUser->email))->delete();
            $lockedToken->delete();

            ActivityLogger::record(
                action: ActivityLog::ACTION_PASSWORD_RECOVERY_COMPLETED,
                description: "Pemulihan kata sandi out-of-band selesai untuk {$lockedUser->email}; seluruh sesi aktif dihentikan.",
                subject: $lockedUser,
                actor: $lockedUser,
                request: $request,
            );

            return [
                'status' => 'completed',
                'user' => $lockedUser,
            ];
        });

        if ($outcome['status'] === 'invalid_token') {
            throw ValidationException::withMessages([
                'recovery' => 'Tautan pemulihan kata sandi tidak valid, sudah digunakan, atau telah kedaluwarsa.',
            ]);
        }

        if ($outcome['status'] === 'invalid_code') {
            $message = $outcome['voided']
                ? 'Kode konfirmasi salah terlalu banyak kali. Tautan ini telah hangus; minta staf untuk menerbitkan ulang.'
                : "Kode konfirmasi tidak sesuai. Sisa percobaan: {$outcome['remaining']} kali.";

            throw ValidationException::withMessages([
                'confirmation_code' => $message,
            ]);
        }

        return $outcome['user'];
    }

    public function canonicalRecoveryUrl(string $plainToken): string
    {
        $baseUrl = rtrim((string) config('app.url', 'http://localhost'), '/');
        $relativePath = route('account.recovery.show', ['token' => $plainToken], false);

        return $baseUrl.$relativePath;
    }

    public function formatCode(string $rawCode): string
    {
        return substr($rawCode, 0, 4).'-'.substr($rawCode, 4, 4);
    }

    private function normalizeCode(string $rawCode): string
    {
        $cleaned = preg_replace('/[\s-]+/', '', strtoupper(trim($rawCode)));

        return is_string($cleaned) ? $cleaned : '';
    }

    private function generateCode(): string
    {
        $alphabet = self::CODE_ALPHABET;
        $maxIndex = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, $maxIndex)];
        }

        return $code;
    }

    private function hashCode(int $userId, string $normalizedCode): string
    {
        return hash_hmac(
            'sha256',
            "pw-recovery|{$userId}|{$normalizedCode}",
            (string) config('app.key'),
        );
    }
}
