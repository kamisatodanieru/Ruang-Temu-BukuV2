<?php

namespace App\Console\Commands;

use App\Services\AuditArchiveService;
use App\Services\BackupAlertService;
use Illuminate\Console\Command;
use Throwable;

class ArchiveAuditLogsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'app:audit-archive
                            {--days= : Override batas usia retensi Hot dalam hari (default 90)}
                            {--no-purge : Arsipkan ke Cold storage tanpa menghapus baris dari tabel Hot}';

    /**
     * @var string
     */
    protected $description = 'Arsipkan audit log > 90 hari ke Cold storage terenkripsi AES-256 (PCI DSS 10.5/10.7 & tiering retensi)';

    public function handle(AuditArchiveService $archiveService, BackupAlertService $alertService): int
    {
        $daysOpt = $this->option('days');
        $hotDays = is_numeric($daysOpt) ? (int) $daysOpt : null;
        $purgeHot = ! (bool) $this->option('no-purge');

        try {
            $result = $archiveService->archiveExpiredLogs($hotDays, $purgeHot);

            if ($result['archived_count'] === 0) {
                $this->info('Tidak ada catatan audit log yang melampaui masa retensi Hot.');

                return self::SUCCESS;
            }

            $this->info("Berhasil mengarsipkan {$result['archived_count']} catatan audit ke {$result['filename']} (disk: {$result['disk']}, purged: {$result['purged_count']}).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $alertService->notifyFailure('audit.archive', $e->getMessage());
            $this->error('Gagal mengarsipkan audit log: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
