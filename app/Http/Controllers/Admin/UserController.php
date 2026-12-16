<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AdminApprovalService;
use App\Services\PasswordRecoveryService;
use App\Services\TwoFactorService;
use App\Services\UserInvitationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', User::class);

        $dormantDays = max(1, (int) config('library.dormant_days', 90));
        $search = $this->queryScalar($request, 'search', 150);
        $roleFilter = $this->queryScalar($request, 'role', 30);
        $statusFilter = $this->queryScalar($request, 'status', 30);
        $rawAuditFilter = $this->queryScalar($request, 'audit', 30);
        $auditFilter = in_array($rawAuditFilter, ['dormant', 'unreviewed'], true) ? $rawAuditFilter : '';

        $users = User::query()
            ->select([
                'id',
                'role_id',
                'name',
                'email',
                'status',
                'last_login_at',
                'last_reviewed_at',
                'last_reviewed_by',
                'last_review_decision',
                'last_review_note',
                'two_factor_enabled_at',
                'created_at',
            ])
            ->with(['role:id,name', 'lastReviewer:id,name', 'invitation:id,user_id,expires_at,activation_attempts'])
            ->withCount(['borrowedLoans', 'unpaidFines', 'webAuthnCredentials'])
            ->when($search !== '', function ($query) use ($search) {
                $escaped = addcslashes($search, '%_\\');
                $query->where(function ($subQuery) use ($escaped) {
                    $subQuery->where('name', 'like', "%{$escaped}%")
                        ->orWhere('email', 'like', "%{$escaped}%");
                });
            })
            ->when($roleFilter !== '', function ($query) use ($roleFilter) {
                $query->whereHas('role', fn ($q) => $q->where('name', $roleFilter));
            })
            ->when($statusFilter !== '', function ($query) use ($statusFilter) {
                $query->where('status', $statusFilter);
            })
            ->when($auditFilter === 'dormant', function ($query) use ($dormantDays) {
                $query->dormant($dormantDays);
            })
            ->when($auditFilter === 'unreviewed', function ($query) {
                $query->whereNull('last_reviewed_at');
            })
            ->latest('id')
            ->paginate(15)
            ->appends(array_filter([
                'search' => $search,
                'role' => $roleFilter,
                'status' => $statusFilter,
                'audit' => $auditFilter,
            ], static fn (string $v): bool => $v !== ''));

        $dormantCount = User::query()->dormant($dormantDays)->count();
        $unreviewedCount = User::query()->whereNull('last_reviewed_at')->count();

        return view('admin.users.index', [
            'users' => $users,
            'roles' => RoleName::cases(),
            'statuses' => UserStatus::cases(),
            'dormantDays' => $dormantDays,
            'dormantCount' => $dormantCount,
            'unreviewedCount' => $unreviewedCount,
            'filters' => [
                'search' => $search,
                'role' => $roleFilter,
                'status' => $statusFilter,
                'audit' => $auditFilter,
            ],
        ]);
    }

    public function store(
        StoreUserRequest $request,
        UserInvitationService $invitationService,
        AdminApprovalService $approvalService,
    ): RedirectResponse {
        Gate::authorize('create', User::class);

        $validated = $request->safe()->only(['name', 'email', 'role']);
        $roleName = RoleName::from((string) $validated['role']);

        if ($roleName === RoleName::Admin && $approvalService->requiresFourEyes()) {
            $approvalService->requestInviteAdmin(
                maker: $request->user(),
                name: (string) $validated['name'],
                email: (string) $validated['email'],
                reason: null,
                request: $request,
            );

            return redirect()
                ->route('admin.approvals.index')
                ->with('status', 'Permintaan undangan Admin baru diajukan dan menunggu persetujuan Admin kedua (Four-Eyes).');
        }

        try {
            $handoff = $invitationService->createInvitedUser(
                name: (string) $validated['name'],
                email: (string) $validated['email'],
                roleName: $roleName,
                inviter: $request->user(),
                request: $request,
            );
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => 'Alamat email sudah terdaftar.',
            ]);
        }

        return redirect()
            ->route('admin.users.index')
            ->with('success', "Undangan akun {$roleName->label()} untuk {$handoff['user']->name} berhasil dibuat.")
            ->with('invitation_handoff', [
                'name' => $handoff['user']->name,
                'email' => $handoff['user']->email,
                'role' => $roleName->label(),
                'url' => $handoff['url'],
                'activation_code' => $handoff['activation_code'],
                'expires_at' => $handoff['expires_at']->format('d M Y H:i'),
            ]);
    }

    public function regenerateInvitation(
        Request $request,
        User $user,
        UserInvitationService $invitationService,
        AdminApprovalService $approvalService,
    ): RedirectResponse {
        Gate::authorize('manageInvitation', $user);

        $user->loadMissing('role');

        if ($user->isAdmin() && ! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.users.index'),
                'Konfirmasi kata sandi diperlukan untuk menerbitkan ulang undangan akun Admin.',
            );
        }

        if ($user->isAdmin() && $approvalService->requiresFourEyes()) {
            $approvalService->requestRegenerateAdminInvitation(
                maker: $request->user(),
                target: $user,
                request: $request,
            );

            return redirect()
                ->route('admin.approvals.index')
                ->with('status', "Permintaan penerbitan ulang undangan Admin {$user->name} diajukan dan menunggu persetujuan Admin kedua (Four-Eyes).");
        }

        $handoff = $invitationService->regenerateInvitation($user, $request->user(), $request);

        return redirect()
            ->route('admin.users.index')
            ->with('success', "Tautan undangan baru untuk {$handoff['user']->name} berhasil diterbitkan.")
            ->with('invitation_handoff', [
                'name' => $handoff['user']->name,
                'email' => $handoff['user']->email,
                'role' => RoleName::tryFrom((string) $handoff['user']->role?->name)?->label() ?? strtoupper((string) $handoff['user']->role?->name),
                'url' => $handoff['url'],
                'activation_code' => $handoff['activation_code'],
                'expires_at' => $handoff['expires_at']->format('d M Y H:i'),
            ]);
    }

    public function cancelInvitation(Request $request, User $user, UserInvitationService $invitationService): RedirectResponse
    {
        Gate::authorize('manageInvitation', $user);

        $user->loadMissing('role');

        if ($user->isAdmin() && ! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.users.index'),
                'Konfirmasi kata sandi diperlukan untuk membatalkan undangan akun Admin.',
            );
        }

        $cancelled = $invitationService->cancelInvitation($user, $request->user(), $request);

        return redirect()
            ->route('admin.users.index')
            ->with('success', "Undangan akun {$cancelled->name} berhasil dibatalkan.");
    }

    public function toggleStatus(
        Request $request,
        User $user,
        AdminApprovalService $approvalService,
    ): RedirectResponse {
        Gate::authorize('toggleStatus', $user);

        $user->loadMissing('role');

        if ($user->isAdmin() && ! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.users.index'),
                'Konfirmasi kata sandi diperlukan untuk mengubah status akun sesama Admin.',
            );
        }

        if ($user->isAdmin() && $approvalService->requiresFourEyes()) {
            if ($user->isActive()) {
                $approvalService->requestDeactivateAdmin(
                    maker: $request->user(),
                    target: $user,
                    reason: null,
                    request: $request,
                );

                return redirect()
                    ->route('admin.approvals.index')
                    ->with('status', "Permintaan penonaktifan akun Admin {$user->name} diajukan dan menunggu persetujuan Admin kedua (Four-Eyes).");
            }

            if (! $user->isInvited() && ! $user->isPendingVerification() && $user->member_verified_at !== null) {
                $approvalService->requestReactivateAdmin(
                    maker: $request->user(),
                    target: $user,
                    request: $request,
                );

                return redirect()
                    ->route('admin.approvals.index')
                    ->with('status', "Permintaan pengaktifan kembali akun Admin {$user->name} diajukan dan menunggu persetujuan Admin kedua (Four-Eyes).");
            }
        }

        $result = DB::transaction(function () use ($user, $request): array {
            $lockedUser = User::query()->with('role')->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($lockedUser->isInvited()) {
                throw ValidationException::withMessages([
                    'user' => 'Akun berstatus Diundang belum diaktifkan. Gunakan tombol Buat Ulang atau Batalkan Undangan.',
                ]);
            }

            if ($lockedUser->isPendingVerification()) {
                throw ValidationException::withMessages([
                    'user' => 'Akun anggota masih menunggu verifikasi KTM oleh Petugas dan tidak dapat diaktifkan langsung.',
                ]);
            }

            $newStatus = $lockedUser->isActive() ? UserStatus::Inactive : UserStatus::Active;

            if ($newStatus === UserStatus::Active && $lockedUser->member_verified_at === null) {
                throw ValidationException::withMessages([
                    'user' => 'Akun ini belum pernah menyelesaikan aktivasi undangan atau verifikasi KTM, sehingga tidak dapat diaktifkan langsung.',
                ]);
            }

            if ($newStatus === UserStatus::Inactive) {
                if ($lockedUser->isAdmin()) {
                    $activeAdminCount = User::query()
                        ->whereHas('role', fn ($q) => $q->where('name', RoleName::Admin->value))
                        ->where('status', UserStatus::Active->value)
                        ->lockForUpdate()
                        ->count();

                    if ($activeAdminCount <= 1) {
                        throw ValidationException::withMessages([
                            'user' => 'Tidak dapat menonaktifkan satu-satunya akun Admin yang masih aktif.',
                        ]);
                    }
                }

                $borrowedCount = $lockedUser->borrowedLoans()->lockForUpdate()->count();
                if ($borrowedCount > 0) {
                    throw ValidationException::withMessages([
                        'user' => "Tidak dapat menonaktifkan akun {$lockedUser->name} karena masih memiliki {$borrowedCount} pinjaman buku aktif yang belum dikembalikan.",
                    ]);
                }
            }

            $lockedUser->status = $newStatus;

            if ($newStatus === UserStatus::Inactive) {
                $lockedUser->setRememberToken(Str::random(60));
            }

            $lockedUser->save();

            if ($newStatus === UserStatus::Inactive) {
                DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
                DB::table('password_reset_tokens')->where('email', mb_strtolower($lockedUser->email))->delete();
                DB::table('password_recovery_tokens')->where('user_id', $lockedUser->id)->delete();
                DB::table('user_invitations')->where('user_id', $lockedUser->id)->delete();
            }

            ActivityLogger::record(
                action: 'user.status_changed',
                description: "Status akun {$lockedUser->email} diubah menjadi {$newStatus->value}.",
                subject: $lockedUser,
                actor: $request->user(),
                request: $request,
            );

            return [
                'name' => $lockedUser->name,
                'status' => $newStatus,
            ];
        });

        $label = $result['status']->label();
        $message = "Status akun {$result['name']} berhasil diubah menjadi {$label}.";

        return redirect()->route('admin.users.index')->with('success', $message);
    }

    public function reviewAccess(
        Request $request,
        User $user,
        AdminApprovalService $approvalService,
    ): RedirectResponse {
        Gate::authorize('reviewAccess', $user);

        $validated = $request->validate([
            'decision' => ['required', 'string', Rule::in(['retained', 'deactivated'])],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'decision.required' => 'Keputusan peninjauan akses wajib dipilih.',
            'decision.in' => 'Keputusan peninjauan akses tidak valid.',
            'note.max' => 'Catatan peninjauan maksimal 255 karakter.',
        ]);

        $decision = (string) $validated['decision'];
        $cleanNote = isset($validated['note']) && trim((string) $validated['note']) !== ''
            ? trim((string) $validated['note'])
            : null;

        $user->loadMissing('role');

        if ($decision === 'deactivated' && $user->isAdmin() && ! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.users.index'),
                'Konfirmasi kata sandi diperlukan untuk menonaktifkan akun sesama Admin.',
            );
        }

        if ($decision === 'deactivated' && $user->isAdmin() && $user->isActive() && $approvalService->requiresFourEyes()) {
            $approvalService->requestDeactivateAdmin(
                maker: $request->user(),
                target: $user,
                reason: $cleanNote,
                request: $request,
            );

            return redirect()
                ->route('admin.approvals.index')
                ->with('status', "Permintaan penonaktifan akun Admin {$user->name} dari peninjauan akses diajukan untuk persetujuan Four-Eyes.");
        }

        $ktmPathToDelete = null;

        $targetName = DB::transaction(function () use ($user, $decision, $cleanNote, $request, &$ktmPathToDelete): string {
            $lockedUser = User::query()->with('role')->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $dormantDays = max(1, (int) config('library.dormant_days', 90));

            if ($lockedUser->isInvited()) {
                throw ValidationException::withMessages([
                    'user' => 'Akun berstatus Diundang dikelola melalui menu Batalkan / Buat Ulang Undangan.',
                ]);
            }

            if ($decision === 'retained' && $lockedUser->isDormant($dormantDays) && ($cleanNote === null || mb_strlen($cleanNote) < 5)) {
                throw ValidationException::withMessages([
                    'user' => 'Akun tergolong dormant. Wajib isi catatan alasan pengecualian minimal 5 karakter untuk mempertahankan akses.',
                ]);
            }

            if ($decision === 'deactivated') {
                if ($lockedUser->isAdmin() && $lockedUser->isActive()) {
                    $activeAdminCount = User::query()
                        ->whereHas('role', fn ($q) => $q->where('name', RoleName::Admin->value))
                        ->where('status', UserStatus::Active->value)
                        ->lockForUpdate()
                        ->count();

                    if ($activeAdminCount <= 1) {
                        throw ValidationException::withMessages([
                            'user' => 'Tidak dapat menonaktifkan satu-satunya akun Admin yang masih aktif.',
                        ]);
                    }
                }

                $borrowedCount = $lockedUser->borrowedLoans()->lockForUpdate()->count();
                if ($borrowedCount > 0) {
                    throw ValidationException::withMessages([
                        'user' => "Tidak dapat menonaktifkan akun {$lockedUser->name} karena masih memiliki {$borrowedCount} pinjaman buku aktif yang belum dikembalikan.",
                    ]);
                }

                if ($lockedUser->status !== UserStatus::Inactive) {
                    $lockedUser->status = UserStatus::Inactive;
                    $lockedUser->setRememberToken(Str::random(60));
                }

                if ($lockedUser->ktm_photo_path !== null && $lockedUser->ktm_photo_path !== '') {
                    $ktmPathToDelete = $lockedUser->ktm_photo_path;
                    $lockedUser->ktm_photo_path = null;
                }

                DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
                DB::table('password_reset_tokens')->where('email', mb_strtolower($lockedUser->email))->delete();
                DB::table('password_recovery_tokens')->where('user_id', $lockedUser->id)->delete();
                DB::table('user_invitations')->where('user_id', $lockedUser->id)->delete();
            }

            $lockedUser->last_reviewed_at = now();
            $lockedUser->last_reviewed_by = $request->user()->id;
            $lockedUser->last_review_decision = $decision;
            $lockedUser->last_review_note = $cleanNote;
            $lockedUser->save();

            $decisionLabel = $decision === 'deactivated' ? 'Dinonaktifkan' : 'Dipertahankan';
            $roleName = $lockedUser->role?->name ?? '-';
            $notePart = $cleanNote !== null ? " Catatan: {$cleanNote}" : '';

            ActivityLogger::record(
                action: 'user.access_reviewed',
                description: "Peninjauan akses akun {$lockedUser->email} (role: {$roleName}) -> {$decisionLabel}.{$notePart}",
                subject: $lockedUser,
                actor: $request->user(),
                request: $request,
            );

            return $lockedUser->name;
        });

        if ($ktmPathToDelete !== null && $ktmPathToDelete !== '') {
            Storage::disk('local')->delete($ktmPathToDelete);
        }

        $decisionText = $decision === 'deactivated' ? 'dinonaktifkan' : 'dipertahankan';

        return redirect()
            ->route('admin.users.index')
            ->with('success', "Peninjauan akses akun {$targetName} telah dicatat ({$decisionText}).");
    }

    public function resetTwoFactor(
        Request $request,
        User $user,
        TwoFactorService $twoFactorService,
        AdminApprovalService $approvalService,
    ): RedirectResponse {
        Gate::authorize('resetTwoFactor', $user);

        $user->loadMissing('role');

        if (! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.users.index'),
                'Konfirmasi kata sandi diperlukan untuk mereset 2FA akun pengguna.',
            );
        }

        if (! $user->hasTwoFactorEnabled() && ! $user->webAuthnCredentials()->exists()) {
            return redirect()
                ->route('admin.users.index')
                ->with('status', "Akun {$user->name} belum mengaktifkan 2FA.");
        }

        if ($user->isAdmin() && $approvalService->requiresFourEyes()) {
            $approvalService->requestResetAdminTwoFactor(
                maker: $request->user(),
                target: $user,
                reason: null,
                request: $request,
            );

            return redirect()
                ->route('admin.approvals.index')
                ->with('status', "Permintaan reset 2FA akun Admin {$user->name} diajukan dan menunggu persetujuan Admin kedua (Four-Eyes).");
        }

        $twoFactorService->resetByAdmin($request->user(), $user, $request);

        return redirect()
            ->route('admin.users.index')
            ->with('success', "2FA akun {$user->name} berhasil direset dan seluruh sesi aktifnya telah diputus.");
    }

    public function issuePasswordRecovery(
        Request $request,
        User $user,
        PasswordRecoveryService $recoveryService,
    ): RedirectResponse {
        Gate::authorize('issuePasswordRecovery', $user);

        if (! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.users.index'),
                'Konfirmasi kata sandi diperlukan untuk menerbitkan tautan pemulihan sandi Petugas.',
            );
        }

        $handoff = $recoveryService->issueRecoveryLink($user, $request->user(), $request);

        return redirect()
            ->route('admin.users.index')
            ->with('success', "Tautan pemulihan sandi untuk {$handoff['user']->name} berhasil diterbitkan.")
            ->with('recovery_handoff', [
                'name' => $handoff['user']->name,
                'email' => $handoff['user']->email,
                'role' => RoleName::tryFrom((string) $handoff['user']->role?->name)?->label() ?? strtoupper((string) $handoff['user']->role?->name),
                'url' => $handoff['url'],
                'confirmation_code' => $handoff['confirmation_code'],
                'expires_at' => $handoff['expires_at']->format('d M Y H:i'),
            ]);
    }
}
