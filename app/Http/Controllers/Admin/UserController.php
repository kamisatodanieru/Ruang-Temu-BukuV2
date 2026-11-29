<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', User::class);

        $search = $this->queryScalar($request, 'search', 150);
        $roleFilter = $this->queryScalar($request, 'role', 30);
        $statusFilter = $this->queryScalar($request, 'status', 30);

        $users = User::query()
            ->select(['id', 'role_id', 'name', 'email', 'status', 'created_at'])
            ->with('role:id,name')
            ->withCount(['borrowedLoans', 'unpaidFines'])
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
            ->latest('id')
            ->paginate(15)
            ->appends(array_filter([
                'search' => $search,
                'role' => $roleFilter,
                'status' => $statusFilter,
            ], static fn (string $v): bool => $v !== ''));

        return view('admin.users.index', [
            'users' => $users,
            'roles' => RoleName::cases(),
            'statuses' => UserStatus::cases(),
            'filters' => [
                'search' => $search,
                'role' => $roleFilter,
                'status' => $statusFilter,
            ],
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        Gate::authorize('create', User::class);

        $validated = $request->safe()->only(['name', 'email', 'role', 'password']);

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

            if ($lockedUser->isAdmin() && $newStatus === UserStatus::Inactive) {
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

            $lockedUser->status = $newStatus;

            if ($newStatus === UserStatus::Inactive) {
                $lockedUser->setRememberToken(Str::random(60));
            }

            $lockedUser->save();

            if ($newStatus === UserStatus::Inactive) {
                DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
            }

            $borrowedCount = $lockedUser->borrowedLoans()->count();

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
                'borrowed_count' => $borrowedCount,
            ];
        });

        $label = $result['status']->label();
        $message = "Status akun {$result['name']} berhasil diubah menjadi {$label}.";
        if ($result['status'] === UserStatus::Inactive && $result['borrowed_count'] > 0) {
            $message .= " Catatan: pengguna ini masih memegang {$result['borrowed_count']} buku aktif yang dapat tetap dikonfirmasi pengembaliannya oleh petugas.";
        }

        return redirect()->route('admin.users.index')->with('success', $message);
    }
}
