<?php

namespace App\Services;

use App\Enums\AdminApprovalAction;
use App\Enums\AdminApprovalStatus;
use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\AdminApprovalRequest;
use App\Models\User;
use App\Support\EmailNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminApprovalService
{
    public function __construct(
        private readonly UserInvitationService $invitationService,
        private readonly TwoFactorService $twoFactorService,
    ) {}

    public function activeAdminCount(): int
    {
        return User::query()
            ->whereHas('role', fn ($q) => $q->where('name', RoleName::Admin->value))
            ->where('status', UserStatus::Active->value)
            ->count();
    }

    public function requiresFourEyes(): bool
    {
        return (bool) config('library.four_eyes.enabled', true)
            && $this->activeAdminCount() >= 2;
    }

    /**
     * @throws ValidationException
     */
    public function requestInviteAdmin(
        User $maker,
        string $name,
        string $email,
        ?string $reason = null,
        ?Request $request = null,
    ): AdminApprovalRequest {
        $normalizedEmail = EmailNormalizer::normalize($email);
        $cleanName = trim($name);
        $cleanReason = $this->cleanText($reason);
        $ttlHours = max(1, (int) config('library.four_eyes.ttl_hours', 24));

        return DB::transaction(function () use ($maker, $cleanName, $normalizedEmail, $cleanReason, $ttlHours, $request): AdminApprovalRequest {
            if (User::query()->where('email', $normalizedEmail)->exists()) {
                throw ValidationException::withMessages([
                    'email' => 'Alamat email sudah terdaftar.',
                ]);
            }

            $pendingInvites = AdminApprovalRequest::query()
                ->where('action', AdminApprovalAction::InviteAdmin->value)
                ->where('status', AdminApprovalStatus::Pending->value)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->get();

            foreach ($pendingInvites as $pending) {
                $pendingEmail = EmailNormalizer::normalize((string) ($pending->payload['email'] ?? ''));
                if ($pendingEmail === $normalizedEmail) {
                    throw ValidationException::withMessages([
                        'email' => 'Sudah ada pengajuan persetujuan undangan Admin yang masih menunggu untuk email tersebut.',
                    ]);
                }
            }

            $approval = new AdminApprovalRequest;
            $approval->action = AdminApprovalAction::InviteAdmin;
            $approval->status = AdminApprovalStatus::Pending;
            $approval->maker_id = $maker->id;
            $approval->payload = [
                'name' => $cleanName,
                'email' => $normalizedEmail,
                'role' => RoleName::Admin->value,
            ];
            $approval->reason = $cleanReason;
            $approval->expires_at = now()->addHours($ttlHours);
            $approval->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_ADMIN_APPROVAL_REQUESTED,
                description: "Admin {$maker->email} mengajukan persetujuan Four-Eyes untuk mengundang Admin baru ({$normalizedEmail}).",
                subject: $approval,
                actor: $maker,
                request: $request,
            );

            return $approval;
        });
    }

    /**
     * @throws ValidationException
     */
    public function requestResetAdminTwoFactor(
        User $maker,
        User $target,
        ?string $reason = null,
        ?Request $request = null,
    ): AdminApprovalRequest {
        $cleanReason = $this->cleanText($reason);
        $ttlHours = max(1, (int) config('library.four_eyes.ttl_hours', 24));

        return DB::transaction(function () use ($maker, $target, $cleanReason, $ttlHours, $request): AdminApprovalRequest {
            $lockedTarget = User::query()->with('role')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            if (! $lockedTarget->isAdmin() || $lockedTarget->id === $maker->id) {
                throw ValidationException::withMessages([
                    'user' => 'Permintaan reset 2FA Four-Eyes hanya berlaku untuk akun Admin lain.',
                ]);
            }

            $hasPending = AdminApprovalRequest::query()
                ->where('action', AdminApprovalAction::ResetAdminTwoFactor->value)
                ->where('status', AdminApprovalStatus::Pending->value)
                ->where('target_user_id', $lockedTarget->id)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->exists();

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'user' => "Sudah ada pengajuan persetujuan reset 2FA yang masih menunggu untuk {$lockedTarget->name}.",
                ]);
            }

            $approval = new AdminApprovalRequest;
            $approval->action = AdminApprovalAction::ResetAdminTwoFactor;
            $approval->status = AdminApprovalStatus::Pending;
            $approval->maker_id = $maker->id;
            $approval->target_user_id = $lockedTarget->id;
            $approval->reason = $cleanReason;
            $approval->expires_at = now()->addHours($ttlHours);
            $approval->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_ADMIN_APPROVAL_REQUESTED,
                description: "Admin {$maker->email} mengajukan persetujuan Four-Eyes untuk mereset 2FA Admin {$lockedTarget->email}.",
                subject: $approval,
                actor: $maker,
                request: $request,
            );

            return $approval;
        });
    }

    /**
     * @throws ValidationException
     */
    public function requestDeactivateAdmin(
        User $maker,
        User $target,
        ?string $reason = null,
        ?Request $request = null,
    ): AdminApprovalRequest {
        $cleanReason = $this->cleanText($reason);
        $ttlHours = max(1, (int) config('library.four_eyes.ttl_hours', 24));

        return DB::transaction(function () use ($maker, $target, $cleanReason, $ttlHours, $request): AdminApprovalRequest {
            $lockedTarget = User::query()->with('role')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            if (! $lockedTarget->isAdmin() || ! $lockedTarget->isActive() || $lockedTarget->id === $maker->id) {
                throw ValidationException::withMessages([
                    'user' => 'Permintaan penonaktifan Four-Eyes hanya berlaku untuk akun Admin aktif lain.',
                ]);
            }

            $activeAdmins = User::query()
                ->whereHas('role', fn ($q) => $q->where('name', RoleName::Admin->value))
                ->where('status', UserStatus::Active->value)
                ->lockForUpdate()
                ->count();

            if ($activeAdmins <= 1) {
                throw ValidationException::withMessages([
                    'user' => 'Tidak dapat menonaktifkan satu-satunya akun Admin yang masih aktif.',
                ]);
            }

            $borrowedCount = $lockedTarget->borrowedLoans()->lockForUpdate()->count();
            if ($borrowedCount > 0) {
                throw ValidationException::withMessages([
                    'user' => "Tidak dapat menonaktifkan akun {$lockedTarget->name} karena masih memiliki {$borrowedCount} pinjaman buku aktif.",
                ]);
            }

            $hasPending = AdminApprovalRequest::query()
                ->where('action', AdminApprovalAction::DeactivateAdmin->value)
                ->where('status', AdminApprovalStatus::Pending->value)
                ->where('target_user_id', $lockedTarget->id)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->exists();

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'user' => "Sudah ada pengajuan persetujuan penonaktifan yang masih menunggu untuk {$lockedTarget->name}.",
                ]);
            }

            $approval = new AdminApprovalRequest;
            $approval->action = AdminApprovalAction::DeactivateAdmin;
            $approval->status = AdminApprovalStatus::Pending;
            $approval->maker_id = $maker->id;
            $approval->target_user_id = $lockedTarget->id;
            $approval->reason = $cleanReason;
            $approval->expires_at = now()->addHours($ttlHours);
            $approval->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_ADMIN_APPROVAL_REQUESTED,
                description: "Admin {$maker->email} mengajukan persetujuan Four-Eyes untuk menonaktifkan Admin {$lockedTarget->email}.",
                subject: $approval,
                actor: $maker,
                request: $request,
            );

            return $approval;
        });
    }

    /**
     * Ajukan persetujuan Four-Eyes untuk mengaktifkan kembali akun Admin yang nonaktif.
     *
     * @throws ValidationException
     */
    public function requestReactivateAdmin(
        User $maker,
        User $target,
        ?Request $request = null,
    ): AdminApprovalRequest {
        if (! $maker->isAdmin() || ! $maker->isActive() || $maker->id === $target->id) {
            throw ValidationException::withMessages([
                'user' => 'Anda tidak berwenang mengajukan pengaktifan kembali akun Admin ini.',
            ]);
        }

        $ttlHours = max(1, (int) config('library.four_eyes.ttl_hours', 24));

        return DB::transaction(function () use ($maker, $target, $ttlHours, $request): AdminApprovalRequest {
            $lockedTarget = User::query()->with('role')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            if (
                ! $lockedTarget->isAdmin()
                || $lockedTarget->isActive()
                || $lockedTarget->isInvited()
                || $lockedTarget->isPendingVerification()
                || $lockedTarget->member_verified_at === null
            ) {
                throw ValidationException::withMessages([
                    'user' => 'Target harus berupa akun Admin berstatus nonaktif yang sudah pernah aktif.',
                ]);
            }

            $hasPending = AdminApprovalRequest::query()
                ->where('action', AdminApprovalAction::ReactivateAdmin->value)
                ->where('status', AdminApprovalStatus::Pending->value)
                ->where('target_user_id', $lockedTarget->id)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->exists();

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'user' => "Sudah ada pengajuan persetujuan pengaktifan kembali yang masih menunggu untuk {$lockedTarget->name}.",
                ]);
            }

            $approval = new AdminApprovalRequest;
            $approval->action = AdminApprovalAction::ReactivateAdmin;
            $approval->status = AdminApprovalStatus::Pending;
            $approval->maker_id = $maker->id;
            $approval->target_user_id = $lockedTarget->id;
            $approval->expires_at = now()->addHours($ttlHours);
            $approval->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_ADMIN_APPROVAL_REQUESTED,
                description: "Admin {$maker->email} mengajukan persetujuan Four-Eyes untuk mengaktifkan kembali Admin {$lockedTarget->email}.",
                subject: $approval,
                actor: $maker,
                request: $request,
            );

            return $approval;
        });
    }

    /**
     * Ajukan persetujuan Four-Eyes untuk menerbitkan ulang undangan akun Admin.
     *
     * @throws ValidationException
     */
    public function requestRegenerateAdminInvitation(
        User $maker,
        User $target,
        ?Request $request = null,
    ): AdminApprovalRequest {
        if (! $maker->isAdmin() || ! $maker->isActive() || $maker->id === $target->id) {
            throw ValidationException::withMessages([
                'user' => 'Anda tidak berwenang mengajukan penerbitan ulang undangan Admin ini.',
            ]);
        }

        $ttlHours = max(1, (int) config('library.four_eyes.ttl_hours', 24));

        return DB::transaction(function () use ($maker, $target, $ttlHours, $request): AdminApprovalRequest {
            $lockedTarget = User::query()->with('role')->whereKey($target->id)->lockForUpdate()->firstOrFail();

            if (! $lockedTarget->isAdmin() || ! $lockedTarget->isInvited()) {
                throw ValidationException::withMessages([
                    'user' => 'Target harus berupa akun Admin berstatus Diundang.',
                ]);
            }

            $hasPending = AdminApprovalRequest::query()
                ->where('action', AdminApprovalAction::RegenerateAdminInvitation->value)
                ->where('status', AdminApprovalStatus::Pending->value)
                ->where('target_user_id', $lockedTarget->id)
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->exists();

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'user' => "Sudah ada pengajuan penerbitan ulang undangan yang masih menunggu untuk {$lockedTarget->name}.",
                ]);
            }

            $approval = new AdminApprovalRequest;
            $approval->action = AdminApprovalAction::RegenerateAdminInvitation;
            $approval->status = AdminApprovalStatus::Pending;
            $approval->maker_id = $maker->id;
            $approval->target_user_id = $lockedTarget->id;
            $approval->expires_at = now()->addHours($ttlHours);
            $approval->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_ADMIN_APPROVAL_REQUESTED,
                description: "Admin {$maker->email} mengajukan persetujuan Four-Eyes untuk menerbitkan ulang undangan Admin {$lockedTarget->email}.",
                subject: $approval,
                actor: $maker,
                request: $request,
            );

            return $approval;
        });
    }

    /**
     * @return array{
     *     approval: AdminApprovalRequest,
     *     invitation_handoff: array{
     *         user: User,
     *         token: string,
     *         url: string,
     *         activation_code: string,
     *         raw_activation_code: string,
     *         expires_at: Carbon
     *     }|null
     * }
     *
     * @throws ValidationException
     */
    public function approve(
        AdminApprovalRequest $approval,
        User $checker,
        ?string $note = null,
        ?Request $request = null,
    ): array {
        $cleanNote = $this->cleanText($note);

        $outcome = DB::transaction(function () use ($approval, $checker, $cleanNote, $request): array {
            $locked = AdminApprovalRequest::query()
                ->with(['maker:id,name,email', 'targetUser.role'])
                ->whereKey($approval->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isPending()) {
                return ['status' => 'not_pending'];
            }

            if ($locked->isExpired()) {
                $locked->status = AdminApprovalStatus::Expired;
                $locked->decided_at = now();
                $locked->save();

                return ['status' => 'expired'];
            }

            if (! $checker->isAdmin() || ! $checker->isActive() || $checker->id === $locked->maker_id) {
                throw ValidationException::withMessages([
                    'approval' => 'Anda tidak berwenang menyetujui pengajuan Anda sendiri atau akun nonaktif.',
                ]);
            }

            if ($locked->target_user_id !== null && $checker->id === $locked->target_user_id) {
                throw ValidationException::withMessages([
                    'approval' => 'Admin target tidak dapat menyetujui aksi terhadap akunnya sendiri.',
                ]);
            }

            $handoff = null;

            if ($locked->action === AdminApprovalAction::InviteAdmin) {
                $name = (string) ($locked->payload['name'] ?? '');
                $email = EmailNormalizer::normalize((string) ($locked->payload['email'] ?? ''));

                if ($name === '' || $email === '' || User::query()->where('email', $email)->exists()) {
                    throw ValidationException::withMessages([
                        'approval' => 'Pengajuan undangan tidak dapat disetujui karena email sudah terdaftar atau data tidak lengkap.',
                    ]);
                }

                $handoff = $this->invitationService->createInvitedUser(
                    name: $name,
                    email: $email,
                    roleName: RoleName::Admin,
                    inviter: $checker,
                    request: $request,
                );
                $locked->target_user_id = $handoff['user']->id;
            } elseif ($locked->action === AdminApprovalAction::RegenerateAdminInvitation) {
                $target = User::query()->with('role')->whereKey($locked->target_user_id)->lockForUpdate()->first();
                if ($target === null || ! $target->isAdmin() || ! $target->isInvited()) {
                    throw ValidationException::withMessages([
                        'approval' => 'Akun Admin target tidak ditemukan atau tidak lagi berstatus Diundang.',
                    ]);
                }

                $handoff = $this->invitationService->regenerateInvitation($target, $checker, $request);
            } elseif ($locked->action === AdminApprovalAction::ResetAdminTwoFactor) {
                $target = User::query()->with('role')->whereKey($locked->target_user_id)->lockForUpdate()->first();
                if ($target === null || ! $target->isAdmin()) {
                    throw ValidationException::withMessages([
                        'approval' => 'Akun Admin target tidak ditemukan atau tidak lagi berperan sebagai Admin.',
                    ]);
                }

                $this->twoFactorService->resetByAdmin($checker, $target, $request);
            } elseif ($locked->action === AdminApprovalAction::DeactivateAdmin) {
                $target = User::query()->with('role')->whereKey($locked->target_user_id)->lockForUpdate()->first();
                if ($target === null || ! $target->isAdmin() || ! $target->isActive()) {
                    throw ValidationException::withMessages([
                        'approval' => 'Akun Admin target tidak ditemukan atau tidak lagi berstatus aktif.',
                    ]);
                }

                $activeAdmins = User::query()
                    ->whereHas('role', fn ($q) => $q->where('name', RoleName::Admin->value))
                    ->where('status', UserStatus::Active->value)
                    ->lockForUpdate()
                    ->count();

                if ($activeAdmins <= 1) {
                    throw ValidationException::withMessages([
                        'approval' => 'Tidak dapat menonaktifkan satu-satunya akun Admin yang masih aktif.',
                    ]);
                }

                $borrowedCount = $target->borrowedLoans()->lockForUpdate()->count();
                if ($borrowedCount > 0) {
                    throw ValidationException::withMessages([
                        'approval' => "Akun Admin {$target->name} masih memiliki {$borrowedCount} pinjaman aktif.",
                    ]);
                }

                $target->status = UserStatus::Inactive;
                $target->setRememberToken(Str::random(60));
                if ($locked->reason !== null) {
                    $target->last_reviewed_at = now();
                    $target->last_reviewed_by = $checker->id;
                    $target->last_review_decision = 'deactivated';
                    $target->last_review_note = mb_substr($locked->reason, 0, 255);
                }
                $target->save();

                DB::table('sessions')->where('user_id', $target->id)->delete();
                DB::table('password_reset_tokens')->where('email', mb_strtolower($target->email))->delete();
                DB::table('password_recovery_tokens')->where('user_id', $target->id)->delete();
                DB::table('user_invitations')->where('user_id', $target->id)->delete();

                ActivityLogger::record(
                    action: 'user.status_changed',
                    description: "Status akun {$target->email} diubah menjadi inactive melalui persetujuan Four-Eyes.",
                    subject: $target,
                    actor: $checker,
                    request: $request,
                );
            } elseif ($locked->action === AdminApprovalAction::ReactivateAdmin) {
                $target = User::query()->with('role')->whereKey($locked->target_user_id)->lockForUpdate()->first();
                if (
                    $target === null
                    || ! $target->isAdmin()
                    || $target->isActive()
                    || $target->isInvited()
                    || $target->isPendingVerification()
                    || $target->member_verified_at === null
                ) {
                    throw ValidationException::withMessages([
                        'approval' => 'Akun Admin target tidak ditemukan atau tidak lagi memenuhi syarat pengaktifan kembali.',
                    ]);
                }

                $target->status = UserStatus::Active;
                $target->save();

                ActivityLogger::record(
                    action: 'user.status_changed',
                    description: "Status akun {$target->email} diaktifkan kembali melalui persetujuan Four-Eyes.",
                    subject: $target,
                    actor: $checker,
                    request: $request,
                );
            }

            $locked->status = AdminApprovalStatus::Approved;
            $locked->checker_id = $checker->id;
            $locked->decided_at = now();
            $locked->decision_note = $cleanNote;
            $locked->save();

            $makerEmail = $locked->maker?->email ?? '#'.$locked->maker_id;
            ActivityLogger::record(
                action: ActivityLog::ACTION_ADMIN_APPROVAL_APPROVED,
                description: "Persetujuan Four-Eyes #{$locked->id} ({$locked->action->value}) disetujui oleh Checker {$checker->email} (Maker: {$makerEmail}).",
                subject: $locked,
                actor: $checker,
                request: $request,
            );

            return [
                'status' => 'approved',
                'approval' => $locked,
                'invitation_handoff' => $handoff,
            ];
        });

        if ($outcome['status'] === 'expired') {
            throw ValidationException::withMessages([
                'approval' => 'Pengajuan persetujuan ini telah melewati batas waktu dan ditandai kedaluwarsa.',
            ]);
        }

        if ($outcome['status'] === 'not_pending') {
            throw ValidationException::withMessages([
                'approval' => 'Pengajuan persetujuan ini sudah diproses sebelumnya.',
            ]);
        }

        return [
            'approval' => $outcome['approval'],
            'invitation_handoff' => $outcome['invitation_handoff'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function reject(
        AdminApprovalRequest $approval,
        User $checker,
        string $note,
        ?Request $request = null,
    ): AdminApprovalRequest {
        $cleanNote = trim($note);

        $outcome = DB::transaction(function () use ($approval, $checker, $cleanNote, $request): array {
            $locked = AdminApprovalRequest::query()
                ->with('maker:id,name,email')
                ->whereKey($approval->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isPending()) {
                return ['status' => 'not_pending'];
            }

            if ($locked->isExpired()) {
                $locked->status = AdminApprovalStatus::Expired;
                $locked->decided_at = now();
                $locked->save();

                return ['status' => 'expired'];
            }

            if (! $checker->isAdmin() || ! $checker->isActive() || $checker->id === $locked->maker_id) {
                throw ValidationException::withMessages([
                    'approval' => 'Anda tidak berwenang menolak pengajuan Anda sendiri.',
                ]);
            }

            if ($locked->target_user_id !== null && $checker->id === $locked->target_user_id) {
                throw ValidationException::withMessages([
                    'approval' => 'Admin target tidak dapat memutuskan pengajuan terhadap akunnya sendiri.',
                ]);
            }

            $locked->status = AdminApprovalStatus::Rejected;
            $locked->checker_id = $checker->id;
            $locked->decided_at = now();
            $locked->decision_note = $cleanNote;
            $locked->save();

            $makerEmail = $locked->maker?->email ?? '#'.$locked->maker_id;
            ActivityLogger::record(
                action: ActivityLog::ACTION_ADMIN_APPROVAL_REJECTED,
                description: "Persetujuan Four-Eyes #{$locked->id} ({$locked->action->value}) ditolak oleh Checker {$checker->email} (Maker: {$makerEmail}).",
                subject: $locked,
                actor: $checker,
                request: $request,
            );

            return [
                'status' => 'rejected',
                'approval' => $locked,
            ];
        });

        if ($outcome['status'] === 'expired') {
            throw ValidationException::withMessages([
                'approval' => 'Pengajuan persetujuan ini telah melewati batas waktu dan ditandai kedaluwarsa.',
            ]);
        }

        if ($outcome['status'] === 'not_pending') {
            throw ValidationException::withMessages([
                'approval' => 'Pengajuan persetujuan ini sudah diproses sebelumnya.',
            ]);
        }

        return $outcome['approval'];
    }

    /**
     * @throws ValidationException
     */
    public function cancel(
        AdminApprovalRequest $approval,
        User $maker,
        ?Request $request = null,
    ): AdminApprovalRequest {
        return DB::transaction(function () use ($approval, $maker, $request): AdminApprovalRequest {
            $locked = AdminApprovalRequest::query()
                ->whereKey($approval->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'approval' => 'Pengajuan persetujuan ini tidak lagi berstatus menunggu.',
                ]);
            }

            if ($maker->id !== $locked->maker_id) {
                throw ValidationException::withMessages([
                    'approval' => 'Hanya Admin pengaju yang dapat membatalkan permintaan ini.',
                ]);
            }

            $locked->status = AdminApprovalStatus::Cancelled;
            $locked->decided_at = now();
            $locked->save();

            ActivityLogger::record(
                action: ActivityLog::ACTION_ADMIN_APPROVAL_CANCELLED,
                description: "Admin {$maker->email} membatalkan pengajuan Four-Eyes #{$locked->id} ({$locked->action->value}).",
                subject: $locked,
                actor: $maker,
                request: $request,
            );

            return $locked;
        });
    }

    private function cleanText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 500);
    }
}
