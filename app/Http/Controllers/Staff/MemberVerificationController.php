<?php

namespace App\Http\Controllers\Staff;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\MemberVerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class MemberVerificationController extends Controller
{
    public function index(Request $request): View
    {
        $rawSearch = $request->query('search', '');
        $search = is_string($rawSearch) ? mb_substr(trim($rawSearch), 0, 150) : '';

        $rawFilter = $request->query('filter', 'ready');
        $filter = is_string($rawFilter) && in_array($rawFilter, ['ready', 'awaiting_upload', 'rejected', 'all'], true)
            ? $rawFilter
            : 'ready';

        $baseQuery = User::query()
            ->select([
                'id',
                'role_id',
                'name',
                'email',
                'identity_masked',
                'status',
                'ktm_photo_path',
                'ktm_uploaded_at',
                'ktm_upload_attempts',
                'verification_rejected_at',
                'verification_rejected_by',
                'verification_rejection_reason',
                'created_at',
            ])
            ->with(['role:id,name', 'verificationRejector:id,name'])
            ->whereHas('role', fn ($q) => $q->where('name', RoleName::Anggota->value))
            ->where('status', UserStatus::PendingVerification->value);

        $members = (clone $baseQuery)
            ->when($search !== '', function ($query) use ($search): void {
                $escaped = addcslashes($search, '%_\\');
                $query->where(function ($subQuery) use ($escaped): void {
                    $subQuery->where('name', 'like', "%{$escaped}%")
                        ->orWhere('email', 'like', "%{$escaped}%")
                        ->orWhere('identity_masked', 'like', "%{$escaped}%");
                });
            })
            ->when($filter === 'ready', fn ($q) => $q->whereNotNull('ktm_photo_path'))
            ->when($filter === 'awaiting_upload', fn ($q) => $q->whereNull('ktm_photo_path')->whereNull('verification_rejected_at'))
            ->when($filter === 'rejected', fn ($q) => $q->whereNull('ktm_photo_path')->whereNotNull('verification_rejected_at'))
            ->latest('ktm_uploaded_at')
            ->latest('id')
            ->paginate(15)
            ->appends(array_filter([
                'search' => $search,
                'filter' => $filter !== 'ready' ? $filter : '',
            ], static fn (string $v): bool => $v !== ''));

        $counts = [
            'ready' => (clone $baseQuery)->whereNotNull('ktm_photo_path')->count(),
            'awaiting_upload' => (clone $baseQuery)->whereNull('ktm_photo_path')->whereNull('verification_rejected_at')->count(),
            'rejected' => (clone $baseQuery)->whereNull('ktm_photo_path')->whereNotNull('verification_rejected_at')->count(),
        ];

        return view('staff.verifications.index', [
            'members' => $members,
            'counts' => $counts,
            'filters' => [
                'search' => $search,
                'filter' => $filter,
            ],
        ]);
    }

    public function showKtm(Request $request, User $user): Response
    {
        Gate::authorize('viewKtmPhoto', $user);

        if (! $user->isPendingVerification() || $user->ktm_photo_path === null || $user->ktm_photo_path === '') {
            abort(404);
        }

        if (! Storage::disk('local')->exists($user->ktm_photo_path)) {
            abort(404);
        }

        $bytes = Storage::disk('local')->get($user->ktm_photo_path);
        if (! is_string($bytes) || $bytes === '') {
            abort(404);
        }

        ActivityLogger::record(
            action: ActivityLog::ACTION_MEMBER_KTM_VIEWED,
            description: "Petugas {$request->user()->email} memeriksa foto KTM anggota {$user->email}.",
            subject: $user,
            actor: $request->user(),
            request: $request,
        );

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="ktm-verification.jpg"',
        ]);
    }

    public function approve(Request $request, User $user, MemberVerificationService $verificationService): RedirectResponse
    {
        Gate::authorize('verifyMember', $user);

        $verified = $verificationService->approveMember($user, $request->user(), $request);

        return redirect()
            ->route('staff.verifications.index')
            ->with('success', "Verifikasi anggota {$verified->name} disetujui dan foto KTM telah dihapus permanen.");
    }

    public function reject(Request $request, User $user, MemberVerificationService $verificationService): RedirectResponse
    {
        Gate::authorize('verifyMember', $user);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'reason.required' => 'Alasan penolakan verifikasi KTM wajib diisi.',
            'reason.min' => 'Alasan penolakan minimal 5 karakter.',
            'reason.max' => 'Alasan penolakan maksimal 500 karakter.',
        ]);

        $rejected = $verificationService->rejectMember(
            member: $user,
            staff: $request->user(),
            reason: (string) $validated['reason'],
            request: $request,
        );

        return redirect()
            ->route('staff.verifications.index')
            ->with('success', "Verifikasi KTM {$rejected->name} ditolak dan foto KTM lama telah dihapus.");
    }
}
