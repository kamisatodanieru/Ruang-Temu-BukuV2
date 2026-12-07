<?php

namespace App\Http\Controllers\Staff;

use App\Enums\LoanStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Loan\RejectLoanRequest;
use App\Models\Fine;
use App\Models\Loan;
use App\Services\FinePaymentService;
use App\Services\LoanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class LoanController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Loan::class);

        $search = $this->queryScalar($request, 'search', 150);
        $rawStatus = $this->queryScalar($request, 'status', 30);
        $allowedStatuses = array_merge(
            array_map(static fn (LoanStatus $case): string => $case->value, LoanStatus::cases()),
            ['overdue', 'returns']
        );
        $statusFilter = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : '';

        $loans = Loan::query()
            ->select([
                'id',
                'member_id',
                'book_id',
                'approved_by',
                'requested_at',
                'borrowed_at',
                'due_at',
                'return_requested_at',
                'returned_at',
                'expired_at',
                'status',
                'rejection_reason',
            ])
            ->with([
                'member:id,name,email,status',
                'book:id,title,author,isbn,available_stock',
                'approver:id,name',
                'fine:id,loan_id,overdue_days,fine_per_day,total_amount,paid_amount,status',
            ])
            ->when($search !== '', function ($query) use ($search) {
                $escaped = addcslashes($search, '%_\\');
                $query->where(function ($subQuery) use ($escaped) {
                    $subQuery->whereHas('member', function ($memberQuery) use ($escaped) {
                        $memberQuery->where('name', 'like', "%{$escaped}%")
                            ->orWhere('email', 'like', "%{$escaped}%");
                    })->orWhereHas('book', function ($bookQuery) use ($escaped) {
                        $bookQuery->withTrashed()
                            ->where(function ($innerBookQuery) use ($escaped) {
                                $innerBookQuery->where('title', 'like', "%{$escaped}%")
                                    ->orWhere('isbn', 'like', "%{$escaped}%");
                            });
                    });
                });
            })
            ->when($statusFilter === 'returns', function ($query) {
                $query->whereIn('status', [LoanStatus::ReturnPending->value, LoanStatus::Borrowed->value])
                    ->whereNull('returned_at')
                    ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [LoanStatus::ReturnPending->value]);
            })
            ->when($statusFilter === 'overdue', function ($query) {
                $query->whereIn('status', [LoanStatus::Borrowed->value, LoanStatus::ReturnPending->value])
                    ->whereNull('returned_at')
                    ->where('due_at', '<', now());
            })
            ->when(! in_array($statusFilter, ['', 'overdue', 'returns'], true), function ($query) use ($statusFilter) {
                $query->where('status', $statusFilter);
            })
            ->latest('id')
            ->paginate(15)
            ->appends(array_filter([
                'search' => $search,
                'status' => $statusFilter,
            ], static fn (string $v): bool => $v !== ''));

        $pendingCount = Loan::query()->where('status', LoanStatus::Pending->value)->count();
        $borrowedCount = Loan::query()->where('status', LoanStatus::Borrowed->value)->count();
        $returnPendingCount = Loan::query()->where('status', LoanStatus::ReturnPending->value)->count();

        return view('staff.loans.index', [
            'loans' => $loans,
            'pendingCount' => $pendingCount,
            'borrowedCount' => $borrowedCount,
            'returnPendingCount' => $returnPendingCount,
            'statuses' => LoanStatus::cases(),
            'filters' => [
                'search' => $search,
                'status' => $statusFilter,
            ],
        ]);
    }

    public function show(Loan $loan, FinePaymentService $finePaymentService): View
    {
        Gate::authorize('view', $loan);

        $loan->loadMissing('fine');
        if ($loan->fine !== null) {
            $finePaymentService->syncPaymentStatusFromMidtrans($loan->fine);
            $loan->unsetRelation('fine');
        }

        $loan->load([
            'member:id,name,email,status',
            'book:id,category_id,title,author,publisher,isbn,total_stock,available_stock,cover_path,deleted_at',
            'book.category:id,name',
            'approver:id,name',
            'rejector:id,name',
            'returnConfirmer:id,name',
            'fine.latestPayment',
            'fine.waiver:id,name',
        ]);

        return view('staff.loans.show', [
            'loan' => $loan,
        ]);
    }

    public function approve(Request $request, Loan $loan, LoanService $loanService): RedirectResponse
    {
        Gate::authorize('approve', $loan);

        $loanService->approveLoan($loan, $request->user(), $request);

        return redirect()
            ->back()
            ->with('success', 'Permintaan peminjaman berhasil disetujui. Buku kini berstatus sedang dipinjam.');
    }

    public function reject(RejectLoanRequest $request, Loan $loan, LoanService $loanService): RedirectResponse
    {
        Gate::authorize('reject', $loan);

        $loanService->rejectLoan(
            loan: $loan,
            actor: $request->user(),
            reason: (string) $request->validated('rejection_reason'),
            request: $request,
        );

        return redirect()
            ->back()
            ->with('success', 'Permintaan peminjaman telah ditolak.');
    }

    public function returnBook(Request $request, Loan $loan, LoanService $loanService): RedirectResponse
    {
        Gate::authorize('returnBook', $loan);

        $loanService->returnLoan($loan, $request->user(), $request);

        return redirect()
            ->back()
            ->with('success', 'Pengembalian buku berhasil dikonfirmasi dan stok tersedia telah diperbarui.');
    }

    public function payFineCash(Request $request, Fine $fine, FinePaymentService $finePaymentService): RedirectResponse
    {
        Gate::authorize('recordCashPayment', $fine);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $finePaymentService->recordCashPayment(
            fine: $fine,
            actor: $request->user(),
            note: $validated['note'] ?? null,
            request: $request,
        );

        return redirect()
            ->back()
            ->with('success', 'Pelunasan denda tunai berhasil dicatat.');
    }

    public function waiveFine(Request $request, Fine $fine, FinePaymentService $finePaymentService): RedirectResponse
    {
        Gate::authorize('waive', $fine);

        $validated = $request->validate([
            'waived_reason' => ['required', 'string', 'min:5', 'max:255'],
        ], [
            'waived_reason.required' => 'Alasan pembebasan denda wajib diisi.',
            'waived_reason.min' => 'Alasan pembebasan denda minimal 5 karakter.',
            'waived_reason.max' => 'Alasan pembebasan denda maksimal 255 karakter.',
        ]);

        $finePaymentService->waiveFine(
            fine: $fine,
            actor: $request->user(),
            reason: (string) $validated['waived_reason'],
            request: $request,
        );

        return redirect()
            ->back()
            ->with('success', 'Tagihan denda berhasil dibebaskan.');
    }
}
