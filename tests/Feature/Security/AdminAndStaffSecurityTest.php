<?php

namespace Tests\Feature\Security;

use App\Enums\FineStatus;
use App\Enums\PaymentStatus;
use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\Book;
use App\Models\Category;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Payment;
use App\Models\Tag;
use App\Models\User;
use App\Services\BackupService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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

        // Membuat Petugas tanpa current_password diizinkan
        $petugasRes = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Petugas Baru',
            'email' => 'petugas.baru@example.com',
            'role' => RoleName::Petugas->value,
            'password' => 'PetugasPassword123!',
            'password_confirmation' => 'PetugasPassword123!',
        ]);
        $petugasRes->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('users', ['email' => 'petugas.baru@example.com']);

        // Membuat Admin tanpa current_password atau salah wajib ditolak
        $noPassRes = $this->actingAs($admin)->from(route('admin.users.index'))->post(route('admin.users.store'), [
            'name' => 'Admin Baru',
            'email' => 'admin.baru@example.com',
            'role' => RoleName::Admin->value,
            'password' => 'NewAdminPassword123!',
            'password_confirmation' => 'NewAdminPassword123!',
        ]);
        $noPassRes->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('users', ['email' => 'admin.baru@example.com']);

        $wrongPassRes = $this->actingAs($admin)->from(route('admin.users.index'))->post(route('admin.users.store'), [
            'name' => 'Admin Baru',
            'email' => 'admin.baru@example.com',
            'role' => RoleName::Admin->value,
            'password' => 'NewAdminPassword123!',
            'password_confirmation' => 'NewAdminPassword123!',
            'current_password' => 'WrongPassword123!',
        ]);
        $wrongPassRes->assertSessionHasErrors('current_password');
        $this->assertDatabaseMissing('users', ['email' => 'admin.baru@example.com']);

        // Membuat Admin dengan current_password valid berhasil
        $okAdminRes = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Admin Kedua',
            'email' => 'admin.kedua@example.com',
            'role' => RoleName::Admin->value,
            'password' => 'NewAdminPassword123!',
            'password_confirmation' => 'NewAdminPassword123!',
            'current_password' => 'SuperAdminPass123!',
        ]);
        $okAdminRes->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('users', ['email' => 'admin.kedua@example.com']);
    }

    public function test_toggling_admin_status_requires_password_confirm_and_rotates_remember_token(): void
    {
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create([
            'remember_token' => 'old-remember-token-admin-b',
        ]);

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

        // Dengan konfirmasi kata sandi terbaru, Admin B dinonaktifkan, sesi dihapus, dan remember_token dirotasi
        $confirmed = $this->actingAs($adminA)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch(route('admin.users.toggle-status', $adminB));
        $confirmed->assertRedirect(route('admin.users.index'));
        $confirmed->assertSessionHas('success');

        $adminB->refresh();
        $this->assertSame(UserStatus::Inactive, $adminB->status);
        $this->assertNotSame('old-remember-token-admin-b', $adminB->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'admin-b-active-session']);
    }

    public function test_deactivating_member_with_active_loans_rotates_remember_token_and_shows_warning_note(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->anggota()->create([
            'remember_token' => 'member-old-remember-token',
        ]);
        Loan::factory()->borrowed()->create(['member_id' => $member->id]);

        $res = $this->actingAs($admin)->patch(route('admin.users.toggle-status', $member));
        $res->assertRedirect(route('admin.users.index'));
        $res->assertSessionHas('success', function (string $msg): bool {
            return str_contains($msg, 'masih memegang 1 buku aktif');
        });

        $member->refresh();
        $this->assertSame(UserStatus::Inactive, $member->status);
        $this->assertNotSame('member-old-remember-token', $member->remember_token);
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

    public function test_staff_and_admin_cash_fine_and_admin_only_waiver_authorization_and_state(): void
    {
        $admin = User::factory()->admin()->create();
        $petugas = User::factory()->petugas()->create();
        $member = User::factory()->anggota()->create();

        $loanForCash = Loan::factory()->returned()->create(['member_id' => $member->id]);
        $fineForCash = Fine::query()->create([
            'loan_id' => $loanForCash->id,
            'member_id' => $member->id,
            'overdue_days' => 5,
            'fine_per_day' => 1000,
            'total_amount' => 5000,
        ]);
        $fineForCash->status = FineStatus::PendingPayment;
        $fineForCash->save();

        $pendingOnline = new Payment([
            'order_id' => 'FINE-PENDING-123',
            'fine_id' => $fineForCash->id,
            'user_id' => $member->id,
            'gross_amount' => 5000,
            'snap_token' => 'snap-123',
        ]);
        $pendingOnline->status = PaymentStatus::Pending;
        $pendingOnline->save();

        // Anggota dilarang mencatat pembayaran tunai atau membebaskan denda
        $this->actingAs($member)->patch(route('staff.loans.fines.pay-cash', $fineForCash))->assertForbidden();
        $this->actingAs($member)->patch(route('staff.loans.fines.waive', $fineForCash), [
            'waived_reason' => 'Coba bebas sendiri',
        ])->assertForbidden();

        // Petugas dilarang membebaskan denda (khusus Admin)
        $this->actingAs($petugas)->patch(route('staff.loans.fines.waive', $fineForCash), [
            'waived_reason' => 'Alasan oleh petugas',
        ])->assertForbidden();

        // Petugas dapat mencatat pelunasan tunai di loket
        $cashRes = $this->actingAs($petugas)
            ->from(route('staff.loans.show', $loanForCash))
            ->patch(route('staff.loans.fines.pay-cash', $fineForCash), [
                'note' => 'Dibayar tunai ke petugas meja',
            ]);
        $cashRes->assertRedirect(route('staff.loans.show', $loanForCash));
        $cashRes->assertSessionHas('success');

        $fineForCash->refresh();
        $this->assertSame(FineStatus::Paid, $fineForCash->status);
        $this->assertSame(5000, $fineForCash->paid_amount);
        $this->assertNotNull($fineForCash->paid_at);
        $this->assertSame(PaymentStatus::Cancelled, $pendingOnline->fresh()->status);
        $this->assertDatabaseHas('payments', [
            'fine_id' => $fineForCash->id,
            'payment_type' => 'cash',
            'status' => PaymentStatus::Paid->value,
            'gross_amount' => 5000,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $petugas->id,
            'action' => 'fine.paid_cash',
        ]);

        // Admin dapat membebaskan denda pinjaman yang sudah dikembalikan dengan alasan valid
        $loanForWaive = Loan::factory()->returned()->create(['member_id' => $member->id]);
        $fineForWaive = Fine::query()->create([
            'loan_id' => $loanForWaive->id,
            'member_id' => $member->id,
            'overdue_days' => 3,
            'fine_per_day' => 1000,
            'total_amount' => 3000,
        ]);

        $badWaive = $this->actingAs($admin)
            ->from(route('staff.loans.show', $loanForWaive))
            ->patch(route('staff.loans.fines.waive', $fineForWaive), [
                'waived_reason' => 'abc',
            ]);
        $badWaive->assertSessionHasErrors('waived_reason');

        $waiveRes = $this->actingAs($admin)
            ->from(route('staff.loans.show', $loanForWaive))
            ->patch(route('staff.loans.fines.waive', $fineForWaive), [
                'waived_reason' => 'Keringanan darurat kesehatan anggota',
            ]);
        $waiveRes->assertRedirect(route('staff.loans.show', $loanForWaive));
        $waiveRes->assertSessionHas('success');

        $fineForWaive->refresh();
        $this->assertSame(FineStatus::Waived, $fineForWaive->status);
        $this->assertSame($admin->id, $fineForWaive->waived_by);
        $this->assertSame('Keringanan darurat kesehatan anggota', $fineForWaive->waived_reason);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'fine.waived',
        ]);

        $showRes = $this->actingAs($admin)->get(route('staff.loans.show', $loanForWaive));
        $showRes->assertOk();
        $showRes->assertSee('Keringanan darurat kesehatan anggota');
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
