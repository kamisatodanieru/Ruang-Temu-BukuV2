<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class AuditArchiveService
{
    public function __construct(
        private readonly BackupService $backupService,
    ) {}

    public function archiveDisk(): string
    {
        return (string) config('library.audit.archive_disk', 'audit_archive');
    }

    public function archiveDirectory(): string
    {
        return trim((string) config('library.audit.archive_directory', 'audit-logs'), '/');
    }

    /**
     * Arsipkan catatan activity_logs yang melampaui retensi Hot (default 90 hari)
     * ke penyimpanan Cold terenkripsi AES-256 + tanda tangan HMAC-SHA256.
     *
     * @return array{
     *     archived_count: int,
     *     purged_count: int,
     *     filename: string|null,
     *     archive_sha256: string|null,
     *     disk: string,
     *     encrypted: bool
     * }
     */
    public function archiveExpiredLogs(?int $hotDays = null, bool $purgeHot = true): array
    {
        $hotRetentionDays = max(1, $hotDays ?? (int) config('library.audit.hot_retention_days', 90));
        $coldRetentionDays = max(365, (int) config('library.audit.cold_retention_days', 365));
        $cutoff = now()->subDays($hotRetentionDays);
        $diskName = $this->archiveDisk();

        $password = $this->backupService->archivePassword();
        $requireEncryption = (bool) config('library.backup.require_encryption', app()->environment('production'));
        if ($requireEncryption && $password === '') {
            throw new RuntimeException('Kata sandi enkripsi arsip (BACKUP_ARCHIVE_PASSWORD) wajib diatur untuk arsip audit log.');
        }
        $isEncrypted = $password !== '';

        $conn = $this->archiverDbConnection();
        $tempNdjsonPath = $this->backupService->createTempFilePath('rtb_audit_ndjson_');
        $tempZipPath = $this->backupService->createTempFilePath('rtb_audit_zip_');

        try {
            $handle = fopen($tempNdjsonPath, 'wb');
            if ($handle === false) {
                throw new RuntimeException('Gagal membuka berkas NDJSON sementara untuk arsip audit.');
            }

            $count = 0;
            $minId = null;
            $maxId = null;
            $periodFrom = null;
            $periodTo = null;
            /** @var list<int> $archivedIds */
            $archivedIds = [];

            try {
                foreach ($conn->table('activity_logs')
                    ->where('created_at', '<', $cutoff)
                    ->orderBy('id')
                    ->cursor() as $row) {
                    $rowArray = (array) $row;
                    $rowId = (int) ($rowArray['id'] ?? 0);
                    $createdAt = isset($rowArray['created_at']) ? (string) $rowArray['created_at'] : null;

                    if ($minId === null || $rowId < $minId) {
                        $minId = $rowId;
                    }
                    if ($maxId === null || $rowId > $maxId) {
                        $maxId = $rowId;
                    }
                    if ($periodFrom === null && $createdAt !== null) {
                        $periodFrom = $createdAt;
                    }
                    if ($createdAt !== null) {
                        $periodTo = $createdAt;
                    }

                    $archivedIds[] = $rowId;
                    $jsonLine = (string) json_encode($rowArray, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    fwrite($handle, $jsonLine."\n");
                    $count++;
                }
            } finally {
                fclose($handle);
            }

            if ($count === 0) {
                return [
                    'archived_count' => 0,
                    'purged_count' => 0,
                    'filename' => null,
                    'archive_sha256' => null,
                    'disk' => $diskName,
                    'encrypted' => $isEncrypted,
                ];
            }

            $ndjsonSha256 = hash_file('sha256', $tempNdjsonPath);
            if ($ndjsonSha256 === false) {
                throw new RuntimeException('Gagal menghitung checksum SHA-256 berkas audit NDJSON.');
            }

            $filename = 'audit-archive-'.now()->format('Ymd-His').'-'.strtolower(Str::random(6)).'.zip';

            $manifest = [
                'app_name' => (string) config('app.name', 'Ruang Temu Buku'),
                'archive_version' => '1.0',
                'filename' => $filename,
                'created_at' => now()->toIso8601String(),
                'hot_retention_days' => $hotRetentionDays,
                'cold_retention_days' => $coldRetentionDays,
                'record_count' => $count,
                'period_from' => $periodFrom,
                'period_to' => $periodTo,
                'id_range' => [$minId, $maxId],
                'encrypted' => $isEncrypted,
                'encryption_algorithm' => $isEncrypted ? 'AES-256' : 'none',
                'signing_key_scope' => $this->backupService->isDedicatedSigningKeyConfigured() ? 'dedicated' : 'app_key',
                'files_checksum' => [
                    'audit-logs.ndjson' => $ndjsonSha256,
                ],
            ];
            $manifest['manifest_signature'] = $this->signManifest($manifest);

            $zip = new ZipArchive;
            if ($zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Gagal menginisialisasi arsip ZIP untuk audit log.');
            }

            if ($isEncrypted) {
                $zip->setPassword($password);
            }

            $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            if ($isEncrypted) {
                $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256);
            }

            $zip->addFile($tempNdjsonPath, 'audit-logs.ndjson');
            if ($isEncrypted) {
                $zip->setEncryptionName('audit-logs.ndjson', ZipArchive::EM_AES_256);
            }

            $zip->close();

            $archiveSha256 = hash_file('sha256', $tempZipPath);
            if ($archiveSha256 === false) {
                throw new RuntimeException('Gagal menghitung SHA-256 arsip audit.');
            }

            $disk = Storage::disk($diskName);
            $storagePath = $this->archiveDirectory().'/'.$filename;

            $stream = fopen($tempZipPath, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Gagal membuka stream arsip audit.');
            }

            try {
                $uploaded = $disk->put($storagePath, $stream);
            } finally {
                fclose($stream);
            }

            if (! $uploaded || ! $disk->exists($storagePath)) {
                throw new RuntimeException("Gagal mengunggah arsip audit {$filename} ke disk {$diskName}.");
            }

            $storedRaw = $disk->get($storagePath);
            $storedSha256 = is_string($storedRaw) && $storedRaw !== '' ? hash('sha256', $storedRaw) : '';
            if ($storedSha256 === '' || ! hash_equals($archiveSha256, $storedSha256)) {
                throw new RuntimeException("Verifikasi SHA-256 arsip audit {$filename} di penyimpanan Cold gagal.");
            }

            $disk->put($storagePath.'.sha256', "{$archiveSha256} *{$filename}\n");

            $purgedCount = 0;
            if ($purgeHot) {
                foreach (array_chunk($archivedIds, 500) as $chunk) {
                    $purgedCount += $conn->table('activity_logs')->whereIn('id', $chunk)->delete();
                }
            }

            ActivityLogger::record(
                action: 'audit.archived',
                description: "Mengarsipkan {$count} catatan audit (> {$hotRetentionDays} hari) ke {$filename} pada disk {$diskName}".($purgeHot ? " dan membersihkan {$purgedCount} baris dari tabel Hot." : ' (mode tanpa hapus).'),
            );

            return [
                'archived_count' => $count,
                'purged_count' => $purgedCount,
                'filename' => $filename,
                'archive_sha256' => $archiveSha256,
                'disk' => $diskName,
                'encrypted' => $isEncrypted,
            ];
        } finally {
            if (is_file($tempNdjsonPath)) {
                @unlink($tempNdjsonPath);
            }
            if (is_file($tempZipPath)) {
                @unlink($tempZipPath);
            }
        }
    }

    /**
     * Daftar arsip audit log Cold yang tersimpan.
     *
     * @return list<array{filename: string, size_bytes: int, size_formatted: string, created_at: Carbon, sha256: string}>
     */
    public function listArchives(): array
    {
        try {
            $disk = Storage::disk($this->archiveDisk());
            $dir = $this->archiveDirectory();
            if (! $disk->exists($dir)) {
                return [];
            }

            $items = [];
            foreach ($disk->files($dir) as $filePath) {
                $filename = basename($filePath);
                if (preg_match('/^audit-archive-\d{8}-\d{6}-[a-z0-9]{6}\.zip$/', $filename) !== 1) {
                    continue;
                }

                $sizeBytes = (int) $disk->size($filePath);
                $createdAt = Carbon::createFromTimestamp($disk->lastModified($filePath));
                $sidecar = $disk->exists($filePath.'.sha256') ? trim((string) $disk->get($filePath.'.sha256')) : '';
                $sha256 = '';
                if (preg_match('/^([a-f0-9]{64})/i', $sidecar, $m) === 1) {
                    $sha256 = strtolower($m[1]);
                }

                $items[] = [
                    'filename' => $filename,
                    'size_bytes' => $sizeBytes,
                    'size_formatted' => $this->backupService->formatBytes($sizeBytes),
                    'created_at' => $createdAt,
                    'sha256' => $sha256,
                ];
            }

            usort($items, fn (array $a, array $b): int => strcmp($b['filename'], $a['filename']));

            return $items;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return array{
     *     hot_retention_days: int,
     *     cold_retention_days: int,
     *     archive_disk: string,
     *     siem_enabled: bool,
     *     archives_count: int,
     *     latest_archive: array{filename: string, size_bytes: int, size_formatted: string, created_at: Carbon, sha256: string}|null
     * }
     */
    public function getRetentionPolicy(): array
    {
        $archives = $this->listArchives();

        return [
            'hot_retention_days' => max(1, (int) config('library.audit.hot_retention_days', 90)),
            'cold_retention_days' => max(365, (int) config('library.audit.cold_retention_days', 365)),
            'archive_disk' => $this->archiveDisk(),
            'siem_enabled' => (bool) config('library.audit.siem_enabled', false),
            'archives_count' => count($archives),
            'latest_archive' => $archives[0] ?? null,
        ];
    }

    private function archiverDbConnection(): Connection
    {
        $connName = trim((string) config('library.audit.archiver_db_connection', ''));

        return $connName !== '' ? DB::connection($connName) : DB::connection();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signManifest(array $payload): string
    {
        ksort($payload);
        $canonical = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);

        return hash_hmac('sha256', $canonical, $this->backupService->signingKey());
    }
}
