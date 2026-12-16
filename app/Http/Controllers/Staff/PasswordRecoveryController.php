<?php

namespace App\Http\Controllers\Staff;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PasswordRecoveryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class PasswordRecoveryController extends Controller
{
    public function index(Request $request): View
    {
        $search = $this->queryScalar($request, 'search', 150);

        $members = User::query()
            ->select([
                'id',
                'role_id',
                'name',
                'email',
                'identity_masked',
                'status',
                'last_login_at',
            ])
            ->with('role:id,name')
            ->whereHas('role', fn ($q) => $q->where('name', RoleName::Anggota->value))
            ->whereIn('status', [
                UserStatus::Active->value,
                UserStatus::PendingVerification->value,
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $escaped = addcslashes($search, '%_\\');
                $query->where(function ($subQuery) use ($escaped): void {
                    $subQuery->where('name', 'like', "%{$escaped}%")
                        ->orWhere('email', 'like', "%{$escaped}%")
                        ->orWhere('identity_masked', 'like', "%{$escaped}%");
                });
            })
            ->orderBy('name')
            ->paginate(15)
            ->appends(array_filter(['search' => $search]));

        return view('staff.recovery.index', [
            'members' => $members,
            'search' => $search,
        ]);
    }

    public function issue(Request $request, User $user, PasswordRecoveryService $recoveryService): RedirectResponse
    {
        Gate::authorize('issuePasswordRecovery', $user);

        $handoff = $recoveryService->issueRecoveryLink($user, $request->user(), $request);

        return redirect()
            ->route('staff.recovery.index')
            ->with('success', "Tautan pemulihan sandi untuk {$handoff['user']->name} berhasil diterbitkan.")
            ->with('recovery_handoff', [
                'name' => $handoff['user']->name,
                'email' => $handoff['user']->email,
                'role' => RoleName::Anggota->label(),
                'url' => $handoff['url'],
                'confirmation_code' => $handoff['confirmation_code'],
                'expires_at' => $handoff['expires_at']->format('d M Y H:i'),
            ]);
    }
}
