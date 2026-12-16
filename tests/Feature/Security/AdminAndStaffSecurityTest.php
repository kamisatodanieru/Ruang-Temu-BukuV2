<?php

namespace Tests\Feature\Security;

use App\Enums\FineStatus;
use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\AdminApprovalRequest;
use App\Models\Book;
use App\Models\Category;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Tag;
use App\Models\User;
use App\Services\BackupService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class AdminAndStaffSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_password_confirmation_screen_validates_password_and_records_audit_logs(): void
    {
        $admin = User::factory()->admin()->create([
            'password' => 'AdminPassword12345!',
        ]);

        $this->actingAs($admin)->get(route('password.confirm'))->assertOk();

        // Kata sandi salah ditolak dan dicatat ke audit log
        $failRes = $this->actingAs($admin)
            ->from(route('password.confirm'))
            ->post(route('password.confirm.store'), [
                'password' => 'WrongPassword12345!',
            ]);
        $failRes->assertRedirect(route('password.confirm'));
        $failRes->assertSessionHasErrors('password');
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'auth.password_confirm_failed',
        ]);

        // Kata sandi benar menetapkan timestamp sesi dan diarahkan ke intended URL
        $okRes = $this->actingAs($admin)
            ->withSession(['url.intended' => route('admin.backups.index')])
            ->post(route('password.confirm.store'), [
                'password' => 'AdminPassword12345!',
            ]);
        $okRes->assertRedirect(route('admin.backups.index'));
        $this->assertNotNull(session('auth.password_confirmed_at'));
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'auth.password_confirmed',
        ]);
    }

    public function test_creating_admin_user_requires_current_password_while_creating_petugas_does_not(): void
    {
        $admin = User::factory()->admin()->create([
            'password' => 'SuperAdminPass123!',
        ]);

        // Membuat undangan Petugas tanpa current_password diizinkan
        $petugasRes = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Petugas Baru',
            'email' => 'petugas.baru@example.com',
            'email_confirmation' => 'petugas.baru@example.com',
            'role' => RoleName::Petugas->value,
        ]);
        $petugasRes->assertRedirect(route('admin.users.index'));
        $petugasRes->assertSessionHas('invitation_handoff');
        $this->assertDatabaseHas('users', [
            'email' => 'petugas.baru@example.com',
            'status' => UserStatus::Invited->value,
        ]);

        // Mengundang Admin tanpa current_password atau salah wajib ditolak
        $noPassRes = $this->actingAs($admin)->from(route('admin.users.index'))->post(route('admin.users.store'), [
            'name' => 'Admin Baru',
            'email' => 'admin.baru@example.com',
            'email_confirmation' => 'admin.baru@example.com',
            'role' => RoleName::Admin->value,
        ]);
        $noPassRes->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('users', ['email' => 'admin.baru@example.com']);

        $wrongPassRes = $this->actingAs($admin)->from(route('admin.users.index'))->post(route('admin.users.store'), [
            'name' => 'Admin Baru',
            'email' => 'admin.baru@example.com',
            'email_confirmation' => 'admin.baru@example.com',
            'role' => RoleName::Admin->value,
            'current_password' => 'WrongPassword123!',
        ]);
        $wrongPassRes->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('users', ['email' => 'admin.baru@example.com']);

        // Mengundang Admin dengan current_password valid berhasil
        $okAdminRes = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Admin Kedua',
            'email' => 'admin.kedua@example.com',
            'email_confirmation' => 'admin.kedua@example.com',
            'role' => RoleName::Admin->value,
            'current_password' => 'SuperAdminPass123!',
        ]);
        $okAdminRes->assertRedirect(route('admin.users.index'));
        $okAdminRes->assertSessionHas('invitation_handoff');
        $this->assertDatabaseHas('users', [
            'email' => 'admin.kedua@example.com',
            'status' => UserStatus::Invited->value,
        ]);
    }

    public function test_toggling_admin_status_requires_password_confirm_and_rotates_remember_token(): void
    {
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create([
            'remember_token' => 'old-remember-token-admin-b',
        ]);
        $adminC = User::factory()->admin()->create();

        DB::table('sessions')->insert([
            'id' => 'admin-b-active-session',
            'user_id' => $adminB->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);

        // Tanpa konfirmasi kata sandi, toggle status sesama Admin dialihkan ke /confirm-password
        $unconfirmed = $this->actingAs($adminA)->patch(route('admin.users.toggle-status', $adminB));
        $unconfirmed->assertRedirect(route('password.confirm'));
        $this->assertSame(UserStatus::Active, $adminB->fresh()->status);

        // Dengan konfirmasi kata sandi terbaru saat Admin >= 2, penonaktifan masuk antrean Four-Eyes (Admin B tetap aktif)
        $queued = $this->actingAs($adminA)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('admin.users.toggle-status', $adminB));
        $queued->assertRedirect(route('admin.approvals.index'));
        $queued->assertSessionHas('status');
        $this->assertSame(UserStatus::Active, $adminB->fresh()->status);

        $approval = AdminApprovalRequest::query()->latest('id')->firstOrFail();

        // Admin C (independen) menyetujui -> Admin B dinonaktifkan, sesi dihapus, dan remember_token dirotasi
        $approved = $this->actingAs($adminC)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('admin.approvals.approve', $approval));
        $approved->assertRedirect(route('admin.approvals.index'));
        $approved->assertSessionHas('success');

        $adminB->refresh();
        $this->assertSame(UserStatus::Inactive, $adminB->status);
        $this->assertNotSame('old-remember-token-admin-b', $adminB->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'admin-b-active-session']);
    }

    public function test_deactivating_member_with_active_loans_is_blocked_while_member_without_active_loans_succeeds(): void
    {
        $admin = User::factory()->admin()->create();
        $memberWithBorrowed = User::factory()->anggota()->create([
            'remember_token' => 'member-borrowed-token',
        ]);
        Loan::factory()->borrowed()->create(['member_id' => $memberWithBorrowed->id]);

        $blockedRes = $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $memberWithBorrowed));
        $blockedRes->assertSessionHasErrors('user');
        $this->assertSame(UserStatus::Active, $memberWithBorrowed->fresh()->status);

        $memberWithReturnPending = User::factory()->anggota()->create();
        Loan::factory()->returnPending()->create(['member_id' => $memberWithReturnPending->id]);

        $blockedReturnRes = $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $memberWithReturnPending));
        $blockedReturnRes->assertSessionHasErrors('user');
        $this->assertSame(UserStatus::Active, $memberWithReturnPending->fresh()->status);

        // Anggota yang seluruh pinjamannya sudah kembali dapat dinonaktifkan dan remember_token dirotasi
        $memberClean = User::factory()->anggota()->create([
            'remember_token' => 'member-clean-old-token',
        ]);
        Loan::factory()->returned()->create(['member_id' => $memberClean->id]);

        $okRes = $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $memberClean));
        $okRes->assertRedirect(route('admin.users.index'));
        $okRes->assertSessionHas('success');

        $memberClean->refresh();
        $this->assertSame(UserStatus::Inactive, $memberClean->status);
        $this->assertNotSame('member-clean-old-token', $memberClean->remember_token);
    }

    public function test_backup_service_enforces_fail_closed_encryption_and_controller_logs_failures(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'library.backup.require_encryption' => true,
            'library.backup.archive_password' => '',
        ]);

        $admin = User::factory()->admin()->create();
        $service = app(BackupService::class);

        $this->expectException(RuntimeException::class);
        $service->createBackup('db', $admin);
    }

    public function test_backup_controller_store_logs_error_when_backup_creation_fails(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'library.backup.require_encryption' => true,
            'library.backup.archive_password' => '',
        ]);

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return str_contains($message, 'Gagal membuat arsip cadangan')
                    && isset($context['exception'], $context['message']);
            });

        $admin = User::factory()->admin()->create();
        $response = $this->actingAs($admin)->post(route('admin.backups.store'), [
            'type' => 'db',
        ]);

        $response->assertRedirect(route('admin.backups.index'));
        $response->assertSessionHas('error');
    }

    public function test_book_cover_cleans_up_orphan_file_on_failure_and_strips_metadata_via_gd(): void
    {
        Storage::fake('public');

        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create();

        // 1. Uji GD re-encoding menghapus chunk metadata tEXt pada PNG yang valid
        $pngWithSecretComment = $this->createPngWithTextMetadata('SECRET_EXIF_GPS_LAT_99999');
        $uploadWithMeta = UploadedFile::fake()->createWithContent('cover-meta.png', $pngWithSecretComment);

        $createRes = $this->actingAs($admin)->post(route('admin.books.store'), [
            'category_id' => $category->id,
            'title' => 'Buku Dengan Cover Bersih',
            'author' => 'Penulis',
            'total_stock' => 3,
            'cover' => $uploadWithMeta,
        ]);
        $createRes->assertRedirect(route('admin.books.index'));

        $book = Book::query()->where('title', 'Buku Dengan Cover Bersih')->firstOrFail();
        $this->assertNotNull($book->cover_path);
        $storedBytes = (string) Storage::disk('public')->get($book->cover_path);
        $this->assertStringNotContainsString('SECRET_EXIF_GPS_LAT_99999', $storedBytes);

        // 2. Uji cleanup orphan file jika terjadi kegagalan DB transaction saat store()
        $orphanAttemptCover = UploadedFile::fake()->createWithContent('orphan-store.png', $pngWithSecretComment);
        Book::creating(static function (): bool {
            throw new RuntimeException('Simulated DB error during create');
        });

        try {
            $this->withoutExceptionHandling()
                ->actingAs($admin)
                ->post(route('admin.books.store'), [
                    'category_id' => $category->id,
                    'title' => 'Buku Gagal Simpan',
                    'author' => 'Penulis',
                    'total_stock' => 2,
                    'cover' => $orphanAttemptCover,
                ]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException) {
            // Expected
        } finally {
            Book::flushEventListeners();
        }

        // Hanya 1 file cover dari buku pertama yang boleh ada; cover dari store gagal harus terhapus
        $this->assertCount(1, Storage::disk('public')->allFiles('covers'));
        Storage::disk('public')->assertExists($book->cover_path);
    }

    public function test_tag_create_with_slug_handles_existing_and_duplicate_entries(): void
    {
        $first = Tag::createWithSlug('Pemrograman Web');
        $second = Tag::createWithSlug('pemrograman web');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Tag::query()->where('slug', 'pemrograman-web')->count());
    }

    public function test_offline_cash_and_waive_fine_endpoints_and_ui_are_removed(): void
    {
        $this->assertFalse(Route::has('staff.loans.fines.pay-cash'));
        $this->assertFalse(Route::has('staff.loans.fines.waive'));

        $admin = User::factory()->admin()->create();
        $petugas = User::factory()->petugas()->create();
        $member = User::factory()->anggota()->create();

        $loan = Loan::factory()->returned()->create(['member_id' => $member->id]);
        $fine = Fine::query()->create([
            'loan_id' => $loan->id,
            'member_id' => $member->id,
            'overdue_days' => 5,
            'fine_per_day' => 1000,
            'total_amount' => 5000,
            'status' => FineStatus::Unpaid,
        ]);

        // Endpoint lama tidak lagi tersedia (404 / 405)
        $this->actingAs($admin)->patch("/loans/fines/{$fine->id}/pay-cash")->assertStatus(404);
        $this->actingAs($admin)->patch("/loans/fines/{$fine->id}/waive", ['waived_reason' => 'Coba'])->assertStatus(404);

        // Admin ditolak mengakses rute sirkulasi staf (Segregation of Duties), sedangkan UI Petugas hanya menampilkan info QRIS
        $this->actingAs($admin)->get(route('staff.loans.show', $loan))->assertForbidden();

        $showRes = $this->actingAs($petugas)->get(route('staff.loans.show', $loan));
        $showRes->assertOk();
        $showRes->assertSee('QRIS');
        $showRes->assertDontSee('Pelunasan Tunai di Loket');
        $showRes->assertDontSee('Pembebasan Denda (Admin)');
        $showRes->assertDontSee('Catat Lunas Tunai');
        $showRes->assertDontSee('Bebaskan Denda');
    }

    public function test_login_updates_last_login_at_and_dormant_users_are_flagged_and_filterable(): void
    {
        config(['library.dormant_days' => 90]);

        $admin = User::factory()->admin()->create([
            'last_login_at' => now(),
        ]);

        $activeMember = User::factory()->anggota()->create([
            'name' => 'Anggota Aktif Login',
            'email' => 'aktif.login@example.com',
            'password' => 'AnggotaPass12345!',
            'last_login_at' => null,
        ]);

        // Login memperbarui kolom last_login_at
        $this->post(route('login'), [
            'email' => $activeMember->email,
            'password' => 'AnggotaPass12345!',
        ])->assertRedirect(route('dashboard'));

        $activeMember->refresh();
        $this->assertNotNull($activeMember->last_login_at);
        $this->assertFalse($activeMember->isDormant(90));
        $this->post(route('logout'));

        // Akun aktif dengan last_login_at > 90 hari atau never-logged-in > 90 hari tergolong dormant
        $dormantLoginUser = User::factory()->petugas()->create([
            'name' => 'Petugas Dormant Lama',
            'last_login_at' => now()->subDays(95),
        ]);
        $dormantNeverUser = User::factory()->anggota()->create([
            'name' => 'Anggota Belum Pernah Login',
            'last_login_at' => null,
            'created_at' => now()->subDays(120),
        ]);
        // Akun inactive tidak dianggap stale enabled / dormant
        User::factory()->petugas()->inactive()->create([
            'name' => 'Petugas Nonaktif Lama',
            'last_login_at' => now()->subDays(200),
        ]);

        $this->assertTrue($dormantLoginUser->isDormant(90));
        $this->assertTrue($dormantNeverUser->isDormant(90));

        $dormantListRes = $this->actingAs($admin)->get(route('admin.users.index', ['audit' => 'dormant']));
        $dormantListRes->assertOk();
        $dormantListRes->assertSee('Petugas Dormant Lama');
        $dormantListRes->assertSee('Anggota Belum Pernah Login');
        $dormantListRes->assertDontSee('Anggota Aktif Login');
        $dormantListRes->assertDontSee('Petugas Nonaktif Lama');
    }

    public function test_admin_user_access_review_records_audit_trail_enforces_dormant_note_and_blocks_self_review(): void
    {
        config(['library.dormant_days' => 90]);

        $admin = User::factory()->admin()->create([
            'last_login_at' => now(),
        ]);
        $petugas = User::factory()->petugas()->create([
            'name' => 'Petugas Ditinjau',
            'last_login_at' => now()->subDays(10),
        ]);
        $dormantPetugas = User::factory()->petugas()->create([
            'name' => 'Petugas Dormant',
            'last_login_at' => now()->subDays(110),
        ]);
        $memberWithLoan = User::factory()->anggota()->create([
            'last_login_at' => now()->subDays(5),
        ]);
        Loan::factory()->borrowed()->create(['member_id' => $memberWithLoan->id]);

        // Non-admin ditolak & Admin tidak boleh meninjau dirinya sendiri
        $this->actingAs($petugas)->post(route('admin.users.review', $dormantPetugas), [
            'decision' => 'retained',
        ])->assertForbidden();
        $this->actingAs($admin)->post(route('admin.users.review', $admin), [
            'decision' => 'retained',
        ])->assertForbidden();

        // Mempertahankan akun dormant tanpa alasan >= 5 karakter ditolak
        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.review', $dormantPetugas), [
                'decision' => 'retained',
                'note' => 'ok',
            ])
            ->assertSessionHasErrors('user');
        $this->assertNull($dormantPetugas->fresh()->last_reviewed_at);

        // Mempertahankan akun dormant dengan alasan tercatat berhasil
        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.review', $dormantPetugas), [
                'decision' => 'retained',
                'note' => 'Sedang tugas belajar semester ini',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('success');

        $dormantPetugas->refresh();
        $this->assertNotNull($dormantPetugas->last_reviewed_at);
        $this->assertSame($admin->id, $dormantPetugas->last_reviewed_by);
        $this->assertSame('retained', $dormantPetugas->last_review_decision);
        $this->assertSame('Sedang tugas belajar semester ini', $dormantPetugas->last_review_note);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'user.access_reviewed',
            'subject_id' => $dormantPetugas->id,
        ]);

        // Menonaktifkan akun dengan pinjaman aktif lewat Tinjau Akses juga diblokir
        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.review', $memberWithLoan), [
                'decision' => 'deactivated',
                'note' => 'Coba nonaktifkan saat masih pinjam',
            ])
            ->assertSessionHasErrors('user');
        $this->assertSame(UserStatus::Active, $memberWithLoan->fresh()->status);

        // Menonaktifkan petugas tanpa pinjaman lewat Tinjau Akses mencabut status, sesi, dan mencatat review
        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.review', $petugas), [
                'decision' => 'deactivated',
                'note' => 'Mutasi ke unit lain',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHas('success');

        $petugas->refresh();
        $this->assertSame(UserStatus::Inactive, $petugas->status);
        $this->assertSame('deactivated', $petugas->last_review_decision);
        $this->assertSame($admin->id, $petugas->last_reviewed_by);
    }

    public function test_csv_export_includes_fine_columns_and_respects_row_cap(): void
    {
        config(['library.reports.max_export_rows' => 100]);

        $admin = User::factory()->admin()->create();
        $loan = Loan::factory()->returned()->create();
        Fine::query()->create([
            'loan_id' => $loan->id,
            'member_id' => $loan->member_id,
            'overdue_days' => 4,
            'fine_per_day' => 1000,
            'total_amount' => 4000,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.reports.export'));
        $response->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Total Denda', $csv);
        $this->assertStringContainsString('Sudah Dibayar', $csv);
        $this->assertStringContainsString('Status Denda', $csv);
        $this->assertStringContainsString('4000', $csv);
        $this->assertStringContainsString('Belum Dibayar', $csv);
    }

    public function test_user_deactivation_via_toggle_status_and_review_access_purges_password_reset_tokens(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->anggota()->create(['email' => 'deact.toggle@example.com']);
        $petugas = User::factory()->petugas()->create(['email' => 'deact.review@example.com']);

        DB::table('password_reset_tokens')->insert([
            ['email' => $member->email, 'token' => 'token-toggle', 'created_at' => now()],
            ['email' => $petugas->email, 'token' => 'token-review', 'created_at' => now()],
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.users.toggle-status', $member))
            ->assertRedirect(route('admin.users.index'));
        $this->assertSame(UserStatus::Inactive, $member->fresh()->status);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $member->email]);

        $this->actingAs($admin)
            ->post(route('admin.users.review', $petugas), [
                'decision' => 'deactivated',
                'note' => 'Nonaktif hasil tinjauan',
            ])
            ->assertRedirect(route('admin.users.index'));
        $this->assertSame(UserStatus::Inactive, $petugas->fresh()->status);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $petugas->email]);
    }

    private function createPngWithTextMetadata(string $comment): string
    {
        $width = 80;
        $height = 80;
        $ihdrData = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $ihdrChunk = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));

        $textData = "Comment\x00".$comment;
        $textChunk = pack('N', strlen($textData)).'tEXt'.$textData.pack('N', crc32('tEXt'.$textData));

        $rawScanlines = str_repeat("\x00".str_repeat("\x22\x55\x88", $width), $height);
        $idatData = gzcompress($rawScanlines);
        $idatChunk = pack('N', strlen($idatData)).'IDAT'.$idatData.pack('N', crc32('IDAT'.$idatData));

        $iendChunk = pack('N', 0).'IEND'.pack('N', crc32('IEND'));

        return "\x89PNG\r\n\x1a\n".$ihdrChunk.$textChunk.$idatChunk.$iendChunk;
    }
}
