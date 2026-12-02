<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogger;
use App\Services\BackupScheduleService;
use App\Services\BackupService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BackupController extends Controller
{
    public function __construct(
        private readonly BackupService $backupService,
        private readonly BackupScheduleService $backupScheduleService,
    ) {}

    public function index(): View
    {
        Gate::authorize('manage-backups');

        $backups = $this->backupService->listBackups();

        $policy = [
            'disk' => $this->backupService->backupDisk(),
            'rpo_hours' => (int) config('library.backup.rpo_hours', 24),
            'rto_hours' => (int) config('library.backup.rto_hours', 4),
            'retention_days' => (int) config('library.backup.retention_days', 30),
            'max_backups' => (int) config('library.backup.max_backups', 10),
            'encryption_enabled' => $this->backupService->isEncryptionConfigured(),
        ];

        return view('admin.backups.index', [
            'backups' => $backups,
            'policy' => $policy,
            'scheduleData' => $this->backupScheduleService->getScheduleViewData(),
            'daysOfWeek' => BackupScheduleService::DAYS_OF_WEEK,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-backups');

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:full,db'],
        ], [
            'type.required' => 'Jenis cadangan wajib dipilih.',
            'type.in' => 'Jenis cadangan harus berupa Lengkap atau Basis Data.',
        ]);

        try {
            $result = $this->backupService->createBackup($validated['type'], $request->user());
            $pruned = $this->backupService->pruneOldBackups();

            $typeLabel = $result['backup_type'] === 'full' ? 'Lengkap' : 'Basis Data';
            $encLabel = $result['encrypted'] ? 'Terenkripsi' : 'Standar';
            ActivityLogger::record(
                action: 'backup.created',
                description: "Membuat cadangan {$result['filename']} ({$typeLabel}, {$encLabel}).",
                subject: null,
                actor: $request->user(),
                request: $request,
            );

            if ($pruned !== []) {
                ActivityLogger::record(
                    action: 'backup.pruned',
                    description: 'Menghapus '.count($pruned).' arsip cadangan lama secara otomatis.',
                    subject: null,
                    actor: $request->user(),
                    request: $request,
                );
            }

            return redirect()
                ->route('admin.backups.index')
                ->with('success', "Arsip cadangan {$result['filename']} berhasil dibuat.");
        } catch (Throwable $e) {
            Log::error('Gagal membuat arsip cadangan.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'user_id' => $request->user()?->id,
            ]);

            return redirect()
                ->route('admin.backups.index')
                ->with('error', 'Gagal membuat arsip cadangan. Periksa konfigurasi enkripsi atau ruang penyimpanan sistem.');
        }
    }

    public function verify(Request $request, string $filename): RedirectResponse
    {
        Gate::authorize('manage-backups');

        if (! $this->backupService->isValidFilename($filename) || ! $this->backupService->backupExists($filename)) {
            abort(404);
        }

        $report = $this->backupService->verifyBackup($filename);

        return $this->redirectWithVerificationReport($request, $report, $filename);
    }

    public function verifyUpload(Request $request): RedirectResponse
    {
        Gate::authorize('manage-backups');

        $validated = $request->validate([
            'backup_file' => [
                'required',
                'file',
                'max:40960',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile || strtolower($value->getClientOriginalExtension()) !== 'zip') {
                        $fail('Berkas cadangan harus berekstensi .zip.');
                    }
                },
            ],
            'expected_sha256' => ['nullable', 'string', 'max:200'],
        ], [
            'backup_file.required' => 'Pilih file arsip cadangan (.zip) yang ingin diperiksa.',
            'backup_file.file' => 'Berkas cadangan yang diunggah tidak valid.',
            'backup_file.max' => 'Ukuran file arsip maksimal 40 MB.',
            'expected_sha256.max' => 'Hash SHA-256 pembanding maksimal 200 karakter.',
        ]);

        /** @var UploadedFile $uploaded */
        $uploaded = $request->file('backup_file');
        $originalName = basename((string) $uploaded->getClientOriginalName());
        $realPath = $uploaded->getRealPath();

        try {
            $report = $this->backupService->verifyArchivePath(
                (string) $realPath,
                $originalName,
                $validated['expected_sha256'] ?? null,
            );
        } finally {
            if (is_string($realPath) && is_file($realPath)) {
                @unlink($realPath);
            }
        }

        return $this->redirectWithVerificationReport($request, $report, $originalName);
    }

    public function checksum(Request $request, string $filename): Response
    {
        Gate::authorize('manage-backups');

        if (! $this->backupService->isValidFilename($filename) || ! $this->backupService->backupExists($filename)) {
            abort(404);
        }

        $sha256 = $this->backupService->archiveSha256($filename);
        if ($sha256 === null || $sha256 === '') {
            abort(404);
        }

        ActivityLogger::record(
            action: 'backup.checksum_downloaded',
            description: "Mengunduh checksum SHA-256 arsip cadangan: {$filename}",
            subject: null,
            actor: $request->user(),
            request: $request,
        );

        return response("{$sha256} *{$filename}\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.sha256"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function download(Request $request, string $filename): StreamedResponse
    {
        Gate::authorize('manage-backups');

        if (! $this->backupService->isValidFilename($filename) || ! $this->backupService->backupExists($filename)) {
            abort(404);
        }

        ActivityLogger::record(
            action: 'backup.downloaded',
            description: "Mengunduh arsip cadangan: {$filename}",
            subject: null,
            actor: $request->user(),
            request: $request,
        );

        $disk = Storage::disk($this->backupService->backupDisk());
        $path = $this->backupService->backupDirectory().'/'.$filename;

        return $disk->download($path, $filename, [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, string $filename): RedirectResponse
    {
        Gate::authorize('manage-backups');

        if (! $this->backupService->isValidFilename($filename) || ! $this->backupService->backupExists($filename)) {
            abort(404);
        }

        if (! $this->hasRecentPasswordConfirmation($request)) {
            return $this->redirectForPasswordConfirmation(
                $request,
                route('admin.backups.index'),
                'Konfirmasi kata sandi diperlukan sebelum menghapus arsip cadangan.',
            );
        }

        $this->backupService->deleteBackup($filename);

        ActivityLogger::record(
            action: 'backup.deleted',
            description: "Menghapus arsip cadangan: {$filename}",
            subject: null,
            actor: $request->user(),
            request: $request,
        );

        return redirect()
            ->route('admin.backups.index')
            ->with('success', "Arsip {$filename} berhasil dihapus.");
    }

    public function prune(Request $request): RedirectResponse
    {
        Gate::authorize('manage-backups');

        $pruned = $this->backupService->pruneOldBackups();

        if ($pruned === []) {
            return redirect()
                ->route('admin.backups.index')
                ->with('success', 'Tidak ada arsip lama yang perlu dibersihkan.');
        }

        ActivityLogger::record(
            action: 'backup.pruned',
            description: 'Membersihkan '.count($pruned).' arsip cadangan lama: '.implode(', ', $pruned),
            subject: null,
            actor: $request->user(),
            request: $request,
        );

        return redirect()
            ->route('admin.backups.index')
            ->with('success', 'Berhasil membersihkan '.count($pruned).' arsip lama.');
    }

    public function updateSchedule(Request $request): RedirectResponse
    {
        Gate::authorize('manage-backups');

        $validated = $request->validate([
            'auto_prune' => ['nullable', 'boolean'],
            'db_enabled' => ['nullable', 'boolean'],
            'db_frequency' => ['required', 'string', 'in:'.implode(',', BackupScheduleService::DB_FREQUENCIES)],
            'db_time' => ['required', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'db_day_of_week' => ['required', 'integer', 'between:0,6'],
            'full_enabled' => ['nullable', 'boolean'],
            'full_frequency' => ['required', 'string', 'in:'.implode(',', BackupScheduleService::FULL_FREQUENCIES)],
            'full_time' => ['required', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'full_day_of_week' => ['required', 'integer', 'between:0,6'],
            'full_day_of_month' => ['required', 'integer', 'between:1,28'],
            'verify_enabled' => ['nullable', 'boolean'],
            'verify_time' => ['required', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
        ], [
            'db_frequency.in' => 'Frekuensi cadangan basis data tidak valid.',
            'db_time.regex' => 'Format jam cadangan basis data harus HH:MM (00:00–23:59).',
            'db_day_of_week.between' => 'Hari cadangan basis data harus antara Minggu hingga Sabtu.',
            'full_frequency.in' => 'Frekuensi cadangan lengkap tidak valid.',
            'full_time.regex' => 'Format jam cadangan lengkap harus HH:MM (00:00–23:59).',
            'full_day_of_week.between' => 'Hari cadangan lengkap harus antara Minggu hingga Sabtu.',
            'full_day_of_month.between' => 'Tanggal cadangan bulanan harus antara 1 hingga 28.',
            'verify_time.regex' => 'Format jam verifikasi otomatis harus HH:MM (00:00–23:59).',
        ]);

        $this->backupScheduleService->saveSchedule([
            'auto_prune' => $request->boolean('auto_prune'),
            'db' => [
                'enabled' => $request->boolean('db_enabled'),
                'frequency' => $validated['db_frequency'],
                'time' => $validated['db_time'],
                'day_of_week' => (int) $validated['db_day_of_week'],
            ],
            'full' => [
                'enabled' => $request->boolean('full_enabled'),
                'frequency' => $validated['full_frequency'],
                'time' => $validated['full_time'],
                'day_of_week' => (int) $validated['full_day_of_week'],
                'day_of_month' => (int) $validated['full_day_of_month'],
            ],
            'verify' => [
                'enabled' => $request->boolean('verify_enabled'),
                'time' => $validated['verify_time'],
            ],
        ], $request->user());

        $updatedView = $this->backupScheduleService->getScheduleViewData();
        ActivityLogger::record(
            action: 'backup.schedule_updated',
            description: "Memperbarui jadwal backup otomatis — Basis Data: {$updatedView['db']['summary']}; Lengkap: {$updatedView['full']['summary']}; Verifikasi: {$updatedView['verify']['summary']}.",
            subject: null,
            actor: $request->user(),
            request: $request,
        );

        return redirect()
            ->route('admin.backups.index')
            ->with('success', 'Pengaturan jadwal backup otomatis berhasil disimpan.');
    }

    public function resetSchedule(Request $request): RedirectResponse
    {
        Gate::authorize('manage-backups');

        $this->backupScheduleService->resetSchedule();

        ActivityLogger::record(
            action: 'backup.schedule_reset',
            description: 'Mengembalikan pengaturan jadwal backup otomatis ke nilai bawaan.',
            subject: null,
            actor: $request->user(),
            request: $request,
        );

        return redirect()
            ->route('admin.backups.index')
            ->with('success', 'Jadwal backup otomatis dikembalikan ke pengaturan bawaan.');
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function redirectWithVerificationReport(Request $request, array $report, string $filename): RedirectResponse
    {
        if ($report['valid']) {
            ActivityLogger::record(
                action: 'backup.verified',
                description: "Memeriksa keaslian dan keutuhan arsip {$filename}: valid ({$report['checked_files']} berkas).",
                subject: null,
                actor: $request->user(),
                request: $request,
            );

            return redirect()
                ->route('admin.backups.index')
                ->with('success', "Arsip {$filename} asli, utuh, dan siap digunakan.")
                ->with('verification_report', $report);
        }

        $errorSummary = implode(' ', $report['errors']);
        ActivityLogger::record(
            action: 'backup.verify_failed',
            description: "Pemeriksaan arsip {$filename} gagal: {$errorSummary}",
            subject: null,
            actor: $request->user(),
            request: $request,
        );

        return redirect()
            ->route('admin.backups.index')
            ->with('error', "Pemeriksaan arsip {$filename} gagal: {$errorSummary}")
            ->with('verification_report', $report);
    }
}
