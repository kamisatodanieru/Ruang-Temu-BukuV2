<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\BackupAlertService;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

class RunBackupCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:backup
                            {--type=full : Tipe backup yang dibuat (full, diff, atau db)}
                            {--prune : Terapkan rotasi retensi backup lama setelah backup berhasil}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Buat arsip backup sistem Ruang Temu Buku sesuai standar ISO/IEC 27001 A.8.13 & NIST CP-9';

    public function handle(BackupService $backupService, BackupAlertService $alertService): int
    {
        $type = strtolower((string) $this->option('type'));
        if (! in_array($type, ['full', 'diff', 'db'], true)) {
            $this->error('Tipe backup tidak valid. Gunakan --type=full, --type=diff, atau --type=db.');

            return self::FAILURE;
        }

        try {
            $result = $backupService->createBackup($type);

            $encLabel = $result['encrypted'] ? 'Terenkripsi AES-256' : 'Standar';
            $offsiteLabel = $result['offsite_replicated'] ? ", Offsite: {$result['offsite_disk']}" : '';
            $fallbackLabel = $result['fallback_from_diff'] ? ' (fallback dari diff karena belum ada baseline full)' : '';

            ActivityLogger::record(
                action: 'backup.created',
                description: "Backup terjadwal/CLI berhasil dibuat: {$result['filename']} (Tipe: {$result['backup_type']}, {$encLabel}, {$result['total_records']} baris data, {$result['cover_files_count']} sampul{$offsiteLabel}){$fallbackLabel}.",
            );

            $this->info("Backup berhasil dibuat: {$result['filename']}");

            if ((bool) $this->option('prune')) {
                $pruned = $backupService->pruneOldBackups();
                if ($pruned !== []) {
                    ActivityLogger::record(
                        action: 'backup.pruned',
                        description: 'Rotasi retensi backup menghapus '.count($pruned).' arsip lama: '.implode(', ', $pruned),
                    );
                    $this->info('Retensi backup membersihkan '.count($pruned).' arsip lama.');
                }
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            try {
                ActivityLogger::record(
                    action: 'backup.failed',
                    description: "Pembuatan backup (tipe: {$type}) gagal: {$e->getMessage()}",
                );
            } catch (Throwable) {
                // Abaikan jika DB tidak tersedia
            }

            $alertService->notifyFailure('backup.create', $e->getMessage(), ['type' => $type]);
            $this->error('Gagal membuat backup: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
