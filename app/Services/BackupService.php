<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

class BackupService
{
    private const SQL_HEADER_MARKER = '-- RUANG TEMU BUKU SQL BACKUP DUMP';

    private const SQL_FOOTER_MARKER = '-- END OF RUANG TEMU BUKU BACKUP DUMP';

    private const RESTORE_STATUS_FILENAME = 'backup_restore_status.json';

    private const MAX_ARCHIVE_ENTRIES = 5000;

    private const MAX_MANIFEST_UNCOMPRESSED_BYTES = 2 * 1024 * 1024;

    private const MAX_ENTRY_UNCOMPRESSED_BYTES = 100 * 1024 * 1024;

    private const MAX_TOTAL_UNCOMPRESSED_BYTES = 250 * 1024 * 1024;

    private const MAX_SUSPICIOUS_RATIO_MIN_BYTES = 10 * 1024 * 1024;

    private const MAX_COMPRESSION_RATIO = 200;

    private bool $backupLockHeld = false;

    /**
     * Validasi ketat nama file backup untuk mencegah Path Traversal.
     */
    public function isValidFilename(string $filename): bool
    {
        if (basename($filename) !== $filename) {
            return false;
        }

        return preg_match('/^backup-rtb-\d{8}-\d{6}-[a-z0-9]{6}-(full|diff|db)\.zip$/', $filename) === 1;
    }

    /**
     * Buat arsip backup baru (.zip) sesuai standar ISO/IEC 27001 A.8.13 & NIST SP 800-53 CP-9.
     * Mendukung tipe "full" (SQL + seluruh sampul), "diff" (SQL + delta sampul sejak full terakhir), dan "db".
     *
     * @return array{
     *     filename: string,
     *     path: string,
     *     size_bytes: int,
     *     archive_sha256: string,
     *     backup_type: string,
     *     encrypted: bool,
     *     total_records: int,
     *     cover_files_count: int,
     *     offsite_replicated: bool,
     *     offsite_disk: string|null,
     *     base_backup: string|null,
     *     fallback_from_diff: bool,
     *     manifest: array<string, mixed>
     * }
     */
    public function createBackup(string $type = 'full', ?User $actor = null): array
    {
        return $this->runWithBackupLock(function () use ($type, $actor): array {
            $normalizedType = strtolower(trim($type));
            if (! in_array($normalizedType, ['full', 'diff', 'db'], true)) {
                throw new InvalidArgumentException('Tipe backup tidak valid. Gunakan "full", "diff", atau "db".');
            }

            $password = $this->archivePassword();
            $requireEncryption = (bool) config('library.backup.require_encryption', app()->environment('production'));
            if ($requireEncryption && $password === '') {
                throw new RuntimeException('Kata sandi enkripsi cadangan (BACKUP_ARCHIVE_PASSWORD) wajib diatur.');
            }
            $isEncrypted = $password !== '';

            $fallbackFromDiff = false;
            $baseReference = null;
            if ($normalizedType === 'diff') {
                $baseReference = $this->findLatestFullBackupReference();
                if ($baseReference === null) {
                    $normalizedType = 'full';
                    $fallbackFromDiff = true;
                }
            }

            $timestamp = now()->format('Ymd-His');
            $uniqueSuffix = strtolower(Str::random(6));
            $filename = "backup-rtb-{$timestamp}-{$uniqueSuffix}-{$normalizedType}.zip";

            $tempSqlPath = $this->createTempFilePath('rtb_sql_');
            $tempZipPath = $this->createTempFilePath('rtb_backup_');

            try {
                $dump = $this->writeDatabaseDumpToFile($tempSqlPath);
                $sqlHash = hash_file('sha256', $tempSqlPath);
                if ($sqlHash === false) {
                    throw new RuntimeException('Gagal menghitung checksum berkas basis data sementara.');
                }

                $filesChecksum = [
                    'database.sql' => $sqlHash,
                ];

                /** @var list<array{entry: string, path: string|null, bytes: string|null}> $coverSources */
                $coverSources = [];
                /** @var list<string> $deletedCovers */
                $deletedCovers = [];

                $baseCoverChecksums = [];
                if ($normalizedType === 'diff' && $baseReference !== null) {
                    foreach ((array) ($baseReference['manifest']['files_checksum'] ?? []) as $entry => $hash) {
                        $entryStr = (string) $entry;
                        if (str_starts_with($entryStr, 'covers/')) {
                            $baseCoverChecksums[$entryStr] = (string) $hash;
                        }
                    }
                }

                $currentCoverEntries = [];
                $publicDisk = Storage::disk('public');
                if (in_array($normalizedType, ['full', 'diff'], true) && $publicDisk->exists('covers')) {
                    $coverFiles = $publicDisk->files('covers');
                    foreach ($coverFiles as $coverFile) {
                        $safeBase = basename($coverFile);
                        if ($safeBase === '' || str_starts_with($safeBase, '.')) {
                            continue;
                        }

                        $entryName = 'covers/'.$safeBase;
                        $currentCoverEntries[$entryName] = true;
                        $localCoverPath = $this->resolveLocalDiskPath($publicDisk, $coverFile);

                        if ($localCoverPath !== null) {
                            $fileHash = hash_file('sha256', $localCoverPath);
                            if ($fileHash === false) {
                                continue;
                            }

                            if ($normalizedType === 'diff'
                                && isset($baseCoverChecksums[$entryName])
                                && hash_equals($baseCoverChecksums[$entryName], $fileHash)) {
                                continue;
                            }

                            $coverSources[] = [
                                'entry' => $entryName,
                                'path' => $localCoverPath,
                                'bytes' => null,
                            ];
                            $filesChecksum[$entryName] = $fileHash;
                        } else {
                            $content = $publicDisk->get($coverFile);
                            if ($content === null) {
                                continue;
                            }

                            $fileHash = hash('sha256', $content);
                            if ($normalizedType === 'diff'
                                && isset($baseCoverChecksums[$entryName])
                                && hash_equals($baseCoverChecksums[$entryName], $fileHash)) {
                                continue;
                            }

                            $coverSources[] = [
                                'entry' => $entryName,
                                'path' => null,
                                'bytes' => $content,
                            ];
                            $filesChecksum[$entryName] = $fileHash;
                        }
                    }
                }

                if ($normalizedType === 'diff') {
                    foreach (array_keys($baseCoverChecksums) as $baseEntry) {
                        if (! isset($currentCoverEntries[$baseEntry])) {
                            $deletedCovers[] = $baseEntry;
                        }
                    }
                }

                $manifestPayload = [
                    'app_name' => (string) config('app.name', 'Ruang Temu Buku'),
                    'backup_version' => '2.0',
                    'filename' => $filename,
                    'created_at' => now()->toIso8601String(),
                    'created_by' => $actor?->email ?? 'system-scheduler',
                    'backup_type' => $normalizedType,
                    'signing_key_scope' => $this->isDedicatedSigningKeyConfigured() ? 'dedicated' : 'app_key',
                    'standards_compliance' => [
                        'ISO/IEC 27001:2022 A.8.13',
                        'NIST SP 800-53 Rev. 5 CP-9, CP-9(1), CP-9(8)',
                        'NIST CSF 2.0 PR.DS-11',
                        'CIS Controls v8 Control 11',
                    ],
                    'policy' => [
                        'rpo_hours' => (int) config('library.backup.rpo_hours', 24),
                        'rto_hours' => (int) config('library.backup.rto_hours', 4),
                        'retention_days' => (int) config('library.backup.retention_days', 30),
                        'max_backups' => (int) config('library.backup.max_backups', 10),
                    ],
                    'encrypted' => $isEncrypted,
                    'encryption_algorithm' => $isEncrypted ? 'AES-256' : 'none',
                    'database_driver' => $dump['driver'],
                    'table_counts' => $dump['table_counts'],
                    'total_records' => $dump['total_records'],
                    'cover_files_count' => count($coverSources),
                    'files_checksum' => $filesChecksum,
                ];

                if ($normalizedType === 'diff' && $baseReference !== null) {
                    $manifestPayload['base_backup'] = $baseReference['filename'];
                    $manifestPayload['base_backup_sha256'] = $baseReference['sha256'];
                    $manifestPayload['deleted_covers'] = $deletedCovers;
                }

                $manifestPayload['manifest_signature'] = $this->signManifest($manifestPayload);

                $zip = new ZipArchive;
                $openResult = $zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
                if ($openResult !== true) {
                    throw new RuntimeException('Gagal menginisialisasi arsip ZIP untuk backup.');
                }

                if ($isEncrypted) {
                    $zip->setPassword($password);
                }

                $manifestJson = (string) json_encode($manifestPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $zip->addFromString('manifest.json', $manifestJson);
                if ($isEncrypted) {
                    $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256);
                }

                $zip->addFile($tempSqlPath, 'database.sql');
                if ($isEncrypted) {
                    $zip->setEncryptionName('database.sql', ZipArchive::EM_AES_256);
                }

                foreach ($coverSources as $source) {
                    if ($source['path'] !== null) {
                        $zip->addFile($source['path'], $source['entry']);
                    } elseif ($source['bytes'] !== null) {
                        $zip->addFromString($source['entry'], $source['bytes']);
                    }

                    if ($isEncrypted) {
                        $zip->setEncryptionName($source['entry'], ZipArchive::EM_AES_256);
                    }
                }

                $zip->close();

                $sizeBytes = (int) (filesize($tempZipPath) ?: 0);
                if ($sizeBytes <= 0) {
                    throw new RuntimeException('Gagal membentuk berkas arsip cadangan sementara.');
                }

                $archiveSha256 = hash_file('sha256', $tempZipPath);
                if ($archiveSha256 === false) {
                    throw new RuntimeException('Gagal menghitung hash SHA-256 arsip cadangan.');
                }

                $storagePath = $this->backupDirectory().'/'.$filename;
                $backupDisk = Storage::disk($this->backupDisk());
                $readStream = fopen($tempZipPath, 'rb');
                if ($readStream === false) {
                    throw new RuntimeException('Gagal membuka stream arsip backup sementara.');
                }

                try {
                    $backupDisk->put($storagePath, $readStream);
                } finally {
                    fclose($readStream);
                }

                $offsiteReplicated = false;
                $offsiteDiskName = null;
                if ($this->isOffsiteConfigured() && $this->offsiteDisk() !== $this->backupDisk()) {
                    $this->replicateToOffsite($tempZipPath, $filename, $archiveSha256, $sizeBytes);
                    $offsiteReplicated = true;
                    $offsiteDiskName = $this->offsiteDisk();
                }

                return [
                    'filename' => $filename,
                    'path' => $storagePath,
                    'size_bytes' => $sizeBytes,
                    'archive_sha256' => $archiveSha256,
                    'backup_type' => $normalizedType,
                    'encrypted' => $isEncrypted,
                    'total_records' => $dump['total_records'],
                    'cover_files_count' => count($coverSources),
                    'offsite_replicated' => $offsiteReplicated,
                    'offsite_disk' => $offsiteDiskName,
                    'base_backup' => $manifestPayload['base_backup'] ?? null,
                    'fallback_from_diff' => $fallbackFromDiff,
                    'manifest' => $manifestPayload,
                ];
            } finally {
                if (is_file($tempSqlPath)) {
                    @unlink($tempSqlPath);
                }
                if (is_file($tempZipPath)) {
                    @unlink($tempZipPath);
                }
            }
        });
    }

    /**
     * Hitung hash SHA-256 berkas arsip (.zip) utuh di penyimpanan cadangan.
     */
    public function archiveSha256(string $filename): ?string
    {
        if (! $this->isValidFilename($filename)) {
            return null;
        }

        $disk = Storage::disk($this->backupDisk());
        $storagePath = $this->backupDirectory().'/'.$filename;

        if (! $disk->exists($storagePath)) {
            return null;
        }

        $localZipPath = $this->resolveLocalDiskPath($disk, $storagePath);
        if ($localZipPath !== null) {
            $hash = hash_file('sha256', $localZipPath);

            return $hash !== false ? $hash : null;
        }

        $raw = $disk->get($storagePath);
        if ($raw === null || $raw === '') {
            return null;
        }

        return hash('sha256', $raw);
    }

    /**
     * Verifikasi keandalan arsip dan integritas SHA-256 sesuai NIST SP 800-53 CP-9(1) & CIS 11.5.
     *
     * @return array{
     *     valid: bool,
     *     filename: string,
     *     archive_sha256: string|null,
     *     expected_sha256: string|null,
     *     sha256_matched: bool|null,
     *     signature_valid: bool,
     *     checked_files: int,
     *     encrypted: bool,
     *     encryption_algorithm: string,
     *     errors: list<string>,
     *     manifest: array<string, mixed>|null
     * }
     */
    public function verifyBackup(string $filename, ?string $expectedSha256 = null): array
    {
        if (! $this->isValidFilename($filename)) {
            throw new InvalidArgumentException('Format nama file backup tidak valid.');
        }

        $normalizedExpected = $this->normalizeExpectedSha256($expectedSha256);
        $disk = Storage::disk($this->backupDisk());
        $storagePath = $this->backupDirectory().'/'.$filename;

        if (! $disk->exists($storagePath)) {
            return $this->buildVerificationReport(
                valid: false,
                filename: $filename,
                archiveSha256: null,
                expectedSha256: $normalizedExpected,
                sha256Matched: $normalizedExpected !== null ? false : null,
                signatureValid: false,
                checkedFiles: 0,
                encrypted: false,
                encryptionAlgorithm: 'none',
                errors: ['File backup tidak ditemukan pada media penyimpanan.'],
                manifest: null,
            );
        }

        $tempZipPath = null;

        try {
            $localZipPath = $this->resolveLocalDiskPath($disk, $storagePath);
            $zipTargetPath = $localZipPath;

            if ($zipTargetPath === null) {
                $rawZip = $disk->get($storagePath);
                if ($rawZip === null || $rawZip === '') {
                    return $this->buildVerificationReport(
                        valid: false,
                        filename: $filename,
                        archiveSha256: null,
                        expectedSha256: $normalizedExpected,
                        sha256Matched: $normalizedExpected !== null ? false : null,
                        signatureValid: false,
                        checkedFiles: 0,
                        encrypted: false,
                        encryptionAlgorithm: 'none',
                        errors: ['File backup kosong atau tidak dapat dibaca.'],
                        manifest: null,
                    );
                }

                $tempZipPath = $this->createTempFilePath('rtb_verify_');
                file_put_contents($tempZipPath, $rawZip);
                $zipTargetPath = $tempZipPath;
            }

            return $this->verifyArchivePath($zipTargetPath, $filename, $expectedSha256);
        } finally {
            if ($tempZipPath !== null && is_file($tempZipPath)) {
                @unlink($tempZipPath);
            }
        }
    }

    /**
     * Verifikasi 3 lapis atas berkas .zip cadangan pada path lokal (termasuk berkas unggahan eksternal):
     * (1) Outer SHA-256 .zip, (2) Enkripsi AES-256, dan (3) Tanda tangan HMAC-SHA256 + SHA-256 komponen internal.
     *
     * @return array{
     *     valid: bool,
     *     filename: string,
     *     archive_sha256: string|null,
     *     expected_sha256: string|null,
     *     sha256_matched: bool|null,
     *     signature_valid: bool,
     *     checked_files: int,
     *     encrypted: bool,
     *     encryption_algorithm: string,
     *     errors: list<string>,
     *     manifest: array<string, mixed>|null
     * }
     */
    public function verifyArchivePath(string $zipFilePath, ?string $displayFilename = null, ?string $expectedSha256 = null): array
    {
        $filename = ($displayFilename !== null && trim($displayFilename) !== '')
            ? basename($displayFilename)
            : basename($zipFilePath);
        $normalizedExpected = $this->normalizeExpectedSha256($expectedSha256);

        if (! is_file($zipFilePath) || (filesize($zipFilePath) ?: 0) <= 0) {
            return $this->buildVerificationReport(
                valid: false,
                filename: $filename,
                archiveSha256: null,
                expectedSha256: $normalizedExpected,
                sha256Matched: $normalizedExpected !== null ? false : null,
                signatureValid: false,
                checkedFiles: 0,
                encrypted: false,
                encryptionAlgorithm: 'none',
                errors: ['File backup kosong atau tidak dapat dibaca.'],
                manifest: null,
            );
        }

        // Lapis 1: Hitung SHA-256 berkas .zip utuh & bandingkan dengan hash pembanding bila disediakan
        $computedZipHash = hash_file('sha256', $zipFilePath);
        $archiveSha256 = $computedZipHash !== false ? $computedZipHash : null;
        $sha256Matched = null;
        $errors = [];

        if ($normalizedExpected !== null) {
            if (preg_match('/^[a-f0-9]{64}$/', $normalizedExpected) !== 1) {
                $sha256Matched = false;
                $errors[] = 'Format hash SHA-256 pembanding tidak valid (wajib 64 karakter heksadesimal).';
            } else {
                $sha256Matched = $archiveSha256 !== null && hash_equals($normalizedExpected, $archiveSha256);
                if (! $sha256Matched) {
                    $errors[] = 'Hash SHA-256 file arsip (.zip) tidak cocok dengan hash pembanding.';
                }
            }
        }

        $checkedFiles = 0;
        $isEncrypted = false;
        $encryptionAlgorithm = 'none';
        $signatureValid = false;
        $manifest = null;

        // Lapis 2: Buka arsip ZIP dan validasi enkripsi AES-256
        $zip = new ZipArchive;
        if ($zip->open($zipFilePath, ZipArchive::RDONLY) !== true) {
            $errors[] = 'Arsip ZIP rusak dan tidak dapat dibuka.';

            return $this->buildVerificationReport(
                valid: false,
                filename: $filename,
                archiveSha256: $archiveSha256,
                expectedSha256: $normalizedExpected,
                sha256Matched: $sha256Matched,
                signatureValid: false,
                checkedFiles: 0,
                encrypted: false,
                encryptionAlgorithm: 'none',
                errors: $errors,
                manifest: null,
            );
        }

        try {
            // Pra-pemeriksaan anti-Zip Bomb sebelum membaca atau mengekstrak byte apa pun ke memori
            $bombError = $this->detectZipBombMetadata($zip);
            if ($bombError !== null) {
                $errors[] = $bombError;

                return $this->buildVerificationReport(
                    valid: false,
                    filename: $filename,
                    archiveSha256: $archiveSha256,
                    expectedSha256: $normalizedExpected,
                    sha256Matched: $sha256Matched,
                    signatureValid: false,
                    checkedFiles: 0,
                    encrypted: false,
                    encryptionAlgorithm: 'none',
                    errors: $errors,
                    manifest: null,
                );
            }

            $manifestStat = $zip->statName('manifest.json');
            $manifestEncrypted = is_array($manifestStat)
                && (($manifestStat['encryption_method'] ?? 0) === ZipArchive::EM_AES_256);

            $requireEncryption = (bool) config('library.backup.require_encryption', app()->environment('production'));
            if ($requireEncryption && ! $manifestEncrypted) {
                $errors[] = 'Kebijakan keamanan mewajibkan arsip backup dan manifest.json terenkripsi AES-256.';

                return $this->buildVerificationReport(
                    valid: false,
                    filename: $filename,
                    archiveSha256: $archiveSha256,
                    expectedSha256: $normalizedExpected,
                    sha256Matched: $sha256Matched,
                    signatureValid: false,
                    checkedFiles: 0,
                    encrypted: $manifestEncrypted,
                    encryptionAlgorithm: $manifestEncrypted ? 'AES-256' : 'none',
                    errors: $errors,
                    manifest: null,
                );
            }

            if ($manifestEncrypted) {
                $isEncrypted = true;
                $encryptionAlgorithm = 'AES-256';
                $password = $this->archivePassword();
                if ($password === '') {
                    $errors[] = 'Kata sandi enkripsi arsip belum diatur.';

                    return $this->buildVerificationReport(
                        valid: false,
                        filename: $filename,
                        archiveSha256: $archiveSha256,
                        expectedSha256: $normalizedExpected,
                        sha256Matched: $sha256Matched,
                        signatureValid: false,
                        checkedFiles: 0,
                        encrypted: true,
                        encryptionAlgorithm: 'AES-256',
                        errors: $errors,
                        manifest: null,
                    );
                }
                $zip->setPassword($password);
            }

            $manifestRaw = $this->readZipEntryBounded($zip, 'manifest.json', self::MAX_MANIFEST_UNCOMPRESSED_BYTES);
            if ($manifestRaw === null) {
                $errors[] = $manifestEncrypted
                    ? 'Kata sandi enkripsi arsip tidak cocok, manifest rusak, atau ukuran manifest melampaui batas aman.'
                    : 'Data informasi arsip tidak ditemukan atau melampaui batas ukuran aman.';

                return $this->buildVerificationReport(
                    valid: false,
                    filename: $filename,
                    archiveSha256: $archiveSha256,
                    expectedSha256: $normalizedExpected,
                    sha256Matched: $sha256Matched,
                    signatureValid: false,
                    checkedFiles: 0,
                    encrypted: $manifestEncrypted,
                    encryptionAlgorithm: $manifestEncrypted ? 'AES-256' : 'none',
                    errors: $errors,
                    manifest: null,
                );
            }

            $decoded = json_decode($manifestRaw, true);
            if (! is_array($decoded)) {
                $errors[] = 'Data informasi arsip tidak valid atau rusak.';

                return $this->buildVerificationReport(
                    valid: false,
                    filename: $filename,
                    archiveSha256: $archiveSha256,
                    expectedSha256: $normalizedExpected,
                    sha256Matched: $sha256Matched,
                    signatureValid: false,
                    checkedFiles: 0,
                    encrypted: $manifestEncrypted,
                    encryptionAlgorithm: $manifestEncrypted ? 'AES-256' : 'none',
                    errors: $errors,
                    manifest: null,
                );
            }

            $manifest = $decoded;
            $isEncrypted = $manifestEncrypted || (bool) ($manifest['encrypted'] ?? false);
            $encryptionAlgorithm = (string) ($manifest['encryption_algorithm'] ?? ($isEncrypted ? 'AES-256' : 'none'));

            if ($isEncrypted && ! $manifestEncrypted) {
                $errors[] = 'Berkas manifest.json pada arsip terenkripsi wajib menggunakan enkripsi AES-256.';
            }

            // Lapis 3a: Verifikasi tanda tangan keaslian manifest (HMAC-SHA256)
            $providedSignature = (string) ($manifest['manifest_signature'] ?? '');
            $manifestForVerify = $manifest;
            unset($manifestForVerify['manifest_signature']);

            $signatureValid = false;
            try {
                $expectedSignature = $this->signManifest($manifestForVerify, $this->signingKey());
                $signatureValid = $providedSignature !== '' && hash_equals($expectedSignature, $providedSignature);
            } catch (RuntimeException) {
                $signatureValid = false;
            }

            // Kompatibilitas mundur hanya aktif jika diizinkan eksplisit oleh konfigurasi server untuk arsip v1.0
            if (! $signatureValid
                && (bool) config('library.backup.allow_legacy_app_key_signing', false)
                && ! array_key_exists('signing_key_scope', $manifest)
                && ($manifest['backup_version'] ?? null) === '1.0'
                && $this->isDedicatedSigningKeyConfigured()) {
                $legacyKey = trim((string) (config('app.key') ?? ''));
                if ($legacyKey !== '') {
                    $legacySignature = $this->signManifest($manifestForVerify, $legacyKey);
                    $signatureValid = $providedSignature !== '' && hash_equals($legacySignature, $providedSignature);
                }
            }

            if (! $signatureValid) {
                $errors[] = 'Tanda tangan keaslian arsip (HMAC-SHA256) tidak valid atau telah diubah.';

                return $this->buildVerificationReport(
                    valid: false,
                    filename: $filename,
                    archiveSha256: $archiveSha256,
                    expectedSha256: $normalizedExpected,
                    sha256Matched: $sha256Matched,
                    signatureValid: false,
                    checkedFiles: 0,
                    encrypted: $isEncrypted,
                    encryptionAlgorithm: $encryptionAlgorithm,
                    errors: $errors,
                    manifest: $manifest,
                );
            }

            // Konfigurasi kunci dekripsi bila arsip terenkripsi
            if ($isEncrypted) {
                $password = $this->archivePassword();
                if ($password === '') {
                    $errors[] = 'Kata sandi enkripsi arsip belum diatur.';
                } else {
                    $zip->setPassword($password);
                }

                $dbStat = $zip->statName('database.sql');
                if (is_array($dbStat) && ($dbStat['encryption_method'] ?? 0) !== ZipArchive::EM_AES_256) {
                    $errors[] = 'Enkripsi berkas basis data tidak sesuai.';
                }
            }

            // Lapis 3b & 3c: Verifikasi entri ZIP (tolak duplikat, berkas asing, & mismatch SHA-256/enkripsi)
            $checksums = $manifest['files_checksum'] ?? [];
            if (! is_array($checksums) || $checksums === [] || ! isset($checksums['database.sql'])) {
                $errors[] = 'Daftar pemeriksaan berkas pada arsip tidak lengkap.';
            } else {
                // Pastikan tidak ada entri duplikat atau berkas asing yang disisipkan ke dalam arsip ZIP
                $seenEntries = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    $entry = is_array($stat) ? (string) ($stat['name'] ?? '') : '';
                    if ($entry === '') {
                        $errors[] = 'Ditemukan entri ZIP tanpa nama yang valid.';

                        continue;
                    }

                    if (isset($seenEntries[$entry])) {
                        $errors[] = "Ditemukan entri duplikat di dalam arsip ZIP: {$entry}.";

                        continue;
                    }
                    $seenEntries[$entry] = true;

                    if ($isEncrypted && (($stat['encryption_method'] ?? 0) !== ZipArchive::EM_AES_256)) {
                        $errors[] = "Enkripsi entri {$entry} pada indeks arsip tidak sesuai standar AES-256.";
                    }

                    if ($entry === 'manifest.json') {
                        continue;
                    }
                    if (! array_key_exists($entry, $checksums)) {
                        $errors[] = "Ditemukan berkas asing tidak terdaftar di dalam arsip: {$entry}.";
                    }
                }

                $totalExtractedBytes = 0;

                foreach ($checksums as $entryName => $expectedHash) {
                    $entryNameStr = (string) $entryName;
                    if ($isEncrypted) {
                        $entryStat = $zip->statName($entryNameStr);
                        if (is_array($entryStat) && ($entryStat['encryption_method'] ?? 0) !== ZipArchive::EM_AES_256) {
                            $errors[] = "Enkripsi berkas {$entryNameStr} tidak sesuai standar AES-256.";
                        }
                    }

                    $remainingTotalBudget = max(0, self::MAX_TOTAL_UNCOMPRESSED_BYTES - $totalExtractedBytes);
                    $entryBudget = min(self::MAX_ENTRY_UNCOMPRESSED_BYTES, $remainingTotalBudget);

                    $streamed = $this->hashZipEntryBounded(
                        $zip,
                        $entryNameStr,
                        $entryBudget,
                        checkSqlMarkers: $entryNameStr === 'database.sql',
                    );

                    if ($streamed['status'] === 'exceeded') {
                        $errors[] = "Ukuran hasil ekstrak berkas {$entryNameStr} melebihi batas aman (potensi zip bomb).";
                        break;
                    }

                    if ($streamed['status'] !== 'ok' || $streamed['sha256'] === null) {
                        $errors[] = "Berkas {$entryNameStr} gagal dibaca atau kata sandi tidak cocok.";

                        continue;
                    }

                    $totalExtractedBytes += $streamed['bytes'];

                    if (! hash_equals((string) $expectedHash, $streamed['sha256'])) {
                        $errors[] = "Berkas {$entryNameStr} rusak atau telah diubah.";

                        continue;
                    }

                    if ($entryNameStr === 'database.sql' && ! $streamed['sql_markers_valid']) {
                        $errors[] = 'Isi berkas basis data tidak utuh.';
                    }

                    $checkedFiles++;
                }
            }
        } finally {
            $zip->close();
        }

        return $this->buildVerificationReport(
            valid: $errors === [],
            filename: $filename,
            archiveSha256: $archiveSha256,
            expectedSha256: $normalizedExpected,
            sha256Matched: $sha256Matched,
            signatureValid: $signatureValid,
            checkedFiles: $checkedFiles,
            encrypted: $isEncrypted,
            encryptionAlgorithm: $encryptionAlgorithm,
            errors: $errors,
            manifest: $manifest,
        );
    }

    /**
     * Daftar seluruh file backup yang tersimpan beserta metadata manifest-nya.
     *
     * @return list<array{
     *     filename: string,
     *     size_bytes: int,
     *     size_formatted: string,
     *     sha256: string,
     *     created_at: Carbon,
     *     backup_type: string,
     *     encrypted: bool,
     *     encryption_algorithm: string,
     *     total_records: int,
     *     cover_files_count: int,
     *     created_by: string
     * }>
     */
    public function listBackups(): array
    {
        $disk = Storage::disk($this->backupDisk());
        $dir = $this->backupDirectory();

        if (! $disk->exists($dir)) {
            return [];
        }

        $files = $disk->files($dir);
        $items = [];

        foreach ($files as $filePath) {
            $filename = basename($filePath);
            if (! $this->isValidFilename($filename)) {
                continue;
            }

            $sizeBytes = (int) $disk->size($filePath);
            $lastModifiedTimestamp = $disk->lastModified($filePath);
            $lastModified = Carbon::createFromTimestamp($lastModifiedTimestamp);
            $manifest = $this->readManifestFromStorage($filePath, $sizeBytes, $lastModifiedTimestamp);

            $typeFromFilename = str_ends_with($filename, '-full.zip')
                ? 'full'
                : (str_ends_with($filename, '-diff.zip') ? 'diff' : 'db');
            $createdAt = isset($manifest['created_at'])
                ? Carbon::parse((string) $manifest['created_at'])
                : $lastModified;
            $sha256 = (string) ($manifest['sha256'] ?? '');
            if ($sha256 === '') {
                $sha256 = $this->archiveSha256($filename) ?? '';
            }

            $items[] = [
                'filename' => $filename,
                'size_bytes' => $sizeBytes,
                'size_formatted' => $this->formatBytes($sizeBytes),
                'sha256' => $sha256,
                'created_at' => $createdAt,
                'backup_type' => (string) ($manifest['backup_type'] ?? $typeFromFilename),
                'encrypted' => (bool) ($manifest['encrypted'] ?? false),
                'encryption_algorithm' => (string) ($manifest['encryption_algorithm'] ?? 'none'),
                'total_records' => (int) ($manifest['total_records'] ?? 0),
                'cover_files_count' => (int) ($manifest['cover_files_count'] ?? 0),
                'created_by' => (string) ($manifest['created_by'] ?? 'system'),
                'base_backup' => isset($manifest['base_backup']) ? (string) $manifest['base_backup'] : null,
                'signing_key_scope' => (string) ($manifest['signing_key_scope'] ?? 'app_key'),
                'offsite_replicated' => $this->isOffsiteConfigured() ? $this->offsiteExists($filename) : false,
            ];
        }

        usort($items, fn (array $a, array $b): int => strcmp($b['filename'], $a['filename']));

        return $items;
    }

    /**
     * Terapkan kebijakan retensi sesuai ISO/IEC 27001 A.8.13 & CIS Control 11.1.
     * Hanya menghapus arsip lokal yang melebihi batas (tidak pernah menghapus salinan offsite immutable),
     * dan mempertahankan arsip Full yang masih dirujuk oleh Differential yang dipertahankan.
     *
     * @return list<string> Daftar nama file yang dihapus
     */
    public function pruneOldBackups(): array
    {
        return $this->runWithBackupLock(function (): array {
            $backups = $this->listBackups();
            $maxBackups = max(1, (int) config('library.backup.max_backups', 10));
            $retentionDays = max(1, (int) config('library.backup.retention_days', 30));
            $cutoffDate = now()->subDays($retentionDays);

            $protectedBases = [];
            foreach ($backups as $index => $backup) {
                $exceedsCount = $index >= $maxBackups;
                $exceedsAge = $backup['created_at']->lt($cutoffDate) && $index >= 1;
                if (! $exceedsCount && ! $exceedsAge && ! empty($backup['base_backup'])) {
                    $protectedBases[(string) $backup['base_backup']] = true;
                }
            }

            $pruned = [];

            foreach ($backups as $index => $backup) {
                $exceedsCount = $index >= $maxBackups;
                $exceedsAge = $backup['created_at']->lt($cutoffDate) && $index >= 1;

                if ($exceedsCount || $exceedsAge) {
                    if (isset($protectedBases[$backup['filename']])) {
                        continue;
                    }

                    if ($this->deleteBackup($backup['filename'])) {
                        $pruned[] = $backup['filename'];
                    }
                }
            }

            return $pruned;
        });
    }

    /**
     * Hapus satu file backup yang valid pada penyimpanan lokal (tidak pernah menghapus salinan offsite immutable).
     */
    public function deleteBackup(string $filename): bool
    {
        return $this->runWithBackupLock(function () use ($filename): bool {
            if (! $this->isValidFilename($filename)) {
                throw new InvalidArgumentException('Format nama file backup tidak valid.');
            }

            $disk = Storage::disk($this->backupDisk());
            $path = $this->backupDirectory().'/'.$filename;

            if (! $disk->exists($path)) {
                return false;
            }

            return $disk->delete($path);
        });
    }

    public function backupExists(string $filename): bool
    {
        if (! $this->isValidFilename($filename)) {
            return false;
        }

        return Storage::disk($this->backupDisk())->exists($this->backupDirectory().'/'.$filename);
    }

    public function backupDisk(): string
    {
        return (string) config('library.backup.disk', 'local');
    }

    public function backupDirectory(): string
    {
        return trim((string) config('library.backup.directory', 'backups'), '/');
    }

    public function offsiteDisk(): string
    {
        return trim((string) config('library.backup.offsite_disk', ''));
    }

    public function offsiteDirectory(): string
    {
        return trim((string) config('library.backup.offsite_directory', 'backups'), '/');
    }

    public function isOffsiteConfigured(): bool
    {
        $disk = $this->offsiteDisk();

        return $disk !== '' && config("filesystems.disks.{$disk}") !== null;
    }

    public function offsiteExists(string $filename): bool
    {
        if (! $this->isOffsiteConfigured() || ! $this->isValidFilename($filename)) {
            return false;
        }

        try {
            return Storage::disk($this->offsiteDisk())->exists($this->offsiteDirectory().'/'.$filename);
        } catch (Throwable) {
            return false;
        }
    }

    public function isEncryptionConfigured(): bool
    {
        return $this->archivePassword() !== '';
    }

    public function isDedicatedSigningKeyConfigured(): bool
    {
        return trim((string) config('library.backup.signing_key', '')) !== '';
    }

    public function signingKey(): string
    {
        $dedicated = trim((string) config('library.backup.signing_key', ''));
        if ($dedicated !== '') {
            return $dedicated;
        }

        $appKey = trim((string) (config('app.key') ?? ''));
        if ($appKey === '') {
            throw new RuntimeException('Kunci penandatanganan backup (BACKUP_SIGNING_KEY / APP_KEY) belum dikonfigurasi.');
        }

        return $appKey;
    }

    /**
     * Uji restore aktual ke basis data terisolasi (NIST CP-9(1) & pencegahan kegagalan GitLab).
     *
     * @return array{
     *     valid: bool,
     *     filename: string,
     *     backup_type: string,
     *     base_backup: string|null,
     *     tables_verified: int,
     *     total_records_verified: int,
     *     duration_seconds: float,
     *     rto_seconds: int,
     *     within_rto: bool,
     *     tested_at: string,
     *     errors: list<string>
     * }
     */
    public function testRestore(?string $filename = null): array
    {
        return $this->runWithBackupLock(function () use ($filename): array {
            $startedAt = microtime(true);
            $rtoHours = max(1, (int) config('library.backup.rto_hours', 4));
            $rtoSeconds = $rtoHours * 3600;
            $testedAt = now()->toIso8601String();

            $targetFilename = $filename !== null && trim($filename) !== '' ? trim($filename) : null;
            if ($targetFilename === null) {
                $backups = $this->listBackups();
                if ($backups === []) {
                    throw new RuntimeException('Belum ada arsip backup untuk diuji restore.');
                }
                $targetFilename = $backups[0]['filename'];
            }

            if (! $this->isValidFilename($targetFilename)) {
                throw new InvalidArgumentException('Format nama file backup tidak valid.');
            }

            $errors = [];
            $verification = $this->verifyBackup($targetFilename);
            if (! $verification['valid']) {
                $errors = array_merge($errors, $verification['errors']);

                return $this->finalizeRestoreTestReport(
                    valid: false,
                    filename: $targetFilename,
                    backupType: (string) ($verification['manifest']['backup_type'] ?? 'unknown'),
                    baseBackup: isset($verification['manifest']['base_backup']) ? (string) $verification['manifest']['base_backup'] : null,
                    tablesVerified: 0,
                    totalRecordsVerified: 0,
                    startedAt: $startedAt,
                    rtoSeconds: $rtoSeconds,
                    testedAt: $testedAt,
                    errors: $errors,
                );
            }

            /** @var array<string, mixed> $manifest */
            $manifest = (array) ($verification['manifest'] ?? []);
            $backupType = (string) ($manifest['backup_type'] ?? 'full');
            $baseBackup = isset($manifest['base_backup']) ? (string) $manifest['base_backup'] : null;

            if ($backupType === 'diff' && $baseBackup !== null) {
                if (! $this->backupExists($baseBackup)) {
                    $errors[] = "Arsip induk Full backup ({$baseBackup}) untuk differential ini tidak ditemukan.";
                } else {
                    $baseVerify = $this->verifyBackup($baseBackup);
                    if (! $baseVerify['valid']) {
                        $errors[] = "Arsip induk Full backup ({$baseBackup}) gagal verifikasi integritas: ".implode(' ', $baseVerify['errors']);
                    }
                }

                if ($errors !== []) {
                    return $this->finalizeRestoreTestReport(
                        valid: false,
                        filename: $targetFilename,
                        backupType: $backupType,
                        baseBackup: $baseBackup,
                        tablesVerified: 0,
                        totalRecordsVerified: 0,
                        startedAt: $startedAt,
                        rtoSeconds: $rtoSeconds,
                        testedAt: $testedAt,
                        errors: $errors,
                    );
                }
            }

            $sql = $this->extractSqlFromArchive($targetFilename);
            /** @var array<string, int> $expectedTableCounts */
            $expectedTableCounts = array_map('intval', (array) ($manifest['table_counts'] ?? []));
            $sourceDriver = (string) ($manifest['database_driver'] ?? 'mysql');

            $restoreConnName = trim((string) config('library.backup.restore_test_connection', ''));
            $tablesVerified = 0;
            $totalRecordsVerified = 0;

            if ($restoreConnName !== '') {
                $testConn = DB::connection($restoreConnName);
                $prodConn = DB::connection();

                if ($testConn->getDriverName() === $prodConn->getDriverName()
                    && (string) $testConn->getDatabaseName() === (string) $prodConn->getDatabaseName()) {
                    throw new RuntimeException('Database uji restore tidak boleh sama dengan database produksi.');
                }

                [$tablesVerified, $totalRecordsVerified, $execErrors] = $this->executeSqlAndVerifyOnConnection(
                    $testConn,
                    $sql,
                    $expectedTableCounts,
                    cleanBeforeAndAfter: true,
                );
                $errors = array_merge($errors, $execErrors);
            } elseif (DB::connection()->getDriverName() === 'sqlite' && $sourceDriver === 'sqlite') {
                [$tablesVerified, $totalRecordsVerified, $execErrors] = $this->executeSqlAndVerifyOnTempSqlite(
                    $sql,
                    $expectedTableCounts,
                );
                $errors = array_merge($errors, $execErrors);
            } else {
                throw new RuntimeException('Koneksi database uji restore (BACKUP_RESTORE_TEST_CONNECTION) belum diatur untuk driver '.DB::connection()->getDriverName().'.');
            }

            return $this->finalizeRestoreTestReport(
                valid: $errors === [],
                filename: $targetFilename,
                backupType: $backupType,
                baseBackup: $baseBackup,
                tablesVerified: $tablesVerified,
                totalRecordsVerified: $totalRecordsVerified,
                startedAt: $startedAt,
                rtoSeconds: $rtoSeconds,
                testedAt: $testedAt,
                errors: $errors,
            );
        });
    }

    /**
     * Pulihkan basis data (dan opsional sampul buku) dari arsip backup yang telah terverifikasi.
     *
     * @return array{
     *     filename: string,
     *     backup_type: string,
     *     base_backup: string|null,
     *     tables_restored: int,
     *     total_records_restored: int,
     *     covers_restored: int,
     *     covers_deleted: int,
     *     duration_seconds: float
     * }
     */
    public function restoreBackup(string $filename, string $targetConnection, bool $restoreCovers = false): array
    {
        return $this->runWithBackupLock(function () use ($filename, $targetConnection, $restoreCovers): array {
            if (! $this->isValidFilename($filename)) {
                throw new InvalidArgumentException('Format nama file backup tidak valid.');
            }

            $startedAt = microtime(true);
            $verification = $this->verifyBackup($filename);
            if (! $verification['valid']) {
                throw new RuntimeException('Verifikasi integritas arsip gagal: '.implode(' ', $verification['errors']));
            }

            /** @var array<string, mixed> $manifest */
            $manifest = (array) ($verification['manifest'] ?? []);
            $backupType = (string) ($manifest['backup_type'] ?? 'full');
            $baseBackup = isset($manifest['base_backup']) ? (string) $manifest['base_backup'] : null;

            if ($backupType === 'diff' && $baseBackup !== null) {
                $baseVerify = $this->verifyBackup($baseBackup);
                if (! $baseVerify['valid']) {
                    throw new RuntimeException("Verifikasi arsip induk ({$baseBackup}) gagal: ".implode(' ', $baseVerify['errors']));
                }
            }

            $sql = $this->extractSqlFromArchive($filename);
            /** @var array<string, int> $expectedTableCounts */
            $expectedTableCounts = array_map('intval', (array) ($manifest['table_counts'] ?? []));
            $conn = DB::connection($targetConnection);

            [$tablesRestored, $totalRecordsRestored, $errors] = $this->executeSqlAndVerifyOnConnection(
                $conn,
                $sql,
                $expectedTableCounts,
                cleanBeforeAndAfter: false,
            );

            if ($errors !== []) {
                throw new RuntimeException('Pemulihan basis data gagal: '.implode(' ', $errors));
            }

            $coversRestored = 0;
            $coversDeleted = 0;
            if ($restoreCovers && in_array($backupType, ['full', 'diff'], true)) {
                if ($backupType === 'diff' && $baseBackup !== null) {
                    $coversRestored += $this->restoreCoversFromArchive($baseBackup);
                }
                $coversRestored += $this->restoreCoversFromArchive($filename);

                $publicDisk = Storage::disk('public');
                foreach ((array) ($manifest['deleted_covers'] ?? []) as $deletedEntry) {
                    $entryStr = (string) $deletedEntry;
                    $safeEntry = 'covers/'.basename($entryStr);
                    if ($entryStr === $safeEntry && $publicDisk->exists($safeEntry)) {
                        if ($publicDisk->delete($safeEntry)) {
                            $coversDeleted++;
                        }
                    }
                }
            }

            return [
                'filename' => $filename,
                'backup_type' => $backupType,
                'base_backup' => $baseBackup,
                'tables_restored' => $tablesRestored,
                'total_records_restored' => $totalRecordsRestored,
                'covers_restored' => $coversRestored,
                'covers_deleted' => $coversDeleted,
                'duration_seconds' => round(microtime(true) - $startedAt, 3),
            ];
        });
    }

    /**
     * Ambil laporan uji restore terbaru yang tersimpan dengan tanda tangan HMAC valid.
     *
     * @return array<string, mixed>|null
     */
    public function getLatestRestoreTestStatus(): ?array
    {
        try {
            $disk = Storage::disk((string) config('library.backup.schedule_disk', 'local'));
            if (! $disk->exists(self::RESTORE_STATUS_FILENAME)) {
                return null;
            }

            $raw = $disk->get(self::RESTORE_STATUS_FILENAME);
            if (! is_string($raw) || trim($raw) === '') {
                return null;
            }

            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                return null;
            }

            $providedSignature = (string) ($decoded['signature'] ?? '');
            $payload = $decoded;
            unset($payload['signature']);

            $expectedSignature = $this->signManifest($payload, $this->signingKey());
            if ($providedSignature === '' || ! hash_equals($expectedSignature, $providedSignature)) {
                return null;
            }

            return $payload;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Ringkasan kesehatan RPO/RTO, replikasi 3-2-1, kunci signing, dan hasil uji restore untuk UI Admin.
     *
     * @param  list<array<string, mixed>>|null  $backups
     * @return array<string, mixed>
     */
    public function getHealthSummary(?array $backups = null): array
    {
        $backups ??= $this->listBackups();
        $rpoHours = max(1, (int) config('library.backup.rpo_hours', 24));
        $rtoHours = max(1, (int) config('library.backup.rto_hours', 4));
        $maxRestoreAgeDays = max(1, (int) config('library.backup.restore_test_max_age_days', 30));

        $latest = $backups[0] ?? null;
        /** @var Carbon|null $latestCreatedAt */
        $latestCreatedAt = $latest['created_at'] ?? null;
        $ageHours = $latestCreatedAt !== null
            ? round($latestCreatedAt->diffInMinutes(now()) / 60, 1)
            : null;
        $rpoBreached = $latestCreatedAt === null || $ageHours > $rpoHours;

        $offsiteCount = 0;
        foreach ($backups as $item) {
            if (! empty($item['offsite_replicated'])) {
                $offsiteCount++;
            }
        }

        $restoreTest = $this->getLatestRestoreTestStatus();
        $restoreTestOverdue = true;
        if (is_array($restoreTest) && ! empty($restoreTest['tested_at'])) {
            try {
                $testedAt = Carbon::parse((string) $restoreTest['tested_at']);
                $restoreTestOverdue = $testedAt->lt(now()->subDays($maxRestoreAgeDays));
            } catch (Throwable) {
                $restoreTestOverdue = true;
            }
        }

        return [
            'rpo_hours' => $rpoHours,
            'rto_hours' => $rtoHours,
            'latest_backup_filename' => $latest['filename'] ?? null,
            'latest_backup_at' => $latestCreatedAt,
            'latest_backup_age_hours' => $ageHours,
            'rpo_breached' => $rpoBreached,
            'offsite_configured' => $this->isOffsiteConfigured(),
            'offsite_disk' => $this->offsiteDisk(),
            'offsite_immutable' => (bool) config('library.backup.offsite_immutable', true),
            'offsite_replicated_count' => $offsiteCount,
            'dedicated_signing_key' => $this->isDedicatedSigningKeyConfigured(),
            'restore_test' => $restoreTest,
            'restore_test_overdue' => $restoreTestOverdue,
            'restore_test_max_age_days' => $maxRestoreAgeDays,
        ];
    }

    private function backupDbConnection(): Connection
    {
        $connName = trim((string) config('library.backup.db_connection', ''));

        return $connName !== '' ? DB::connection($connName) : DB::connection();
    }

    /**
     * Tulis SQL Dump konsisten ke berkas sementara secara streaming untuk menekan pemakaian RAM.
     *
     * @return array{
     *     table_counts: array<string, int>,
     *     total_records: int,
     *     driver: string
     * }
     */
    private function writeDatabaseDumpToFile(string $targetSqlPath): array
    {
        $handle = fopen($targetSqlPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Gagal membuka berkas SQL cadangan sementara untuk penulisan.');
        }

        $connection = $this->backupDbConnection();
        $schema = $connection->getSchemaBuilder();
        $driver = $connection->getDriverName();
        $pdo = $connection->getPdo();

        /** @var list<string> $coreTables */
        $coreTables = (array) config('library.backup.core_tables', []);
        /** @var list<string> $structureOnlyTables */
        $structureOnlyTables = (array) config('library.backup.structure_only_tables', []);

        $isMysql = in_array($driver, ['mysql', 'mariadb'], true);
        $tableCounts = [];
        $totalRecords = 0;

        try {
            $headerLines = [
                self::SQL_HEADER_MARKER,
                '-- Application: '.config('app.name', 'Ruang Temu Buku'),
                '-- Generated At: '.now()->toIso8601String(),
                '-- Database Driver: '.$driver,
                '-- Standards: ISO/IEC 27001:2022 A.8.13, NIST SP 800-53 Rev. 5 CP-9',
                '',
            ];

            if ($isMysql) {
                $headerLines[] = 'SET FOREIGN_KEY_CHECKS=0;';
                $headerLines[] = 'SET SQL_MODE="NO_AUTO_VALUE_ON_ZERO";';
                $headerLines[] = '';
                $connection->unprepared('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $connection->unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            } else {
                $headerLines[] = 'PRAGMA foreign_keys=OFF;';
                $headerLines[] = '';
            }

            fwrite($handle, implode("\n", $headerLines)."\n");

            try {
                foreach ($coreTables as $table) {
                    if (! $schema->hasTable($table)) {
                        continue;
                    }

                    fwrite($handle, "-- --------------------------------------------------------\n");
                    fwrite($handle, "-- Struktur & Data Tabel: `{$table}`\n");
                    fwrite($handle, "-- --------------------------------------------------------\n");
                    fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");

                    $createSql = $this->getCreateTableSql($connection, $driver, $table);
                    if ($createSql !== '') {
                        fwrite($handle, $createSql.";\n");
                    }

                    $rowCount = 0;
                    foreach ($connection->table($table)->cursor() as $row) {
                        $rowArray = (array) $row;
                        $columns = array_map(fn (string $col): string => "`{$col}`", array_keys($rowArray));
                        $values = array_map(fn (mixed $val): string => $this->quoteSqlValue($pdo, $val), array_values($rowArray));

                        fwrite(
                            $handle,
                            sprintf(
                                "INSERT INTO `%s` (%s) VALUES (%s);\n",
                                $table,
                                implode(', ', $columns),
                                implode(', ', $values)
                            )
                        );
                        $rowCount++;
                    }

                    fwrite($handle, "\n");
                    $tableCounts[$table] = $rowCount;
                    $totalRecords += $rowCount;
                }

                foreach ($structureOnlyTables as $table) {
                    if (! $schema->hasTable($table)) {
                        continue;
                    }

                    fwrite($handle, "-- --------------------------------------------------------\n");
                    fwrite($handle, "-- Struktur Tabel Ephemeral (Tanpa Data Sensitif/Sesi): `{$table}`\n");
                    fwrite($handle, "-- --------------------------------------------------------\n");
                    fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");

                    $createSql = $this->getCreateTableSql($connection, $driver, $table);
                    if ($createSql !== '') {
                        fwrite($handle, $createSql.";\n");
                    }

                    fwrite($handle, "\n");
                }
            } finally {
                if ($isMysql) {
                    $connection->unprepared('COMMIT');
                }
            }

            fwrite($handle, ($isMysql ? 'SET FOREIGN_KEY_CHECKS=1;' : 'PRAGMA foreign_keys=ON;')."\n");
            fwrite($handle, self::SQL_FOOTER_MARKER."\n");
        } finally {
            fclose($handle);
        }

        return [
            'table_counts' => $tableCounts,
            'total_records' => $totalRecords,
            'driver' => $driver,
        ];
    }

    private function getCreateTableSql(Connection $connection, string $driver, string $table): string
    {
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $result = $connection->select("SHOW CREATE TABLE `{$table}`");
            if (isset($result[0])) {
                $row = (array) $result[0];

                return (string) ($row['Create Table'] ?? '');
            }

            return '';
        }

        if ($driver === 'sqlite') {
            $result = $connection->select(
                "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
                [$table]
            );

            if (isset($result[0])) {
                $row = (array) $result[0];

                return (string) ($row['sql'] ?? '');
            }
        }

        return '';
    }

    private function quoteSqlValue(PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $pdo->quote((string) $value);
    }

    /**
     * @param  array<string, mixed>  $manifestPayload
     */
    private function signManifest(array $manifestPayload, ?string $secret = null): string
    {
        $sorted = $this->sortManifestRecursive($manifestPayload);
        $canonical = (string) json_encode($sorted, JSON_UNESCAPED_SLASHES);
        $key = $secret ?? $this->signingKey();

        return hash_hmac('sha256', $canonical, $key);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function sortManifestRecursive(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortManifestRecursive($value);
            }
        }

        return $data;
    }

    /**
     * Cari arsip Full backup terbaru yang valid sebagai basis Differential backup.
     *
     * @return array{filename: string, sha256: string, manifest: array<string, mixed>}|null
     */
    private function findLatestFullBackupReference(): ?array
    {
        foreach ($this->listBackups() as $item) {
            if (($item['backup_type'] ?? '') !== 'full') {
                continue;
            }

            $report = $this->verifyBackup($item['filename']);
            if ($report['valid'] && is_array($report['manifest'])) {
                return [
                    'filename' => $item['filename'],
                    'sha256' => (string) ($report['archive_sha256'] ?? ''),
                    'manifest' => $report['manifest'],
                ];
            }
        }

        return null;
    }

    private function replicateToOffsite(string $localZipPath, string $filename, string $archiveSha256, int $sizeBytes): void
    {
        $offsiteDisk = Storage::disk($this->offsiteDisk());
        $offsitePath = $this->offsiteDirectory().'/'.$filename;

        $stream = fopen($localZipPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Gagal membaca arsip untuk replikasi offsite 3-2-1.');
        }

        try {
            $ok = $offsiteDisk->put($offsitePath, $stream);
        } finally {
            fclose($stream);
        }

        if (! $ok || ! $offsiteDisk->exists($offsitePath) || (int) $offsiteDisk->size($offsitePath) !== $sizeBytes) {
            throw new RuntimeException("Replikasi arsip {$filename} ke media offsite gagal atau ukuran tidak cocok.");
        }

        $offsiteDisk->put($offsitePath.'.sha256', "{$archiveSha256} *{$filename}\n");
    }

    private function extractSqlFromArchive(string $filename): string
    {
        $disk = Storage::disk($this->backupDisk());
        $storagePath = $this->backupDirectory().'/'.$filename;
        $localZipPath = $this->resolveLocalDiskPath($disk, $storagePath);
        $tempZipPath = null;

        try {
            $zipTargetPath = $localZipPath;
            if ($zipTargetPath === null) {
                $rawZip = $disk->get($storagePath);
                if ($rawZip === null || $rawZip === '') {
                    throw new RuntimeException("Berkas arsip {$filename} tidak dapat dibaca.");
                }
                $tempZipPath = $this->createTempFilePath('rtb_restore_zip_');
                file_put_contents($tempZipPath, $rawZip);
                $zipTargetPath = $tempZipPath;
            }

            $zip = new ZipArchive;
            if ($zip->open($zipTargetPath, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException("Arsip {$filename} gagal dibuka.");
            }

            try {
                $password = $this->archivePassword();
                if ($password !== '') {
                    $zip->setPassword($password);
                }

                $sql = @$zip->getFromName('database.sql');
                if (! is_string($sql) || $sql === '') {
                    throw new RuntimeException("Berkas database.sql pada arsip {$filename} gagal didekripsi atau kosong.");
                }

                return $sql;
            } finally {
                $zip->close();
            }
        } finally {
            if ($tempZipPath !== null && is_file($tempZipPath)) {
                @unlink($tempZipPath);
            }
        }
    }

    private function restoreCoversFromArchive(string $filename): int
    {
        $disk = Storage::disk($this->backupDisk());
        $storagePath = $this->backupDirectory().'/'.$filename;
        $localZipPath = $this->resolveLocalDiskPath($disk, $storagePath);
        $tempZipPath = null;
        $restored = 0;

        try {
            $zipTargetPath = $localZipPath;
            if ($zipTargetPath === null) {
                $rawZip = $disk->get($storagePath);
                if ($rawZip === null || $rawZip === '') {
                    return 0;
                }
                $tempZipPath = $this->createTempFilePath('rtb_restore_cov_');
                file_put_contents($tempZipPath, $rawZip);
                $zipTargetPath = $tempZipPath;
            }

            $zip = new ZipArchive;
            if ($zip->open($zipTargetPath, ZipArchive::RDONLY) !== true) {
                return 0;
            }

            try {
                $password = $this->archivePassword();
                if ($password !== '') {
                    $zip->setPassword($password);
                }

                $publicDisk = Storage::disk('public');
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    $entry = is_array($stat) ? (string) ($stat['name'] ?? '') : '';
                    if (! str_starts_with($entry, 'covers/') || str_ends_with($entry, '/')) {
                        continue;
                    }

                    $safeEntry = 'covers/'.basename($entry);
                    $content = @$zip->getFromIndex($i);
                    if (is_string($content)) {
                        $publicDisk->put($safeEntry, $content);
                        $restored++;
                    }
                }
            } finally {
                $zip->close();
            }
        } finally {
            if ($tempZipPath !== null && is_file($tempZipPath)) {
                @unlink($tempZipPath);
            }
        }

        return $restored;
    }

    /**
     * @param  array<string, int>  $expectedTableCounts
     * @return array{0: int, 1: int, 2: list<string>}
     */
    private function executeSqlAndVerifyOnConnection(
        Connection $connection,
        string $sql,
        array $expectedTableCounts,
        bool $cleanBeforeAndAfter,
    ): array {
        $driver = $connection->getDriverName();
        $isMysql = in_array($driver, ['mysql', 'mariadb'], true);
        $pdo = $connection->getPdo();
        $errors = [];
        $tablesVerified = 0;
        $totalRecordsVerified = 0;

        if ($cleanBeforeAndAfter) {
            $this->dropAllTables($connection);
        }

        try {
            $statements = $this->splitSqlStatements($sql, $isMysql);
            foreach ($statements as $statement) {
                $pdo->exec($statement);
            }

            $schema = $connection->getSchemaBuilder();
            foreach ($expectedTableCounts as $table => $expectedCount) {
                if (! $schema->hasTable($table)) {
                    $errors[] = "Tabel {$table} tidak ditemukan setelah restore.";

                    continue;
                }

                $actualCount = (int) $connection->table($table)->count();
                if ($actualCount !== $expectedCount) {
                    $errors[] = "Jumlah baris tabel {$table} tidak cocok (diharapkan {$expectedCount}, aktual {$actualCount}).";

                    continue;
                }

                $tablesVerified++;
                $totalRecordsVerified += $actualCount;
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        } finally {
            if ($isMysql) {
                try {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                } catch (Throwable) {
                    // Abaikan
                }
            }
            if ($cleanBeforeAndAfter) {
                try {
                    $this->dropAllTables($connection);
                } catch (Throwable) {
                    // Abaikan kegagalan cleanup DB uji
                }
            }
        }

        return [$tablesVerified, $totalRecordsVerified, $errors];
    }

    /**
     * @param  array<string, int>  $expectedTableCounts
     * @return array{0: int, 1: int, 2: list<string>}
     */
    private function executeSqlAndVerifyOnTempSqlite(string $sql, array $expectedTableCounts): array
    {
        $tempSqlite = $this->createTempFilePath('rtb_restore_sqlite_');
        $pdo = null;
        $stmt = null;
        $errors = [];
        $tablesVerified = 0;
        $totalRecordsVerified = 0;

        try {
            $pdo = new PDO('sqlite:'.$tempSqlite, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);

            foreach ($this->splitSqlStatements($sql, false) as $statement) {
                $pdo->exec($statement);
            }

            foreach ($expectedTableCounts as $table => $expectedCount) {
                $safeTable = str_replace('`', '', $table);
                $stmt = $pdo->query("SELECT COUNT(*) FROM `{$safeTable}`");
                $actualCount = $stmt !== false ? (int) $stmt->fetchColumn() : -1;
                if ($stmt !== false) {
                    $stmt->closeCursor();
                }
                $stmt = null;

                if ($actualCount !== $expectedCount) {
                    $errors[] = "Jumlah baris tabel {$table} tidak cocok (diharapkan {$expectedCount}, aktual {$actualCount}).";

                    continue;
                }

                $tablesVerified++;
                $totalRecordsVerified += $actualCount;
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        } finally {
            $stmt = null;
            $pdo = null;
            gc_collect_cycles();
            if (is_file($tempSqlite)) {
                @unlink($tempSqlite);
            }
        }

        return [$tablesVerified, $totalRecordsVerified, $errors];
    }

    private function dropAllTables(Connection $connection): void
    {
        $driver = $connection->getDriverName();
        $isMysql = in_array($driver, ['mysql', 'mariadb'], true);
        $pdo = $connection->getPdo();

        if ($isMysql) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $rows = $connection->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            foreach ($rows as $row) {
                $vals = array_values((array) $row);
                $tableName = (string) ($vals[0] ?? '');
                if ($tableName !== '') {
                    $safeName = str_replace('`', '', $tableName);
                    $pdo->exec("DROP TABLE IF EXISTS `{$safeName}`");
                }
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

            return;
        }

        if ($driver === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys=OFF');
            $rows = $connection->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
            foreach ($rows as $row) {
                $tableName = (string) (((array) $row)['name'] ?? '');
                if ($tableName !== '') {
                    $safeName = str_replace('`', '', $tableName);
                    $pdo->exec("DROP TABLE IF EXISTS `{$safeName}`");
                }
            }
            $pdo->exec('PRAGMA foreign_keys=ON');
        }
    }

    /**
     * Pecah skrip SQL dump menjadi daftar statement tanpa merusak string literal atau komentar.
     *
     * @return list<string>
     */
    private function splitSqlStatements(string $sql, bool $backslashEscapes = true): array
    {
        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }

                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }

                continue;
            }

            if (! $inSingleQuote && ! $inDoubleQuote && ! $inBacktick) {
                if ($ch === '-' && $next === '-') {
                    $inLineComment = true;
                    $i++;

                    continue;
                }

                if ($ch === '/' && $next === '*') {
                    $inBlockComment = true;
                    $i++;

                    continue;
                }

                if ($ch === ';') {
                    $trimmed = trim($buffer);
                    if ($trimmed !== '') {
                        $statements[] = $trimmed;
                    }
                    $buffer = '';

                    continue;
                }
            }

            if ($inSingleQuote) {
                if ($backslashEscapes && $ch === '\\' && $next !== '') {
                    $buffer .= $ch.$next;
                    $i++;

                    continue;
                }

                if ($ch === "'") {
                    if ($next === "'") {
                        $buffer .= "''";
                        $i++;

                        continue;
                    }
                    $inSingleQuote = false;
                }
            } elseif ($inDoubleQuote) {
                if ($backslashEscapes && $ch === '\\' && $next !== '') {
                    $buffer .= $ch.$next;
                    $i++;

                    continue;
                }

                if ($ch === '"') {
                    $inDoubleQuote = false;
                }
            } elseif ($inBacktick) {
                if ($ch === '`') {
                    $inBacktick = false;
                }
            } else {
                if ($ch === "'") {
                    $inSingleQuote = true;
                } elseif ($ch === '"') {
                    $inDoubleQuote = true;
                } elseif ($ch === '`') {
                    $inBacktick = true;
                }
            }

            $buffer .= $ch;
        }

        $trailing = trim($buffer);
        if ($trailing !== '') {
            $statements[] = $trailing;
        }

        return $statements;
    }

    /**
     * @param  list<string>  $errors
     * @return array{
     *     valid: bool,
     *     filename: string,
     *     backup_type: string,
     *     base_backup: string|null,
     *     tables_verified: int,
     *     total_records_verified: int,
     *     duration_seconds: float,
     *     rto_seconds: int,
     *     within_rto: bool,
     *     tested_at: string,
     *     errors: list<string>
     * }
     */
    private function finalizeRestoreTestReport(
        bool $valid,
        string $filename,
        string $backupType,
        ?string $baseBackup,
        int $tablesVerified,
        int $totalRecordsVerified,
        float $startedAt,
        int $rtoSeconds,
        string $testedAt,
        array $errors,
    ): array {
        $durationSeconds = round(microtime(true) - $startedAt, 3);
        $withinRto = $valid && $durationSeconds <= $rtoSeconds;

        $report = [
            'valid' => $valid,
            'filename' => $filename,
            'backup_type' => $backupType,
            'base_backup' => $baseBackup,
            'tables_verified' => $tablesVerified,
            'total_records_verified' => $totalRecordsVerified,
            'duration_seconds' => $durationSeconds,
            'rto_seconds' => $rtoSeconds,
            'within_rto' => $withinRto,
            'tested_at' => $testedAt,
            'errors' => $errors,
        ];

        try {
            $stored = $report;
            $stored['signature'] = $this->signManifest($report, $this->signingKey());
            $disk = Storage::disk((string) config('library.backup.schedule_disk', 'local'));
            $disk->put(self::RESTORE_STATUS_FILENAME, (string) json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            // Abaikan bila penyimpanan status tidak tersedia
        }

        return $report;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifestFromStorage(string $storagePath, int $sizeBytes, int $lastModifiedTimestamp): ?array
    {
        $passwordHash = substr(hash('sha256', $this->archivePassword()), 0, 12);
        $cacheKey = 'backup_meta:v3:'.sha1("{$storagePath}:{$sizeBytes}:{$lastModifiedTimestamp}:{$passwordHash}");

        try {
            /** @var array<string, mixed>|null $cached */
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            // Abaikan kegagalan cache (mis. saat basis data sedang tidak tersedia)
        }

        $disk = Storage::disk($this->backupDisk());
        $tempZipPath = null;

        try {
            $localZipPath = $this->resolveLocalDiskPath($disk, $storagePath);
            $zipTargetPath = $localZipPath;

            if ($zipTargetPath === null) {
                $rawZip = $disk->get($storagePath);
                if ($rawZip === null || $rawZip === '') {
                    return null;
                }

                $tempZipPath = $this->createTempFilePath('rtb_meta_');
                file_put_contents($tempZipPath, $rawZip);
                $zipTargetPath = $tempZipPath;
            }

            $archiveSha256 = hash_file('sha256', $zipTargetPath);

            $zip = new ZipArchive;
            if ($zip->open($zipTargetPath, ZipArchive::RDONLY) !== true) {
                return null;
            }

            $password = $this->archivePassword();
            if ($password !== '') {
                $zip->setPassword($password);
            }

            $manifestRaw = @$zip->getFromName('manifest.json');
            $zip->close();

            if ($manifestRaw === false) {
                return null;
            }

            $decoded = json_decode($manifestRaw, true);
            if (! is_array($decoded)) {
                return null;
            }

            $summary = [
                'sha256' => $archiveSha256 !== false ? $archiveSha256 : '',
                'backup_type' => (string) ($decoded['backup_type'] ?? 'db'),
                'encrypted' => (bool) ($decoded['encrypted'] ?? false),
                'encryption_algorithm' => (string) ($decoded['encryption_algorithm'] ?? 'none'),
                'total_records' => (int) ($decoded['total_records'] ?? 0),
                'cover_files_count' => (int) ($decoded['cover_files_count'] ?? 0),
                'created_at' => isset($decoded['created_at']) ? (string) $decoded['created_at'] : null,
                'created_by' => (string) ($decoded['created_by'] ?? 'system'),
                'base_backup' => isset($decoded['base_backup']) ? (string) $decoded['base_backup'] : null,
                'signing_key_scope' => (string) ($decoded['signing_key_scope'] ?? 'app_key'),
            ];

            try {
                Cache::put($cacheKey, $summary, now()->addHours(24));
            } catch (Throwable) {
                // Abaikan kegagalan penulisan cache
            }

            return $summary;
        } finally {
            if ($tempZipPath !== null && is_file($tempZipPath)) {
                @unlink($tempZipPath);
            }
        }
    }

    private function normalizeExpectedSha256(?string $expectedSha256): ?string
    {
        if ($expectedSha256 === null) {
            return null;
        }

        $trimmed = trim($expectedSha256);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^([a-fA-F0-9]{64})(?:\s+\*?.*)?$/s', $trimmed, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return strtolower($trimmed);
    }

    /**
     * @param  list<string>  $errors
     * @param  array<string, mixed>|null  $manifest
     * @return array{
     *     valid: bool,
     *     filename: string,
     *     archive_sha256: string|null,
     *     expected_sha256: string|null,
     *     sha256_matched: bool|null,
     *     signature_valid: bool,
     *     checked_files: int,
     *     encrypted: bool,
     *     encryption_algorithm: string,
     *     errors: list<string>,
     *     manifest: array<string, mixed>|null
     * }
     */
    private function buildVerificationReport(
        bool $valid,
        string $filename,
        ?string $archiveSha256,
        ?string $expectedSha256,
        ?bool $sha256Matched,
        bool $signatureValid,
        int $checkedFiles,
        bool $encrypted,
        string $encryptionAlgorithm,
        array $errors,
        ?array $manifest,
    ): array {
        return [
            'valid' => $valid,
            'filename' => $filename,
            'archive_sha256' => $archiveSha256,
            'expected_sha256' => $expectedSha256,
            'sha256_matched' => $sha256Matched,
            'signature_valid' => $signatureValid,
            'checked_files' => $checkedFiles,
            'encrypted' => $encrypted,
            'encryption_algorithm' => $encryptionAlgorithm,
            'errors' => $errors,
            'manifest' => $manifest,
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function runWithBackupLock(callable $callback): mixed
    {
        if ($this->backupLockHeld) {
            return $callback();
        }

        $lock = Cache::lock('library_backup_operation', 120);
        if (! $lock->get()) {
            throw new RuntimeException('Operasi cadangan lain sedang berlangsung. Silakan tunggu beberapa saat.');
        }

        $this->backupLockHeld = true;

        try {
            return $callback();
        } finally {
            $this->backupLockHeld = false;
            $lock->release();
        }
    }

    private function resolveLocalDiskPath(Filesystem $disk, string $storagePath): ?string
    {
        if (! method_exists($disk, 'path')) {
            return null;
        }

        $candidate = $disk->path($storagePath);

        return is_string($candidate) && $candidate !== '' && is_file($candidate) ? $candidate : null;
    }

    public function archivePassword(): string
    {
        return trim((string) config('library.backup.archive_password', ''));
    }

    public function createTempFilePath(string $prefix): string
    {
        $privateTempDir = storage_path('app/private/temp');
        if (! is_dir($privateTempDir)) {
            @mkdir($privateTempDir, 0700, true);
        }

        $targetDir = is_dir($privateTempDir) && is_writable($privateTempDir)
            ? $privateTempDir
            : sys_get_temp_dir();

        $tempFile = tempnam($targetDir, $prefix);
        if ($tempFile === false) {
            throw new RuntimeException('Tidak dapat membuat file sementara di direktori sistem.');
        }

        return $tempFile;
    }

    /**
     * Periksa metadata header ZIP terhadap potensi Zip Bomb (jumlah entri, ukuran hasil ekstrak, dan rasio kompresi).
     */
    private function detectZipBombMetadata(ZipArchive $zip): ?string
    {
        if ($zip->numFiles > self::MAX_ARCHIVE_ENTRIES) {
            return 'Jumlah berkas di dalam arsip melebihi batas aman.';
        }

        $totalUncompressed = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! is_array($stat)) {
                continue;
            }

            $entryName = (string) ($stat['name'] ?? '');
            $uncompressed = (int) ($stat['size'] ?? 0);
            $compressed = (int) ($stat['comp_size'] ?? 0);

            if ($uncompressed < 0 || $uncompressed > self::MAX_ENTRY_UNCOMPRESSED_BYTES) {
                return "Ukuran hasil ekstrak berkas {$entryName} melebihi batas aman (potensi zip bomb).";
            }

            if ($entryName === 'manifest.json' && $uncompressed > self::MAX_MANIFEST_UNCOMPRESSED_BYTES) {
                return 'Ukuran berkas manifest.json melebihi batas aman.';
            }

            if ($uncompressed >= self::MAX_SUSPICIOUS_RATIO_MIN_BYTES
                && ($compressed <= 0 || ($uncompressed / $compressed) > self::MAX_COMPRESSION_RATIO)) {
                return "Terdeteksi rasio kompresi tidak wajar pada berkas {$entryName} (potensi zip bomb).";
            }

            $totalUncompressed += $uncompressed;
            if ($totalUncompressed > self::MAX_TOTAL_UNCOMPRESSED_BYTES) {
                return 'Total ukuran hasil ekstrak arsip melebihi batas aman (potensi zip bomb).';
            }
        }

        return null;
    }

    /**
     * Baca isi entri ZIP kecil (mis. manifest.json) secara streaming dengan batas byte ketat.
     */
    private function readZipEntryBounded(ZipArchive $zip, string $entryName, int $maxBytes): ?string
    {
        $stream = @$zip->getStream($entryName);
        if (! is_resource($stream)) {
            return null;
        }

        $buffer = '';
        $total = 0;

        try {
            while (! feof($stream)) {
                $chunk = @fread($stream, 65536);
                if ($chunk === false) {
                    return null;
                }
                if ($chunk === '') {
                    break;
                }

                $total += strlen($chunk);
                if ($total > $maxBytes) {
                    return null;
                }

                $buffer .= $chunk;
            }
        } finally {
            fclose($stream);
        }

        return $buffer !== '' ? $buffer : null;
    }

    /**
     * Hitung SHA-256 entri ZIP secara streaming dengan pembatasan ukuran ekstrak aktual (anti forged-header Zip Bomb).
     *
     * @return array{status: 'ok'|'error'|'exceeded', sha256: string|null, bytes: int, sql_markers_valid: bool}
     */
    private function hashZipEntryBounded(ZipArchive $zip, string $entryName, int $maxBytes, bool $checkSqlMarkers = false): array
    {
        $stream = @$zip->getStream($entryName);
        if (! is_resource($stream)) {
            return [
                'status' => 'error',
                'sha256' => null,
                'bytes' => 0,
                'sql_markers_valid' => false,
            ];
        }

        $hashCtx = hash_init('sha256');
        $bytes = 0;
        $headerBuffer = '';
        $tailBuffer = '';
        $headerNeeded = strlen(self::SQL_HEADER_MARKER);
        $tailWindow = strlen(self::SQL_FOOTER_MARKER) + 64;

        try {
            while (! feof($stream)) {
                $chunk = @fread($stream, 65536);
                if ($chunk === false) {
                    return [
                        'status' => 'error',
                        'sha256' => null,
                        'bytes' => $bytes,
                        'sql_markers_valid' => false,
                    ];
                }
                if ($chunk === '') {
                    break;
                }

                $chunkLen = strlen($chunk);
                $bytes += $chunkLen;
                if ($bytes > $maxBytes) {
                    return [
                        'status' => 'exceeded',
                        'sha256' => null,
                        'bytes' => $bytes,
                        'sql_markers_valid' => false,
                    ];
                }

                hash_update($hashCtx, $chunk);

                if ($checkSqlMarkers) {
                    if (strlen($headerBuffer) < $headerNeeded) {
                        $headerBuffer .= substr($chunk, 0, $headerNeeded - strlen($headerBuffer));
                    }

                    $tailBuffer .= $chunk;
                    if (strlen($tailBuffer) > $tailWindow) {
                        $tailBuffer = substr($tailBuffer, -$tailWindow);
                    }
                }
            }
        } finally {
            fclose($stream);
        }

        $sqlMarkersValid = ! $checkSqlMarkers
            || (str_starts_with($headerBuffer, self::SQL_HEADER_MARKER)
                && str_contains($tailBuffer, self::SQL_FOOTER_MARKER));

        return [
            'status' => 'ok',
            'sha256' => hash_final($hashCtx),
            'bytes' => $bytes,
            'sql_markers_valid' => $sqlMarkersValid,
        ];
    }

    public function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        $kb = $bytes / 1024;
        if ($kb < 1024) {
            return number_format($kb, 2).' KB';
        }

        $mb = $kb / 1024;

        return number_format($mb, 2).' MB';
    }
}
