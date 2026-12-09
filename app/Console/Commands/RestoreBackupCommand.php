<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\BackupAlertService;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

class RestoreBackupCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'app:backup-restore
                            {filename : Nama file arsip backup (.zip) yang akan dipulihkan}
                            {--connection= : Nama koneksi database tujuan (default: koneksi aktif aplikasi)}
                            {--restore-covers : Pulihkan juga berkas sampul buku pada storage/app/public/covers}
                            {--force : Wajib disertakan untuk mengeksekusi penimpaan data pada koneksi tujuan}';

    /**
     * @var string
     */
    protected $description = 'Pulihkan basis data dan sampul buku dari arsip backup terverifikasi';

    public function handle(BackupService $backupService, BackupAlertService $alertService): int
    {
        $filename = trim((string) $this->argument('filename'));
        $connOpt = $this->option('connection');
        $targetConnection = is_string($connOpt) && trim($connOpt) !== ''
            ? trim($connOpt)
            : (string) config('database.default');
        $restoreCovers = (bool) $this->option('restore-covers');

        if (! (bool) $this->option('force')) {
            $this->error("Operasi ini akan menimpa tabel pada koneksi [{$targetConnection}]. Jalankan ulang dengan --force untuk melanjutkan.");

            return self::FAILURE;
        }

        try {
            $result = $backupService->restoreBackup($filename, $targetConnection, $restoreCovers);

            try {
                ActivityLogger::record(
                    action: 'backup.restored',
                    description: "Memulihkan basis data pada koneksi {$targetConnection} dari arsip {$result['filename']} ({$result['tables_restored']} tabel, {$result['total_records_restored']} baris, {$result['covers_restored']} sampul, {$result['duration_seconds']}s).",
                );
            } catch (Throwable) {
                // Abaikan bila tabel audit belum sinkron selama recovery
            }

            $this->info("Pemulihan dari [{$result['filename']}] ke [{$targetConnection}] berhasil ({$result['tables_restored']} tabel, {$result['total_records_restored']} baris dalam {$result['duration_seconds']} detik).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $alertService->notifyFailure('backup.restore', $e->getMessage(), [
                'filename' => $filename,
                'connection' => $targetConnection,
            ]);
            $this->error('Pemulihan backup gagal: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
