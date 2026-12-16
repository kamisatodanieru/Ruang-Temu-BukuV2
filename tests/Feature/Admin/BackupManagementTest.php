<?php

namespace Tests\Feature\Admin;

use App\Models\Book;
use App\Models\Category;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Services\BackupScheduleService;
use App\Services\BackupService;
use App\Services\TwoFactorService;
use App\Services\WebAuthnService;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class BackupManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_non_admin_cannot_access_backup_routes(): void
    {
        $anggota = User::factory()->anggota()->create();
        $petugas = User::factory()->petugas()->create();
        $sampleFile = 'backup-rtb-20261119-020000-abc123-db.zip';

        $this->get(route('admin.backups.index'))->assertRedirect(route('login'));
        $this->post(route('admin.backups.verify-upload'))->assertRedirect(route('login'));
        $this->put(route('admin.backups.schedule.update'))->assertRedirect(route('login'));
        $this->delete(route('admin.backups.schedule.reset'))->assertRedirect(route('login'));

        foreach ([$anggota, $petugas] as $user) {
            $this->actingAs($user)->get(route('admin.backups.index'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.backups.store'), ['type' => 'db'])->assertForbidden();
            $this->actingAs($user)->post(route('admin.backups.prune'))->assertForbidden();
            $this->actingAs($user)->put(route('admin.backups.schedule.update'))->assertForbidden();
            $this->actingAs($user)->delete(route('admin.backups.schedule.reset'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.backups.verify-upload'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.backups.verify', $sampleFile))->assertForbidden();
            $this->actingAs($user)->get(route('admin.backups.checksum', $sampleFile))->assertForbidden();
            $this->actingAs($user)->get(route('admin.backups.download', $sampleFile))->assertForbidden();
            $this->actingAs($user)->delete(route('admin.backups.destroy', $sampleFile))->assertForbidden();
        }
    }

    public function test_admin_can_create_full_and_db_backups_and_excludes_ephemeral_token_data(): void
    {
        config(['library.backup.archive_password' => '']);

        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['name' => 'Keamanan Informasi']);
        Book::factory()->create([
            'category_id' => $category->id,
            'title' => 'Panduan NIST SP 800-53',
            'cover_path' => 'covers/sample-cover.jpg',
        ]);

        Storage::disk('public')->put('covers/sample-cover.jpg', 'fake-jpeg-binary-content');

        // Masukkan data sensitif sementara di tabel ephemeral (sessions & password_reset_tokens)
        DB::table('sessions')->insert([
            'id' => 'ephemeral-session-id-secret-999',
            'user_id' => $admin->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'sensitive-session-payload-token',
            'last_activity' => time(),
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => $admin->email,
            'token' => 'secret-reset-token-xyz-987',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($admin)->post(route('admin.backups.store'));

        $response->assertRedirect(route('admin.backups.index'));
        $response->assertSessionHas('success');

        $service = app(BackupService::class);
        $backups = $service->listBackups();
        $this->assertCount(1, $backups);

        $latest = $backups[0];
        $this->assertSame('full', $latest['backup_type']);
        $this->assertSame(1, $latest['cover_files_count']);

        $report = $service->verifyBackup($latest['filename']);
        $this->assertTrue($report['valid']);
        $this->assertSame(2, $report['checked_files']); // database.sql + 1 file cover

        // Periksa isi database.sql tidak membocorkan isi tabel ephemeral
        $rawZip = Storage::disk('local')->get('backups/'.$latest['filename']);
        $tempZip = tempnam(sys_get_temp_dir(), 'rtb_test_');
        file_put_contents($tempZip, $rawZip);

        $zip = new ZipArchive;
        $zip->open($tempZip);
        $sql = (string) $zip->getFromName('database.sql');
        $cover = (string) $zip->getFromName('covers/sample-cover.jpg');
        $zip->close();
        @unlink($tempZip);

        $this->assertStringContainsString('Panduan NIST SP 800-53', $sql);
        $this->assertStringContainsString('DROP TABLE IF EXISTS `sessions`;', $sql);
        $this->assertStringNotContainsString('ephemeral-session-id-secret-999', $sql);
        $this->assertStringNotContainsString('sensitive-session-payload-token', $sql);
        $this->assertStringNotContainsString('secret-reset-token-xyz-987', $sql);
        $this->assertSame('fake-jpeg-binary-content', $cover);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.created',
        ]);
    }

    public function test_backup_encrypts_payload_with_aes_256_when_password_is_configured(): void
    {
        config(['library.backup.archive_password' => 'NistCp98StrongAes256Key!']);

        $admin = User::factory()->admin()->create();
        Storage::disk('public')->put('covers/encrypted-cover.png', 'png-image-bytes');

        $service = app(BackupService::class);
        $result = $service->createBackup('full', $admin);

        $this->assertTrue($result['encrypted']);
        $this->assertSame('AES-256', $result['manifest']['encryption_algorithm']);

        // Pastikan database.sql di dalam ZIP benar-benar terenkripsi AES-256 dan tidak bisa dibaca tanpa password
        $rawZip = Storage::disk('local')->get($result['path']);
        $tempZip = tempnam(sys_get_temp_dir(), 'rtb_aes_');
        file_put_contents($tempZip, $rawZip);

        $zip = new ZipArchive;
        $zip->open($tempZip);
        $manifestStat = $zip->statName('manifest.json');
        $stat = $zip->statName('database.sql');
        $this->assertSame(ZipArchive::EM_AES_256, $manifestStat['encryption_method'] ?? null);
        $this->assertSame(ZipArchive::EM_AES_256, $stat['encryption_method'] ?? null);
        $this->assertFalse(@$zip->getFromName('manifest.json'));
        $this->assertFalse(@$zip->getFromName('database.sql'));
        $zip->close();
        @unlink($tempZip);

        // Verifikasi integritas melalui endpoint Admin berhasil dengan password yang benar
        $verifyRes = $this->actingAs($admin)->post(route('admin.backups.verify', $result['filename']));
        $verifyRes->assertRedirect(route('admin.backups.index'));
        $verifyRes->assertSessionHas('success');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.verified',
        ]);

        // Jika password salah, verifikasi harus gagal
        config(['library.backup.archive_password' => 'WrongDecryptionKey123!']);
        $failedReport = $service->verifyBackup($result['filename']);
        $this->assertFalse($failedReport['valid']);
        $this->assertNotEmpty($failedReport['errors']);
    }

    public function test_integrity_verification_detects_tampered_sql_or_manifest_signature(): void
    {
        config(['library.backup.archive_password' => '']);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);
        $result = $service->createBackup('db', $admin);

        // Manipulasi isi database.sql di dalam arsip ZIP (simulasi data corruption / tampering)
        $rawZip = Storage::disk('local')->get($result['path']);
        $tempZip = tempnam(sys_get_temp_dir(), 'rtb_tamper_');
        file_put_contents($tempZip, $rawZip);

        $zip = new ZipArchive;
        $zip->open($tempZip);
        $zip->addFromString('database.sql', '-- RUANG TEMU BUKU SQL BACKUP DUMP -- CORRUPTED DATA');
        $zip->close();

        Storage::disk('local')->put($result['path'], file_get_contents($tempZip));
        @unlink($tempZip);

        $verifyRes = $this->actingAs($admin)->post(route('admin.backups.verify', $result['filename']));
        $verifyRes->assertRedirect(route('admin.backups.index'));
        $verifyRes->assertSessionHas('error');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.verify_failed',
        ]);
    }

    public function test_retention_policy_prunes_excess_backups(): void
    {
        config([
            'library.backup.max_backups' => 2,
            'library.backup.retention_days' => 30,
            'library.backup.archive_password' => '',
        ]);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);

        $this->travel(-3)->hours();
        $b1 = $service->createBackup('db', $admin);

        $this->travel(1)->hours();
        $b2 = $service->createBackup('db', $admin);

        $this->travel(1)->hours();
        $b3 = $service->createBackup('db', $admin);
        $this->travelBack();

        $this->assertCount(3, $service->listBackups());

        $pruneRes = $this->actingAs($admin)->post(route('admin.backups.prune'));
        $pruneRes->assertRedirect(route('admin.backups.index'));
        $pruneRes->assertSessionHas('success');

        $remaining = array_column($service->listBackups(), 'filename');
        $this->assertCount(2, $remaining);
        $this->assertContains($b3['filename'], $remaining);
        $this->assertContains($b2['filename'], $remaining);
        $this->assertNotContains($b1['filename'], $remaining);
    }

    public function test_admin_can_download_and_delete_backup_while_invalid_filenames_return_404(): void
    {
        config(['library.backup.archive_password' => '']);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);
        $result = $service->createBackup('db', $admin);

        // Tanpa konfirmasi kata sandi terbaru, download dan destroy dialihkan ke /confirm-password
        $this->actingAs($admin)
            ->get(route('admin.backups.download', $result['filename']))
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($admin)
            ->delete(route('admin.backups.destroy', $result['filename']))
            ->assertRedirect(route('password.confirm'));
        $this->assertTrue($service->backupExists($result['filename']));

        // Unduh arsip valid setelah konfirmasi kata sandi
        $confirmedSession = ['auth.password_confirmed_at' => time()];
        $downloadRes = $this->actingAs($admin)
            ->withSession($confirmedSession)
            ->get(route('admin.backups.download', $result['filename']));
        $downloadRes->assertOk();
        $downloadRes->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.downloaded',
        ]);

        // Percobaan manipulasi nama file / path traversal wajib ditolak 404
        $this->actingAs($admin)->withSession($confirmedSession)->get(route('admin.backups.download', '..%5C.env'))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.backups.verify', 'arbitrary-file.zip'))->assertNotFound();
        $this->actingAs($admin)->withSession($confirmedSession)->delete(route('admin.backups.destroy', 'arbitrary-file.zip'))->assertNotFound();

        // Hapus arsip valid setelah konfirmasi kata sandi
        $deleteRes = $this->actingAs($admin)
            ->withSession($confirmedSession)
            ->delete(route('admin.backups.destroy', $result['filename']));
        $deleteRes->assertRedirect(route('admin.backups.index'));
        $this->assertFalse($service->backupExists($result['filename']));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.deleted',
        ]);
    }

    public function test_artisan_backup_and_verify_commands_succeed(): void
    {
        config(['library.backup.archive_password' => 'CliSecretKey123!']);

        $this->artisan('app:backup', ['--type' => 'db', '--prune' => true])
            ->assertExitCode(0);

        $this->artisan('app:backup-verify')
            ->assertExitCode(0);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'backup.created',
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'backup.verified',
        ]);
    }

    public function test_admin_can_view_archive_sha256_and_download_checksum_sidecar_file(): void
    {
        config(['library.backup.archive_password' => 'ChecksumSecretKey123!']);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);
        $result = $service->createBackup('db', $admin);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['archive_sha256']);

        $backups = $service->listBackups();
        $this->assertCount(1, $backups);
        $this->assertSame($result['archive_sha256'], $backups[0]['sha256']);

        $checksumRes = $this->actingAs($admin)
            ->get(route('admin.backups.checksum', $result['filename']));

        $checksumRes->assertOk();
        $checksumRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame("{$result['archive_sha256']} *{$result['filename']}\n", $checksumRes->getContent());

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.checksum_downloaded',
        ]);
    }

    public function test_admin_can_verify_uploaded_backup_authenticity_and_detect_hash_mismatch_forged_signature_or_injected_file(): void
    {
        config(['library.backup.archive_password' => 'UploadVerifySecret123!']);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);
        $result = $service->createBackup('db', $admin);

        $rawZip = (string) Storage::disk('local')->get($result['path']);
        $expectedSha256 = $result['archive_sha256'];

        // 1. Upload arsip asli + hash SHA-256 pembanding huruf besar (simulasi Get-FileHash) -> VALID
        $validUpload = UploadedFile::fake()->createWithContent($result['filename'], $rawZip);
        $okRes = $this->actingAs($admin)->post(route('admin.backups.verify-upload'), [
            'backup_file' => $validUpload,
            'expected_sha256' => strtoupper($expectedSha256),
        ]);
        $okRes->assertRedirect(route('admin.backups.index'));
        $okRes->assertSessionHas('success');
        $okRes->assertSessionHas('verification_report', function (array $report) use ($expectedSha256): bool {
            return $report['valid'] === true
                && $report['archive_sha256'] === $expectedSha256
                && $report['sha256_matched'] === true
                && $report['signature_valid'] === true;
        });

        // 2. Upload arsip asli tetapi hash pembanding tidak cocok -> DITOLAK
        $mismatchUpload = UploadedFile::fake()->createWithContent($result['filename'], $rawZip);
        $mismatchRes = $this->actingAs($admin)->post(route('admin.backups.verify-upload'), [
            'backup_file' => $mismatchUpload,
            'expected_sha256' => str_repeat('a', 64),
        ]);
        $mismatchRes->assertRedirect(route('admin.backups.index'));
        $mismatchRes->assertSessionHas('error');
        $mismatchRes->assertSessionHas('verification_report', function (array $report): bool {
            return $report['valid'] === false
                && $report['sha256_matched'] === false
                && $report['signature_valid'] === true;
        });

        // 3. Arsip palsu buatan pihak luar (tanpa tanda tangan HMAC APP_KEY valid) -> DITOLAK
        $forgedZipPath = tempnam(sys_get_temp_dir(), 'rtb_forged_');
        $forgedSql = "-- RUANG TEMU BUKU SQL BACKUP DUMP\n-- END OF RUANG TEMU BUKU BACKUP DUMP\n";
        $forgedManifest = [
            'backup_version' => '1.0',
            'backup_type' => 'db',
            'encrypted' => false,
            'files_checksum' => [
                'database.sql' => hash('sha256', $forgedSql),
            ],
            'manifest_signature' => str_repeat('f', 64),
        ];
        $forgedZip = new ZipArchive;
        $forgedZip->open($forgedZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $forgedZip->addFromString('manifest.json', (string) json_encode($forgedManifest));
        $forgedZip->addFromString('database.sql', $forgedSql);
        $forgedZip->close();

        $forgedUpload = UploadedFile::fake()->createWithContent('forged-backup.zip', (string) file_get_contents($forgedZipPath));
        @unlink($forgedZipPath);

        $forgedRes = $this->actingAs($admin)->post(route('admin.backups.verify-upload'), [
            'backup_file' => $forgedUpload,
        ]);
        $forgedRes->assertRedirect(route('admin.backups.index'));
        $forgedRes->assertSessionHas('error');
        $forgedRes->assertSessionHas('verification_report', function (array $report): bool {
            return $report['valid'] === false
                && $report['signature_valid'] === false
                && $report['checked_files'] === 0;
        });

        // 4. Sisipkan berkas asing (injected.txt) ke dalam arsip asli -> DITOLAK
        $injectedZipPath = tempnam(sys_get_temp_dir(), 'rtb_inject_');
        file_put_contents($injectedZipPath, $rawZip);
        $injectZip = new ZipArchive;
        $injectZip->open($injectedZipPath);
        $injectZip->addFromString('injected.txt', 'untrusted-payload');
        $injectZip->close();

        $injectReport = $service->verifyArchivePath($injectedZipPath, $result['filename']);
        @unlink($injectedZipPath);

        $this->assertFalse($injectReport['valid']);
        $this->assertStringContainsString('injected.txt', implode(' ', $injectReport['errors']));
    }

    public function test_artisan_backup_verify_supports_external_path_and_expected_hash(): void
    {
        config(['library.backup.archive_password' => 'CliExternalVerify123!']);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);
        $result = $service->createBackup('db', $admin);

        $externalPath = tempnam(sys_get_temp_dir(), 'rtb_cli_ext_').'.zip';
        file_put_contents($externalPath, (string) Storage::disk('local')->get($result['path']));

        try {
            $this->artisan('app:backup-verify', [
                '--path' => $externalPath,
                '--hash' => $result['archive_sha256'],
            ])->assertExitCode(0);

            $this->artisan('app:backup-verify', [
                '--path' => $externalPath,
                '--hash' => str_repeat('0', 64),
            ])->assertExitCode(1);
        } finally {
            if (is_file($externalPath)) {
                @unlink($externalPath);
            }
        }
    }

    public function test_admin_can_update_and_reset_backup_schedule_and_scheduler_reflects_changes(): void
    {
        $admin = User::factory()->admin()->create();
        $scheduleService = app(BackupScheduleService::class);

        $indexRes = $this->actingAs($admin)->get(route('admin.backups.index'));
        $indexRes->assertOk();
        $indexRes->assertSee('Pengaturan Jadwal Otomatis');
        $indexRes->assertSee('Buat Cadangan');
        $indexRes->assertSee('Wajib Aktif');
        $indexRes->assertDontSee('Basis Data Saja');
        $indexRes->assertDontSee('Cadangan Lengkap');
        $indexRes->assertDontSee('php artisan schedule:work');
        $indexRes->assertDontSee('name="db_enabled"', false);
        $indexRes->assertDontSee('name="full_enabled"', false);
        $indexRes->assertDontSee('name="verify_enabled"', false);

        $updateRes = $this->actingAs($admin)->put(route('admin.backups.schedule.update'), [
            // Meski mencoba mengirim false / mengosongkan flag enabled, jadwal backup & verifikasi tetap wajib aktif
            'backup_enabled' => '0',
            'backup_frequency' => 'monthly',
            'backup_time' => '01:45',
            'backup_day_of_week' => 2,
            'backup_day_of_month' => 15,
            'verify_enabled' => '0',
            'verify_time' => '05:00',
            // auto_prune sengaja tidak dikirim (false)
        ]);

        $updateRes->assertRedirect(route('admin.backups.index'));
        $updateRes->assertSessionHas('success');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.schedule_updated',
        ]);

        $customSchedule = new Schedule;
        $scheduleService->registerSchedule($customSchedule);
        $events = $customSchedule->events();

        $this->assertCount(2, $events);
        $this->assertSame('45 1 15 * *', $events[0]->expression);
        $this->assertStringContainsString('app:backup --type=full', (string) $events[0]->command);
        $this->assertStringNotContainsString('--prune', (string) $events[0]->command);
        $this->assertSame('0 5 * * *', $events[1]->expression);
        $this->assertStringContainsString('app:backup-verify', (string) $events[1]->command);

        $resetRes = $this->actingAs($admin)->delete(route('admin.backups.schedule.reset'));
        $resetRes->assertRedirect(route('admin.backups.index'));
        $resetRes->assertSessionHas('success');

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.schedule_reset',
        ]);

        $defaultSchedule = new Schedule;
        $scheduleService->registerSchedule($defaultSchedule);
        $defaultEvents = $defaultSchedule->events();

        $this->assertCount(3, $defaultEvents);
        $this->assertSame('0 2 * * 0', $defaultEvents[0]->expression);
        $this->assertStringContainsString('app:backup --type=full --prune', (string) $defaultEvents[0]->command);
        $this->assertSame('0 2 * * 1,2,3,4,5,6', $defaultEvents[1]->expression);
        $this->assertStringContainsString('app:backup --type=diff --prune', (string) $defaultEvents[1]->command);
        $this->assertSame('30 2 * * *', $defaultEvents[2]->expression);
        $this->assertStringContainsString('app:backup-verify', (string) $defaultEvents[2]->command);
    }

    public function test_tampered_backup_schedule_signature_falls_back_to_defaults_and_invalid_schedule_inputs_are_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $scheduleService = app(BackupScheduleService::class);

        $scheduleService->saveSchedule([
            'auto_prune' => true,
            'backup' => ['enabled' => true, 'frequency' => 'daily', 'time' => '06:30', 'day_of_week' => 0, 'day_of_month' => 1],
            'verify' => ['enabled' => true, 'time' => '02:30'],
        ], $admin);

        $this->assertSame('06:30', $scheduleService->getSchedule()['backup']['time']);

        // Manipulasi isi berkas backup_schedule.json tanpa memperbarui tanda tangan HMAC
        $decoded = json_decode((string) Storage::disk('local')->get('backup_schedule.json'), true);
        $decoded['backup']['time'] = '23:59';
        Storage::disk('local')->put('backup_schedule.json', (string) json_encode($decoded));

        $this->assertSame('02:00', $scheduleService->getSchedule()['backup']['time']);

        // Input tidak valid harus ditolak oleh validasi whitelist
        $invalidRes = $this->actingAs($admin)
            ->from(route('admin.backups.index'))
            ->put(route('admin.backups.schedule.update'), [
                'backup_frequency' => 'every_minute',
                'backup_time' => '99:99',
                'backup_day_of_week' => 0,
                'backup_day_of_month' => 31,
                'verify_time' => '02:30',
            ]);

        $invalidRes->assertRedirect(route('admin.backups.index'));
        $invalidRes->assertSessionHasErrors(['backup_frequency', 'backup_time', 'backup_day_of_month']);
    }

    public function test_dedicated_signing_key_survives_app_key_rotation_and_rejects_forged_archives(): void
    {
        config([
            'library.backup.archive_password' => 'DedicatedKeyPass123!',
            'library.backup.signing_key' => 'dedicated-backup-signing-secret-key-01',
        ]);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);
        $result = $service->createBackup('db', $admin);

        $this->assertSame('dedicated', $result['manifest']['signing_key_scope']);
        $this->assertTrue($service->verifyBackup($result['filename'])['valid']);

        // Rotasi APP_KEY tidak membatalkan keaslian arsip yang ditandatangani BACKUP_SIGNING_KEY
        $originalAppKey = config('app.key');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('Z', 32))]);
        $this->assertTrue($service->verifyBackup($result['filename'])['valid']);

        // Mengganti BACKUP_SIGNING_KEY menyebabkan verifikasi gagal (tidak fallback ke APP_KEY untuk arsip v2.0)
        config(['library.backup.signing_key' => 'different-signing-key']);
        $failed = $service->verifyBackup($result['filename']);
        $this->assertFalse($failed['valid']);
        $this->assertFalse($failed['signature_valid']);

        config(['app.key' => $originalAppKey]);
    }

    public function test_differential_backup_packages_only_changed_covers_and_tracks_base_backup(): void
    {
        config(['library.backup.archive_password' => 'DiffSecretKey123!']);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);

        // Jika belum ada Full backup, diff otomatis fallback ke full sebagai baseline
        Storage::disk('public')->put('covers/cover-a.jpg', 'cover-a-v1');
        Storage::disk('public')->put('covers/cover-b.jpg', 'cover-b-v1');

        $firstDiffFallback = $service->createBackup('diff', $admin);
        $this->assertTrue($firstDiffFallback['fallback_from_diff']);
        $this->assertSame('full', $firstDiffFallback['backup_type']);
        $this->assertSame(2, $firstDiffFallback['cover_files_count']);

        // Ubah cover-b, tambah cover-c, hapus cover-a
        Storage::disk('public')->put('covers/cover-b.jpg', 'cover-b-v2-modified');
        Storage::disk('public')->put('covers/cover-c.jpg', 'cover-c-new');
        Storage::disk('public')->delete('covers/cover-a.jpg');

        $diffResult = $service->createBackup('diff', $admin);
        $this->assertFalse($diffResult['fallback_from_diff']);
        $this->assertSame('diff', $diffResult['backup_type']);
        $this->assertSame($firstDiffFallback['filename'], $diffResult['base_backup']);
        // Hanya cover-b (modified) dan cover-c (new) yang ikut di arsip differential
        $this->assertSame(2, $diffResult['cover_files_count']);
        $this->assertSame(['covers/cover-a.jpg'], $diffResult['manifest']['deleted_covers']);

        $report = $service->verifyBackup($diffResult['filename']);
        $this->assertTrue($report['valid']);
        $this->assertSame(3, $report['checked_files']); // database.sql + cover-b + cover-c
    }

    public function test_offsite_replication_keeps_immutable_copy_when_local_backup_is_deleted_or_pruned(): void
    {
        Storage::fake('backup_offsite');
        config([
            'library.backup.archive_password' => 'OffsiteKey123!',
            'library.backup.offsite_disk' => 'backup_offsite',
            'library.backup.offsite_directory' => 'backups',
            'library.backup.max_backups' => 1,
        ]);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);

        $b1 = $service->createBackup('full', $admin);
        $this->assertTrue($b1['offsite_replicated']);
        Storage::disk('backup_offsite')->assertExists('backups/'.$b1['filename']);
        Storage::disk('backup_offsite')->assertExists('backups/'.$b1['filename'].'.sha256');

        $this->travel(5)->minutes();
        $b2 = $service->createBackup('full', $admin);
        $this->travelBack();

        // Prune menghapus b1 dari disk lokal, namun salinan offsite tetap utuh (immutable)
        $pruned = $service->pruneOldBackups();
        $this->assertContains($b1['filename'], $pruned);
        $this->assertFalse($service->backupExists($b1['filename']));
        Storage::disk('backup_offsite')->assertExists('backups/'.$b1['filename']);

        // Penghapusan lokal via deleteBackup juga tidak menghapus salinan offsite
        $service->deleteBackup($b2['filename']);
        $this->assertFalse($service->backupExists($b2['filename']));
        Storage::disk('backup_offsite')->assertExists('backups/'.$b2['filename']);
    }

    public function test_isolated_restore_test_command_and_admin_endpoint_verify_actual_sql_restoration(): void
    {
        config(['library.backup.archive_password' => 'RestoreTestKey123!']);

        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['name' => 'Keamanan Data']);
        Book::factory()->create([
            'category_id' => $category->id,
            'title' => 'Arsitektur Pemulihan Bencana',
        ]);

        $service = app(BackupService::class);
        $result = $service->createBackup('full', $admin);

        // Jalankan via Artisan command
        $this->artisan('app:backup-restore-test', ['filename' => $result['filename']])
            ->assertExitCode(0);

        $status = $service->getLatestRestoreTestStatus();
        $this->assertIsArray($status);
        $this->assertTrue($status['valid']);
        $this->assertSame($result['filename'], $status['filename']);
        $this->assertGreaterThan(0, $status['tables_verified']);
        $this->assertGreaterThan(0, $status['total_records_verified']);

        // Jalankan via endpoint Admin UI
        $res = $this->actingAs($admin)->post(route('admin.backups.restore-test', $result['filename']));
        $res->assertRedirect(route('admin.backups.index'));
        $res->assertSessionHas('success');
        $res->assertSessionHas('restore_test_report', fn (array $r): bool => $r['valid'] === true);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'backup.restore_tested',
        ]);

        // Guard fail-closed: jika BACKUP_RESTORE_TEST_CONNECTION menunjuk ke DB produksi, harus ditolak
        config(['library.backup.restore_test_connection' => config('database.default')]);
        $this->expectException(\RuntimeException::class);
        $service->testRestore($result['filename']);
    }

    public function test_backup_alert_service_sends_notification_on_command_failure(): void
    {
        Http::fake([
            'https://alerts.example.test/*' => Http::response(['ok' => true], 200),
        ]);
        Log::shouldReceive('critical')->atLeast()->once();

        config([
            'library.backup.alert_webhook_url' => 'https://alerts.example.test/webhook',
            'library.backup.require_encryption' => true,
            'library.backup.archive_password' => '',
        ]);

        $this->artisan('app:backup', ['--type' => 'full'])
            ->assertExitCode(1);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'backup.failed',
        ]);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://alerts.example.test/webhook'
                && ($request['operation'] ?? null) === 'backup.create';
        });
    }

    public function test_verify_upload_rejects_zip_bomb_and_restore_test_masks_raw_exceptions(): void
    {
        $admin = User::factory()->admin()->create();

        // 1. Buat arsip Zip Bomb sintetis (~12 MB nol terkompresi menjadi ~12 KB -> rasio > 200x)
        $bombZipPath = tempnam(sys_get_temp_dir(), 'rtb_bomb_');
        $zip = new ZipArchive;
        $zip->open($bombZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('manifest.json', '{"backup_version":"2.0","files_checksum":{"database.sql":"abc"}}');
        $zip->addFromString('database.sql', str_repeat('0', 12 * 1024 * 1024));
        $zip->close();

        $bombUpload = UploadedFile::fake()->createWithContent('bomb.zip', (string) file_get_contents($bombZipPath));
        @unlink($bombZipPath);

        $bombRes = $this->actingAs($admin)->post(route('admin.backups.verify-upload'), [
            'backup_file' => $bombUpload,
        ]);

        $bombRes->assertRedirect(route('admin.backups.index'));
        $bombRes->assertSessionHas('error');
        $bombRes->assertSessionHas('verification_report', function (array $report): bool {
            return $report['valid'] === false
                && str_contains(strtolower(implode(' ', $report['errors'])), 'zip bomb');
        });

        // 2. Uji bahwa exception mentah saat testRestore tidak dibocorkan ke pesan flash UI
        config(['library.backup.archive_password' => 'MaskErrKey123!']);
        $realService = app(BackupService::class);
        $created = $realService->createBackup('db', $admin);

        $this->partialMock(BackupService::class, function ($mock) use ($created): void {
            $mock->shouldReceive('testRestore')
                ->once()
                ->with($created['filename'])
                ->andThrow(new \RuntimeException('SQLSTATE[HY000] internal secret path C:\\xampp\\secret.sql'));
        });

        $failRes = $this->actingAs($admin)->post(route('admin.backups.restore-test', $created['filename']));
        $failRes->assertRedirect(route('admin.backups.index'));
        $errorFlash = (string) $failRes->getSession()->get('error');
        $this->assertStringNotContainsString('SQLSTATE', $errorFlash);
        $this->assertStringNotContainsString('secret.sql', $errorFlash);
    }

    public function test_verify_archive_rejects_legacy_app_key_downgrade_missing_encryption_and_duplicate_zip_entries(): void
    {
        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);

        config([
            'library.backup.archive_password' => 'StrongArchiveSecret123!',
            'library.backup.signing_key' => 'dedicated-backup-key-001',
            'library.backup.allow_legacy_app_key_signing' => false,
            'library.backup.require_encryption' => true,
        ]);

        // 1. Arsip v2 tanpa signing_key_scope yang ditandatangani APP_KEY wajib ditolak, dan plaintext/unencrypted wajib ditolak saat require_encryption=true
        $sqlContent = "-- Ruang Temu Buku SQL Dump\nSELECT 1;\n-- Akhir dump SQL\n";
        $manifestNoScope = [
            'app_name' => 'Ruang Temu Buku',
            'backup_version' => '2.0',
            'backup_type' => 'db',
            'encrypted' => false,
            'encryption_algorithm' => 'none',
            'files_checksum' => ['database.sql' => hash('sha256', $sqlContent)],
        ];
        $sorted = $manifestNoScope;
        ksort($sorted);
        $manifestNoScope['manifest_signature'] = hash_hmac(
            'sha256',
            (string) json_encode($sorted, JSON_UNESCAPED_SLASHES),
            (string) config('app.key')
        );

        $downgradeZip = tempnam(sys_get_temp_dir(), 'rtb_downgrade_');
        $zip = new ZipArchive;
        $zip->open($downgradeZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('manifest.json', (string) json_encode($manifestNoScope));
        $zip->addFromString('database.sql', $sqlContent);
        $zip->close();

        $downgradeReport = $service->verifyArchivePath($downgradeZip);
        @unlink($downgradeZip);
        $this->assertFalse($downgradeReport['valid']);

        // Saat require_encryption=false pun, downgrade APP_KEY tetap ditolak bila allow_legacy_app_key_signing=false
        config(['library.backup.require_encryption' => false]);
        $downgradeZip2 = tempnam(sys_get_temp_dir(), 'rtb_downgrade2_');
        $zip2 = new ZipArchive;
        $zip2->open($downgradeZip2, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip2->addFromString('manifest.json', (string) json_encode($manifestNoScope));
        $zip2->addFromString('database.sql', $sqlContent);
        $zip2->close();
        $downgradeReport2 = $service->verifyArchivePath($downgradeZip2);
        @unlink($downgradeZip2);
        $this->assertFalse($downgradeReport2['valid']);
        $this->assertFalse($downgradeReport2['signature_valid']);

        // 2. Schedule tanpa signing_key_scope yang ditandatangani APP_KEY juga ditolak saat allow_legacy_app_key_signing=false
        $scheduleService = app(BackupScheduleService::class);
        $fakeSchedule = $scheduleService->defaultSchedule();
        ksort($fakeSchedule);
        $fakeSchedule['signature'] = hash_hmac(
            'sha256',
            (string) json_encode($fakeSchedule, JSON_UNESCAPED_SLASHES),
            (string) config('app.key')
        );
        Storage::disk('local')->put('backup_schedule.json', (string) json_encode($fakeSchedule));
        $loadedSchedule = $scheduleService->getSchedule();
        $this->assertNull($loadedSchedule['updated_at']);

        // 3. Arsip dengan entri ZIP duplikat wajib ditolak oleh verifyArchivePath()
        Storage::disk('public')->put('covers/dup-cover.jpg', 'valid-cover-bytes');
        $created = $service->createBackup('full', $admin);
        $storedPath = Storage::disk('local')->path('backups/'.$created['filename']);

        $dupZip = new ZipArchive;
        $this->assertTrue($dupZip->open($storedPath));
        $dupZip->setPassword('StrongArchiveSecret123!');
        $dupZip->addFromString('covers/dup-cov02.jpg', 'malicious-duplicate-cover-bytes');
        $dupZip->setEncryptionIndex($dupZip->numFiles - 1, ZipArchive::EM_AES_256);
        $dupZip->close();

        // Ubah nama entri kedua langsung di header ZIP menjadi sama persis (20 byte -> 20 byte) untuk mensimulasikan entri duplikat
        $rawZip = (string) file_get_contents($storedPath);
        file_put_contents($storedPath, str_replace('covers/dup-cov02.jpg', 'covers/dup-cover.jpg', $rawZip));

        $dupReport = $service->verifyArchivePath($storedPath, $created['filename']);
        $this->assertFalse($dupReport['valid']);
        $this->assertStringContainsString('duplikat', strtolower(implode(' ', $dupReport['errors'])));

        // 4. signingKey() fail-closed bila BACKUP_SIGNING_KEY dan APP_KEY sama-sama kosong
        $origAppKey = config('app.key');
        config([
            'library.backup.signing_key' => '',
            'app.key' => null,
        ]);
        try {
            $this->expectException(\RuntimeException::class);
            $service->signingKey();
        } finally {
            config(['app.key' => $origAppKey]);
        }
    }

    public function test_backup_and_restore_preserve_two_factor_tables_and_consistent_user_state(): void
    {
        config(['library.backup.archive_password' => 'TwoFactorBackupKey123!']);

        $admin = User::factory()->admin()->create(['password' => 'SecretPassword123!']);
        $cred = new WebAuthnCredential(['name' => 'YubiKey Admin']);
        $cred->user_id = $admin->id;
        $cred->credential_id = WebAuthnService::base64UrlEncode(random_bytes(32));
        $cred->credential_id_hash = hash('sha256', random_bytes(32));
        $cred->public_key_pem = "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEdummy\n-----END PUBLIC KEY-----\n";
        $cred->sign_count = 7;
        $cred->transports = ['usb'];
        $cred->save();

        $admin->two_factor_enabled_at = now();
        $admin->save();

        app(TwoFactorService::class)->generateRecoveryCodes($admin);

        $service = app(BackupService::class);
        $created = $service->createBackup('db', $admin);

        $this->assertSame(1, $created['manifest']['table_counts']['webauthn_credentials'] ?? null);
        $this->assertSame(8, $created['manifest']['table_counts']['two_factor_recovery_codes'] ?? null);

        $restoreTestReport = $service->testRestore($created['filename']);
        $this->assertTrue($restoreTestReport['valid']);

        // Pulihkan ke DB SQLite terisolasi kosong untuk memastikan tabel & baris 2FA ikut pulih utuh
        $restoreFile = tempnam(sys_get_temp_dir(), 'rtb_restore_2fa_');
        $this->assertIsString($restoreFile);
        try {
            config([
                'database.connections.sqlite_restore_2fa' => [
                    'driver' => 'sqlite',
                    'database' => $restoreFile,
                    'prefix' => '',
                    'foreign_key_constraints' => true,
                ],
            ]);

            $restored = $service->restoreBackup($created['filename'], 'sqlite_restore_2fa', false);
            $this->assertGreaterThanOrEqual(13, $restored['tables_restored']);

            $restoredUser = DB::connection('sqlite_restore_2fa')->table('users')->where('id', $admin->id)->first();
            $this->assertNotNull($restoredUser);
            $this->assertNotNull($restoredUser->two_factor_enabled_at);

            $restoredCreds = DB::connection('sqlite_restore_2fa')->table('webauthn_credentials')->where('user_id', $admin->id)->get();
            $this->assertCount(1, $restoredCreds);
            $this->assertSame('YubiKey Admin', $restoredCreds[0]->name);
            $this->assertSame(7, (int) $restoredCreds[0]->sign_count);

            $restoredCodes = DB::connection('sqlite_restore_2fa')->table('two_factor_recovery_codes')->where('user_id', $admin->id)->count();
            $this->assertSame(8, $restoredCodes);

            // Simulasikan reset 2FA pada database target lalu restore in-place: kredensial & recovery codes harus ikut pulih
            DB::connection('sqlite_restore_2fa')->table('webauthn_credentials')->where('user_id', $admin->id)->delete();
            DB::connection('sqlite_restore_2fa')->table('two_factor_recovery_codes')->where('user_id', $admin->id)->delete();
            DB::connection('sqlite_restore_2fa')->table('users')->where('id', $admin->id)->update(['two_factor_enabled_at' => null]);

            $this->assertSame(0, DB::connection('sqlite_restore_2fa')->table('webauthn_credentials')->where('user_id', $admin->id)->count());
            $this->assertSame(0, DB::connection('sqlite_restore_2fa')->table('two_factor_recovery_codes')->where('user_id', $admin->id)->count());

            $service->restoreBackup($created['filename'], 'sqlite_restore_2fa', false);
            $reRestoredUser = DB::connection('sqlite_restore_2fa')->table('users')->where('id', $admin->id)->first();
            $this->assertNotNull($reRestoredUser);
            $this->assertNotNull($reRestoredUser->two_factor_enabled_at);
            $this->assertSame(1, DB::connection('sqlite_restore_2fa')->table('webauthn_credentials')->where('user_id', $admin->id)->count());
            $this->assertSame(8, DB::connection('sqlite_restore_2fa')->table('two_factor_recovery_codes')->where('user_id', $admin->id)->count());
        } finally {
            DB::purge('sqlite_restore_2fa');
            @unlink($restoreFile);
        }
    }
}
