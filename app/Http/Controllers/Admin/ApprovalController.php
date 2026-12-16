<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminApprovalStatus;
use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Models\AdminApprovalRequest;
use App\Services\AdminApprovalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ApprovalController extends Controller
{
    public function index(Request $request, AdminApprovalService $approvalService): View
    {
        Gate::authorize('viewAny', AdminApprovalRequest::class);

        $rawFilter = $this->queryScalar($request, 'filter', 20);
        $filter = in_array($rawFilter, ['pending', 'history', 'all'], true) ? $rawFilter : 'pending';

        $approvals = AdminApprovalRequest::query()
            ->with([
                'maker:id,name,email',
                'checker:id,name,email',
                'targetUser:id,name,email',
            ])
            ->when($filter === 'pending', fn ($q) => $q->where('status', AdminApprovalStatus::Pending->value))
            ->when($filter === 'history', fn ($q) => $q->where('status', '!=', AdminApprovalStatus::Pending->value))
            ->latest('id')
            ->paginate(15)
            ->appends(array_filter(['filter' => $filter !== 'pending' ? $filter : '']));

        $activeAdminCount = $approvalService->activeAdminCount();
        $pendingCount = AdminApprovalRequest::query()
            ->where('status', AdminApprovalStatus::Pending->value)
            ->count();

        return view('admin.approvals.index', [
            'approvals' => $approvals,
            'filter' => $filter,
            'activeAdminCount' => $activeAdminCount,
            'fourEyesActive' => $approvalService->requiresFourEyes(),
            'pendingCount' => $pendingCount,
        ]);
    }

    public function approve(
        Request $request,
        AdminApprovalRequest $approval,
        AdminApprovalService $approvalService,
    ): RedirectResponse {
        Gate::authorize('approve', $approval);

        if (! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.approvals.index'),
                'Konfirmasi kata sandi diperlukan untuk menyetujui aksi Admin (Four-Eyes).',
            );
        }

        $validated = $request->validate([
            'decision_note' => ['nullable', 'string', 'max:500'],
        ], [
            'decision_note.max' => 'Catatan persetujuan maksimal 500 karakter.',
        ]);

        $result = $approvalService->approve(
            approval: $approval,
            checker: $request->user(),
            note: $validated['decision_note'] ?? null,
            request: $request,
        );

        $redirect = redirect()
            ->route('admin.approvals.index')
            ->with('success', "Persetujuan #{$result['approval']->id} ({$result['approval']->action->label()}) berhasil disetujui dan dieksekusi.");

        if ($result['invitation_handoff'] !== null) {
            $handoff = $result['invitation_handoff'];
            $redirect->with('invitation_handoff', [
                'name' => $handoff['user']->name,
                'email' => $handoff['user']->email,
                'role' => RoleName::Admin->label(),
                'url' => $handoff['url'],
                'activation_code' => $handoff['activation_code'],
                'expires_at' => $handoff['expires_at']->format('d M Y H:i'),
            ]);
        }

        return $redirect;
    }

    public function reject(
        Request $request,
        AdminApprovalRequest $approval,
        AdminApprovalService $approvalService,
    ): RedirectResponse {
        Gate::authorize('reject', $approval);

        $validated = $request->validate([
            'decision_note' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'decision_note.required' => 'Alasan penolakan persetujuan wajib diisi.',
            'decision_note.min' => 'Alasan penolakan minimal 5 karakter.',
            'decision_note.max' => 'Alasan penolakan maksimal 500 karakter.',
        ]);

        $rejected = $approvalService->reject(
            approval: $approval,
            checker: $request->user(),
            note: (string) $validated['decision_note'],
            request: $request,
        );

        return redirect()
            ->route('admin.approvals.index')
            ->with('success', "Pengajuan #{$rejected->id} berhasil ditolak.");
    }

    public function cancel(
        Request $request,
        AdminApprovalRequest $approval,
        AdminApprovalService $approvalService,
    ): RedirectResponse {
        Gate::authorize('cancel', $approval);

        $cancelled = $approvalService->cancel($approval, $request->user(), $request);

        return redirect()
            ->route('admin.approvals.index')
            ->with('success', "Pengajuan #{$cancelled->id} berhasil dibatalkan.");
    }
}
