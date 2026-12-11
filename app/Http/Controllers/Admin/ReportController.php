<?php

namespace App\Http\Controllers\Admin;

use App\Enums\LoanStatus;
use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Services\ActivityLogger;
use App\Services\CsvSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('view-reports');

        $filters = $this->validatedFilters($request);

        $loans = $this->buildFilteredQuery($filters)
            ->latest('id')
            ->paginate(15)
            ->appends(array_filter($filters, static fn (string $v): bool => $v !== ''));

        return view('admin.reports.index', [
            'loans' => $loans,
            'statuses' => LoanStatus::cases(),
            'filters' => $filters,
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        Gate::authorize('view-reports');

        $filters = $this->validatedFilters($request);
        $maxExportRows = max(100, (int) config('library.reports.max_export_rows', 10000));

        ActivityLogger::record(
            action: 'report.exported_csv',
            description: 'Admin mengekspor laporan peminjaman ke format CSV.',
            subject: null,
            actor: $request->user(),
            request: $request,
        );

        $filename = 'laporan-peminjaman-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($filters, $maxExportRows): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, [
                'ID Transaksi',
                'Nama Anggota',
                'Email Anggota',
                'Judul Buku',
                'ISBN',
                'Status',
                'Total Denda',
                'Sudah Dibayar',
                'Status Denda',
                'Tanggal Pengajuan',
                'Tanggal Pinjam',
                'Tanggal Jatuh Tempo',
                'Tanggal Dikembalikan',
                'Disetujui Oleh',
                'Dikonfirmasi Kembali Oleh',
                'Catatan / Alasan Penolakan',
            ], ',', '"', '');

            $exportedCount = 0;

            $this->buildFilteredQuery($filters)
                ->latest('id')
                ->chunk(200, function ($loans) use ($handle, &$exportedCount, $maxExportRows): bool {
                    foreach ($loans as $loan) {
                        if ($exportedCount >= $maxExportRows) {
                            return false;
                        }

                        $statusLabel = $loan->isOverdue()
                            ? 'Terlambat'
                            : $loan->status->label();

                        $fine = $loan->fine;
                        $row = CsvSanitizer::sanitizeRow([
                            $loan->id,
                            $loan->member?->name ?? '-',
                            $loan->member?->email ?? '-',
                            $loan->book?->title ?? '-',
                            $loan->book?->isbn ?? '-',
                            $statusLabel,
                            $fine !== null ? (string) $fine->total_amount : '0',
                            $fine !== null ? (string) $fine->paid_amount : '0',
                            $fine !== null ? $fine->status->label() : '-',
                            $loan->requested_at?->format('Y-m-d H:i:s') ?? '-',
                            $loan->borrowed_at?->format('Y-m-d H:i:s') ?? '-',
                            $loan->due_at?->format('Y-m-d H:i:s') ?? '-',
                            $loan->returned_at?->format('Y-m-d H:i:s') ?? '-',
                            $loan->approver?->name ?? '-',
                            $loan->returnConfirmer?->name ?? '-',
                            $loan->rejection_reason ?? '-',
                        ]);

                        fputcsv($handle, $row, ',', '"', '');
                        $exportedCount++;
                    }

                    return $exportedCount < $maxExportRows;
                });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array{search: string, status: string, start_date: string, end_date: string}
     */
    private function validatedFilters(Request $request): array
    {
        $validator = Validator::make($request->query(), [
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'max:30'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ], [
            'start_date.date' => 'Format tanggal mulai tidak valid.',
            'end_date.date' => 'Format tanggal akhir tidak valid.',
            'end_date.after_or_equal' => 'Tanggal akhir harus sama dengan atau setelah tanggal mulai.',
        ]);

        if ($validator->fails()) {
            throw (new ValidationException($validator))->redirectTo(route('admin.reports.index'));
        }

        return [
            'search' => $this->queryScalar($request, 'search', 150),
            'status' => $this->queryScalar($request, 'status', 30),
            'start_date' => $this->queryScalar($request, 'start_date', 20),
            'end_date' => $this->queryScalar($request, 'end_date', 20),
        ];
    }

    /**
     * @param  array{search: string, status: string, start_date: string, end_date: string}  $filters
     * @return Builder<Loan>
     */
    private function buildFilteredQuery(array $filters): Builder
    {
        return Loan::query()
            ->select([
                'id',
                'member_id',
                'book_id',
                'approved_by',
                'returned_confirmed_by',
                'requested_at',
                'borrowed_at',
                'due_at',
                'returned_at',
                'expired_at',
                'status',
                'rejection_reason',
            ])
            ->with([
                'member:id,name,email',
                'book:id,title,author,isbn',
                'approver:id,name',
                'returnConfirmer:id,name',
                'fine:id,loan_id,total_amount,paid_amount,status',
            ])
            ->when($filters['search'] !== '', function (Builder $query) use ($filters) {
                $escaped = addcslashes($filters['search'], '%_\\');
                $query->where(function (Builder $subQuery) use ($escaped) {
                    $subQuery->whereHas('member', function (Builder $memberQuery) use ($escaped) {
                        $memberQuery->where('name', 'like', "%{$escaped}%")
                            ->orWhere('email', 'like', "%{$escaped}%");
                    })->orWhereHas('book', function (Builder $bookQuery) use ($escaped) {
                        $bookQuery->withTrashed()
                            ->where(function (Builder $innerBookQuery) use ($escaped) {
                                $innerBookQuery->where('title', 'like', "%{$escaped}%")
                                    ->orWhere('isbn', 'like', "%{$escaped}%");
                            });
                    });
                });
            })
            ->when($filters['status'] === 'overdue', function (Builder $query) {
                $query->whereIn('status', [LoanStatus::Borrowed->value, LoanStatus::ReturnPending->value])
                    ->whereNull('returned_at')
                    ->where('due_at', '<', now());
            })
            ->when($filters['status'] !== '' && $filters['status'] !== 'overdue', function (Builder $query) use ($filters) {
                $query->where('status', $filters['status']);
            })
            ->when($filters['start_date'] !== '', function (Builder $query) use ($filters) {
                $start = Carbon::parse($filters['start_date'])->startOfDay();
                $query->where('requested_at', '>=', $start);
            })
            ->when($filters['end_date'] !== '', function (Builder $query) use ($filters) {
                $end = Carbon::parse($filters['end_date'])->endOfDay();
                $query->where('requested_at', '<=', $end);
            });
    }
}
