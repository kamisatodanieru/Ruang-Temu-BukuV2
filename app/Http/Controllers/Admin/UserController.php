<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\TwoFactorService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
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
            ->with(['role:id,name', 'lastReviewer:id,name'])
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

    public function store(StoreUserRequest $request): RedirectResponse
    {
        Gate::authorize('create', User::class);

        $validated = $request->safe()->only(['name', 'email', 'role', 'password']);

        try {
            DB::transaction(function () use ($validated, $request): void {
                $role = Role::query()->firstOrCreate([
                    'name' => $validated['role'],
                ]);

                $newUser = new User([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                ]);
                $newUser->role_id = $role->id;
                $newUser->status = UserStatus::Active;
                $newUser->save();

                ActivityLogger::record(
                    action: 'user.created_by_admin',
                    description: "Admin membuat akun {$role->name}: {$newUser->email}",
                    subject: $newUser,
                    actor: $request->user(),
                    request: $request,
                );
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => 'Alamat email sudah terdaftar.',
            ]);
        }

        return redirect()->route('admin.users.index')->with('success', 'Akun pengguna baru berhasil dibuat.');
    }

    public function toggleStatus(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('toggleStatus', $user);

        $user->loadMissing('role');

        if ($user->isAdmin() && ! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.users.index'),
                'Konfirmasi kata sandi diperlukan untuk mengubah status akun sesama Admin.',
            );
        }

        $result = DB::transaction(function () use ($user, $request): array {
            $lockedUser = User::query()->with('role')->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $newStatus = $lockedUser->isActive() ? UserStatus::Inactive : UserStatus::Active;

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

    public function reviewAccess(Request $request, User $user): RedirectResponse
    {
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

        $targetName = DB::transaction(function () use ($user, $decision, $cleanNote, $request): string {
            $lockedUser = User::query()->with('role')->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $dormantDays = max(1, (int) config('library.dormant_days', 90));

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

                DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
                DB::table('password_reset_tokens')->where('email', mb_strtolower($lockedUser->email))->delete();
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

        $decisionText = $decision === 'deactivated' ? 'dinonaktifkan' : 'dipertahankan';

        return redirect()
            ->route('admin.users.index')
            ->with('success', "Peninjauan akses akun {$targetName} telah dicatat ({$decisionText}).");
    }

    public function resetTwoFactor(Request $request, User $user, TwoFactorService $twoFactorService): RedirectResponse
    {
        Gate::authorize('resetTwoFactor', $user);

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

        $twoFactorService->resetByAdmin($request->user(), $user, $request);

        return redirect()
            ->route('admin.users.index')
            ->with('success', "2FA akun {$user->name} berhasil direset dan seluruh sesi aktifnya telah diputus.");
    }
}
