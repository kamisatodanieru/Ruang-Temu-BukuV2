<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\BackupAlertService;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

class TestBackupRestoreCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'app:backup-restore-test
                            {filename? : Nama arsip backup yang akan diuji restore (kosongkan untuk arsip terbaru)}';

    /**
     * @var string
     */
    protected $description = 'Uji pemulihan aktual arsip backup ke basis data terisolasi untuk memastikan RTO dan keutuhan data (NIST CP-9(1))';

    public function handle(BackupService $backupService, BackupAlertService $alertService): int
    {
        $filenameArg = $this->argument('filename');
        $filename = is_string($filenameArg) && trim($filenameArg) !== '' ? trim($filenameArg) : null;

        try {
            $report = $backupService->testRestore($filename);

            if ($report['valid']) {
                $rtoStatus = $report['within_rto'] ? 'memenuhi RTO' : 'MELEBIHI RTO';
                $this->recordSafely(
                    'backup.restore_tested',
                    "Uji restore terisolasi berhasil pada {$report['filename']} ({$report['tables_verified']} tabel, {$report['total_records_verified']} baris, {$report['duration_seconds']}s — {$rtoStatus}).",
                );

                $this->info("Uji restore [{$report['filename']}] VALID ({$report['tables_verified']} tabel, {$report['total_records_verified']} baris dalam {$report['duration_seconds']} detik).");

                return self::SUCCESS;
            }

            $errorSummary = implode(' | ', $report['errors']);
            $this->recordSafely(
                'backup.restore_test_failed',
                "Uji restore gagal pada {$report['filename']}: {$errorSummary}",
            );
            $alertService->notifyFailure('backup.restore_test', $errorSummary, ['filename' => $report['filename']]);

            $this->error("Uji restore [{$report['filename']}] GAGAL: {$errorSummary}");

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->recordSafely(
                'backup.restore_test_failed',
                'Uji restore gagal dijalankan: '.$e->getMessage(),
            );
            $alertService->notifyFailure('backup.restore_test', $e->getMessage());
            $this->error('Gagal menjalankan uji restore: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function recordSafely(string $action, string $description): void
    {
        try {
            ActivityLogger::record(action: $action, description: $description);
        } catch (Throwable) {
            $this->warn('Catatan: Pencatatan audit log dilewati karena basis data sedang tidak dapat diakses.');
        }
    }
}
