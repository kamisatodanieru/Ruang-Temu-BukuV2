<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\BackupAlertService;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

class VerifyBackupCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:backup-verify
                            {filename? : Nama file backup yang akan diverifikasi (kosongkan untuk memverifikasi backup terbaru)}
                            {--path= : Path ke file .zip backup eksternal di luar folder storage}
                            {--hash= : Hash SHA-256 pembanding untuk dicocokkan (opsional)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verifikasi integritas SHA-256 dan keaslian manifest HMAC arsip backup (NIST SP 800-53 CP-9(1))';

    public function handle(BackupService $backupService, BackupAlertService $alertService): int
    {
        $pathOption = $this->option('path');
        $hashOption = $this->option('hash');
        $expectedHash = is_string($hashOption) && trim($hashOption) !== '' ? trim($hashOption) : null;

        try {
            if (is_string($pathOption) && trim($pathOption) !== '') {
                $rawPath = trim($pathOption);
                $resolvedPath = is_file($rawPath) ? $rawPath : base_path($rawPath);

                if (! is_file($resolvedPath)) {
                    $this->error("File arsip tidak ditemukan pada path: {$rawPath}");

                    return self::FAILURE;
                }

                $targetLabel = basename($resolvedPath);
                $report = $backupService->verifyArchivePath($resolvedPath, $targetLabel, $expectedHash);
            } else {
                $filename = $this->argument('filename');

                if (! is_string($filename) || trim($filename) === '') {
                    $backups = $backupService->listBackups();
                    if ($backups === []) {
                        $this->warn('Belum ada arsip backup untuk diverifikasi.');

                        return self::FAILURE;
                    }
                    $filename = $backups[0]['filename'];
                }

                $targetLabel = $filename;
                $report = $backupService->verifyBackup($filename, $expectedHash);
            }

            $this->line('SHA-256 (.zip): '.($report['archive_sha256'] ?? '-'));
            $this->line('Tanda Tangan HMAC-SHA256: '.($report['signature_valid'] ? 'VALID (Asli sistem ini)' : 'TIDAK VALID'));
            $this->line('Enkripsi: '.($report['encrypted'] ? ($report['encryption_algorithm'] ?: 'AES-256') : 'Standar'));

            if ($report['expected_sha256'] !== null) {
                $this->line('Kecocokan Hash Pembanding: '.($report['sha256_matched'] ? 'COCOK' : 'TIDAK COCOK'));
            }

            if ($report['valid']) {
                $this->recordActivitySafely(
                    action: 'backup.verified',
                    description: "Verifikasi keaslian dan integritas SHA-256 berhasil pada arsip {$targetLabel} ({$report['checked_files']} komponen tervalidasi).",
                );

                $this->info("Integritas & keaslian arsip [{$targetLabel}] VALID ({$report['checked_files']} file terverifikasi SHA-256).");

                return self::SUCCESS;
            }

            $errorSummary = implode(' | ', $report['errors']);
            $this->recordActivitySafely(
                action: 'backup.verify_failed',
                description: "Verifikasi integritas gagal pada arsip {$targetLabel}: {$errorSummary}",
            );

            $alertService->notifyFailure('backup.verify', $errorSummary, ['filename' => $targetLabel]);
            $this->error("Integritas arsip [{$targetLabel}] TIDAK VALID: {$errorSummary}");

            return self::FAILURE;
        } catch (Throwable $e) {
            $alertService->notifyFailure('backup.verify', $e->getMessage());
            $this->error('Gagal memverifikasi backup: '.$e->getMessage());

            return self::FAILURE;
        }
    }

    private function recordActivitySafely(string $action, string $description): void
    {
        try {
            ActivityLogger::record(
                action: $action,
                description: $description,
            );
        } catch (Throwable) {
            $this->warn('Catatan: Pencatatan audit log dilewati karena basis data sedang tidak dapat diakses.');
        }
    }
}
