<?php

namespace App\Services;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use App\Models\UserInvitation;
use App\Support\EmailNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserInvitationService
{
    private const ACTIVATION_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Buat akun staf/pengguna baru berstatus `invited` dengan tautan sekali pakai + kode aktivasi out-of-band.
     *
     * @return array{
     *     user: User,
     *     token: string,
     *     url: string,
     *     activation_code: string,
     *     raw_activation_code: string,
     *     expires_at: Carbon
     * }
     */
    public function createInvitedUser(
        string $name,
        string $email,
        RoleName $roleName,
        ?User $inviter = null,
        ?Request $request = null,
    ): array {
        $normalizedEmail = EmailNormalizer::normalize($email);
        $plainToken = bin2hex(random_bytes(32));
        $rawCode = $this->generateActivationCode();
        $ttlHours = max(1, (int) config('library.invitation.ttl_hours', 48));
        $expiresAt = now()->addHours($ttlHours);

        $result = DB::transaction(function () use (
            $name,
            $normalizedEmail,
            $roleName,
            $inviter,
            $request,
            $plainToken,
            $rawCode,
            $expiresAt,
        ): array {
            $role = Role::query()->firstOrCreate([
                'name' => $roleName->value,
            ]);

            $user = new User([
                'name' => trim($name),
                'email' => $normalizedEmail,
                'password' => Hash::make(bin2hex(random_bytes(32))),
            ]);
            $user->role_id = $role->id;
            $user->status = UserStatus::Invited;
            $user->member_verified_at = now();
            $user->save();

            $invitation = new UserInvitation;
            $invitation->user_id = $user->id;
            $invitation->invited_by = $inviter?->id;
            $invitation->token_hash = hash('sha256', $plainToken);
            $invitation->activation_code_hash = $this->hashActivationCode($user->id, $rawCode);
            $invitation->activation_attempts = 0;
            $invitation->expires_at = $expiresAt;
            $invitation->accepted_at = null;
            $invitation->save();

            $actorLabel = $inviter?->email ?? 'CLI';
            ActivityLogger::record(
                action: ActivityLog::ACTION_USER_INVITED,
                description: "Undangan akun {$roleName->value} dibuat untuk {$user->email} oleh {$actorLabel}.",
                subject: $user,
                actor: $inviter,
                request: $request,
            );

            return [
                'user' => $user->load('role'),
                'invitation' => $invitation,
            ];
        });

        return [
            'user' => $result['user'],
            'token' => $plainToken,
            'url' => $this->canonicalInvitationUrl($plainToken),
            'activation_code' => $this->formatActivationCode($rawCode),
            'raw_activation_code' => $rawCode,
            'expires_at' => $result['invitation']->expires_at,
        ];
    }

    /**
     * Terbitkan ulang tautan dan kode aktivasi baru untuk akun yang masih berstatus `invited`.
     *
     * @return array{
     *     user: User,
     *     token: string,
     *     url: string,
     *     activation_code: string,
     *     raw_activation_code: string,
     *     expires_at: Carbon
     * }
     *
     * @throws ValidationException
     */
    public function regenerateInvitation(User $target, User $actor, ?Request $request = null): array
    {
        $plainToken = bin2hex(random_bytes(32));
        $rawCode = $this->generateActivationCode();
        $ttlHours = max(1, (int) config('library.invitation.ttl_hours', 48));
        $expiresAt = now()->addHours($ttlHours);

        $result = DB::transaction(function () use ($target, $actor, $request, $plainToken, $rawCode, $expiresAt): array {
            $lockedUser = User::query()->with('role')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            if (! $lockedUser->isInvited()) {
                throw ValidationException::withMessages([
                    'user' => 'Undangan hanya dapat diterbitkan ulang untuk akun yang masih berstatus Diundang.',
                ]);
            }

            UserInvitation::query()->where('user_id', $lockedUser->id)->delete();

            $invitation = new UserInvitation;
            $invitation->user_id = $lockedUser->id;
            $invitation->invited_by = $actor->id;
            $invitation->token_hash = hash('sha256', $plainToken);
            $invitation->activation_code_hash = $this->hashActivationCode($lockedUser->id, $rawCode);
            $invitation->activation_attempts = 0;
            $invitation->expires_at = $expiresAt;
            $invitation->accepted_at = null;
            $invitation->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_USER_INVITATION_REGENERATED,
                description: "Admin {$actor->email} menerbitkan ulang tautan undangan untuk {$lockedUser->email}.",
                subject: $lockedUser,
                actor: $actor,
                request: $request,
            );

            return [
                'user' => $lockedUser,
                'invitation' => $invitation,
            ];
        });

        return [
            'user' => $result['user'],
            'token' => $plainToken,
            'url' => $this->canonicalInvitationUrl($plainToken),
            'activation_code' => $this->formatActivationCode($rawCode),
            'raw_activation_code' => $rawCode,
            'expires_at' => $result['invitation']->expires_at,
        ];
    }

    /**
     * Batalkan undangan akun yang masih `invited` dan nonaktifkan akunnya tanpa menghapus baris user.
     *
     * @throws ValidationException
     */
    public function cancelInvitation(User $target, User $actor, ?Request $request = null): User
    {
        return DB::transaction(function () use ($target, $actor, $request): User {
            $lockedUser = User::query()->with('role')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            if (! $lockedUser->isInvited()) {
                throw ValidationException::withMessages([
                    'user' => 'Hanya undangan akun berstatus Diundang yang dapat dibatalkan.',
                ]);
            }

            UserInvitation::query()->where('user_id', $lockedUser->id)->delete();

            $lockedUser->status = UserStatus::Inactive;
            $lockedUser->setRememberToken(Str::random(60));
            $lockedUser->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_USER_INVITATION_CANCELLED,
                description: "Admin {$actor->email} membatalkan undangan akun {$lockedUser->email}.",
                subject: $lockedUser,
                actor: $actor,
                request: $request,
            );

            return $lockedUser;
        });
    }

    public function findValidInvitationByToken(string $plainToken): ?UserInvitation
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $plainToken) !== 1) {
            return null;
        }

        $tokenHash = hash('sha256', strtolower($plainToken));
        $invitation = UserInvitation::query()
            ->with('user.role')
            ->where('token_hash', $tokenHash)
            ->first();

        if ($invitation === null || $invitation->accepted_at !== null || $invitation->isExpired()) {
            return null;
        }

        if ($invitation->user === null || ! $invitation->user->isInvited()) {
            return null;
        }

        return $invitation;
    }

    /**
     * Validasi kode aktivasi out-of-band, aktifkan akun, simpan kata sandi baru, dan hanguskan undangan.
     *
     * @throws ValidationException
     */
    public function acceptInvitation(
        string $plainToken,
        string $rawActivationCode,
        string $newPassword,
        ?Request $request = null,
    ): User {
        if (preg_match('/^[a-f0-9]{64}$/i', $plainToken) !== 1) {
            throw ValidationException::withMessages([
                'invitation' => 'Tautan undangan tidak valid atau sudah kedaluwarsa.',
            ]);
        }

        $tokenHash = hash('sha256', strtolower($plainToken));
        $normalizedCode = $this->normalizeActivationCode($rawActivationCode);
        $maxAttempts = max(3, (int) config('library.invitation.max_attempts', 5));

        $outcome = DB::transaction(function () use ($tokenHash, $normalizedCode, $newPassword, $maxAttempts, $request): array {
            $lockedInvitation = UserInvitation::query()
                ->where('token_hash', $tokenHash)
                ->lockForUpdate()
                ->first();

            if ($lockedInvitation === null || $lockedInvitation->accepted_at !== null || $lockedInvitation->isExpired()) {
                return ['status' => 'invalid_token'];
            }

            $lockedUser = User::query()
                ->with('role')
                ->whereKey($lockedInvitation->user_id)
                ->lockForUpdate()
                ->first();

            if ($lockedUser === null || ! $lockedUser->isInvited()) {
                return ['status' => 'invalid_token'];
            }

            $expectedHash = $this->hashActivationCode($lockedUser->id, $normalizedCode);

            if (! hash_equals($lockedInvitation->activation_code_hash, $expectedHash)) {
                $attempts = (int) $lockedInvitation->activation_attempts + 1;
                $voided = $attempts >= $maxAttempts;

                if ($voided) {
                    $lockedInvitation->delete();
                } else {
                    $lockedInvitation->activation_attempts = $attempts;
                    $lockedInvitation->save();
                }

                ActivityLogger::record(
                    action: ActivityLog::ACTION_USER_INVITATION_FAILED,
                    description: $voided
                        ? "Kode aktivasi undangan untuk {$lockedUser->email} salah {$attempts}x dan undangan dihanguskan."
                        : "Percobaan kode aktivasi undangan gagal ({$attempts}/{$maxAttempts}) untuk {$lockedUser->email}.",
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
            $lockedUser->status = UserStatus::Active;
            $lockedUser->member_verified_at = now();
            $lockedUser->setRememberToken(Str::random(60));
            $lockedUser->save();

            $lockedInvitation->delete();

            ActivityLogger::record(
                action: ActivityLog::ACTION_USER_INVITATION_ACCEPTED,
                description: "Akun undangan {$lockedUser->email} (role: {$lockedUser->role?->name}) berhasil diaktifkan.",
                subject: $lockedUser,
                actor: $lockedUser,
                request: $request,
            );

            return [
                'status' => 'accepted',
                'user' => $lockedUser,
            ];
        });

        if ($outcome['status'] === 'invalid_token') {
            throw ValidationException::withMessages([
                'invitation' => 'Tautan undangan tidak valid, sudah digunakan, atau telah kedaluwarsa.',
            ]);
        }

        if ($outcome['status'] === 'invalid_code') {
            $message = $outcome['voided']
                ? 'Kode aktivasi salah terlalu banyak kali. Undangan ini telah hangus; minta Admin untuk menerbitkan ulang undangan.'
                : "Kode aktivasi tidak sesuai. Sisa percobaan: {$outcome['remaining']} kali.";

            throw ValidationException::withMessages([
                'activation_code' => $message,
            ]);
        }

        return $outcome['user'];
    }

    public function canonicalInvitationUrl(string $plainToken): string
    {
        $baseUrl = rtrim((string) config('app.url', 'http://localhost'), '/');
        $relativePath = route('invitation.show', ['token' => $plainToken], false);

        return $baseUrl.$relativePath;
    }

    public function formatActivationCode(string $rawCode): string
    {
        return substr($rawCode, 0, 4).'-'.substr($rawCode, 4, 4);
    }

    private function normalizeActivationCode(string $rawCode): string
    {
        $cleaned = preg_replace('/[\s-]+/', '', strtoupper(trim($rawCode)));

        return is_string($cleaned) ? $cleaned : '';
    }

    private function generateActivationCode(): string
    {
        $alphabet = self::ACTIVATION_ALPHABET;
        $maxIndex = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, $maxIndex)];
        }

        return $code;
    }

    private function hashActivationCode(int $userId, string $normalizedCode): string
    {
        return hash_hmac(
            'sha256',
            "invitation|{$userId}|{$normalizedCode}",
            (string) config('app.key'),
        );
    }
}
