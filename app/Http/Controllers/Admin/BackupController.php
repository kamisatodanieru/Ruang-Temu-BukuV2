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
            'health' => $this->backupService->getHealthSummary($backups),
            'allowUiDelete' => (bool) config('library.backup.allow_ui_delete', true),
            'scheduleData' => $this->backupScheduleService->getScheduleViewData(),
            'daysOfWeek' => BackupScheduleService::DAYS_OF_WEEK,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-backups');

        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:full,diff,db'],
        ]);
        $type = (string) ($validated['type'] ?? 'full');

        try {
            $result = $this->backupService->createBackup($type, $request->user());
            $pruned = $this->backupService->pruneOldBackups();

            $encLabel = $result['encrypted'] ? 'Terenkripsi' : 'Standar';
            $offsiteSuffix = $result['offsite_replicated'] ? " + Offsite ({$result['offsite_disk']})" : '';
            ActivityLogger::record(
                action: 'backup.created',
                description: "Membuat cadangan {$result['filename']} (Tipe: {$result['backup_type']}, {$encLabel}{$offsiteSuffix}).",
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

        if (! (bool) config('library.backup.allow_ui_delete', true)) {
            abort(403, 'Penghapusan arsip backup melalui antarmuka web dinonaktifkan oleh kebijakan keamanan.');
        }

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

    public function testRestore(Request $request, string $filename): RedirectResponse
    {
        Gate::authorize('manage-backups');

        if (! $this->backupService->isValidFilename($filename) || ! $this->backupService->backupExists($filename)) {
            abort(404);
        }

        try {
            $report = $this->backupService->testRestore($filename);

            if ($report['valid']) {
                ActivityLogger::record(
                    action: 'backup.restore_tested',
                    description: "Uji restore terisolasi berhasil pada {$filename} ({$report['tables_verified']} tabel, {$report['total_records_verified']} baris, {$report['duration_seconds']}s).",
                    subject: null,
                    actor: $request->user(),
                    request: $request,
                );

                return redirect()
                    ->route('admin.backups.index')
                    ->with('success', "Uji restore arsip {$filename} berhasil ({$report['tables_verified']} tabel, {$report['total_records_verified']} baris dalam {$report['duration_seconds']} detik).")
                    ->with('restore_test_report', $report);
            }

            $errorSummary = implode(' ', $report['errors']);
            ActivityLogger::record(
                action: 'backup.restore_test_failed',
                description: "Uji restore gagal pada {$filename}: {$errorSummary}",
                subject: null,
                actor: $request->user(),
                request: $request,
            );

            return redirect()
                ->route('admin.backups.index')
                ->with('error', "Uji restore arsip {$filename} gagal: {$errorSummary}")
                ->with('restore_test_report', $report);
        } catch (Throwable $e) {
            Log::error('Uji restore arsip cadangan gagal dijalankan.', [
                'filename' => $filename,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'user_id' => $request->user()?->id,
            ]);

            ActivityLogger::record(
                action: 'backup.restore_test_failed',
                description: "Uji restore gagal dijalankan untuk {$filename} ({$e->getMessage()}).",
                subject: null,
                actor: $request->user(),
                request: $request,
            );

            return redirect()
                ->route('admin.backups.index')
                ->with('error', 'Uji restore gagal dijalankan. Periksa konfigurasi database uji restore atau log sistem.');
        }
    }

    public function updateSchedule(Request $request): RedirectResponse
    {
        Gate::authorize('manage-backups');

        $validated = $request->validate([
            'auto_prune' => ['nullable', 'boolean'],
            'backup_strategy' => ['nullable', 'string', 'in:'.implode(',', BackupScheduleService::BACKUP_STRATEGIES)],
            'backup_frequency' => ['required', 'string', 'in:'.implode(',', BackupScheduleService::BACKUP_FREQUENCIES)],
            'backup_time' => ['required', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'backup_day_of_week' => ['required', 'integer', 'between:0,6'],
            'backup_day_of_month' => ['required', 'integer', 'between:1,28'],
            'verify_time' => ['required', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
        ], [
            'backup_strategy.in' => 'Strategi cadangan otomatis tidak valid.',
            'backup_frequency.in' => 'Frekuensi cadangan otomatis tidak valid.',
            'backup_time.regex' => 'Format jam cadangan otomatis harus HH:MM (00:00–23:59).',
            'backup_day_of_week.between' => 'Hari cadangan otomatis harus antara Minggu hingga Sabtu.',
            'backup_day_of_month.between' => 'Tanggal cadangan bulanan harus antara 1 hingga 28.',
            'verify_time.regex' => 'Format jam verifikasi otomatis harus HH:MM (00:00–23:59).',
        ]);

        $currentSchedule = $this->backupScheduleService->getSchedule();
        $strategy = (string) ($validated['backup_strategy'] ?? $currentSchedule['backup']['strategy'] ?? 'full_plus_diff');

        $this->backupScheduleService->saveSchedule([
            'auto_prune' => $request->boolean('auto_prune'),
            'backup' => [
                'enabled' => true,
                'strategy' => $strategy,
                'frequency' => $validated['backup_frequency'],
                'time' => $validated['backup_time'],
                'day_of_week' => (int) $validated['backup_day_of_week'],
                'day_of_month' => (int) $validated['backup_day_of_month'],
            ],
            'verify' => [
                'enabled' => true,
                'time' => $validated['verify_time'],
            ],
        ], $request->user());

        $updatedView = $this->backupScheduleService->getScheduleViewData();
        ActivityLogger::record(
            action: 'backup.schedule_updated',
            description: "Memperbarui jadwal backup otomatis — Cadangan: {$updatedView['backup']['summary']}; Verifikasi: {$updatedView['verify']['summary']}.",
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
