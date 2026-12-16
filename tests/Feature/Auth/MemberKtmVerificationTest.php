<?php

namespace Tests\Feature\Auth;

use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\Book;
use App\Models\Category;
use App\Models\Loan;
use App\Models\User;
use App\Services\LoanService;
use App\Services\MemberVerificationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MemberKtmVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_duplicate_identity_number_with_different_spacing_or_case_is_rejected(): void
    {
        $this->post(route('register'), [
            'name' => 'Anggota Pertama',
            'email' => 'pertama@example.com',
            'identity_number' => 'NIM-2301 0045',
            'password' => 'StrongPassphrase123!',
            'password_confirmation' => 'StrongPassphrase123!',
        ])->assertRedirect(route('login'));

        $this->from(route('register'))
            ->post(route('register'), [
                'name' => 'Anggota Dummy',
                'email' => 'kedua@example.com',
                'identity_number' => 'nim23010045',
                'password' => 'StrongPassphrase123!',
                'password_confirmation' => 'StrongPassphrase123!',
            ])
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('identity_number');

        $this->assertDatabaseMissing('users', ['email' => 'kedua@example.com']);
    }

    public function test_unverified_member_can_login_and_upload_ktm_but_is_blocked_from_borrowing(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $category = Category::query()->create(['name' => 'Fiksi', 'slug' => 'fiksi']);
        $book = Book::factory()->create([
            'category_id' => $category->id,
            'title' => 'Buku Uji Verifikasi',
            'author' => 'Penulis Uji',
            'total_stock' => 5,
            'available_stock' => 5,
        ]);

        $member = User::factory()->anggota()->pendingVerification()->create([
            'email' => 'pending.member@example.com',
            'password' => 'MemberPassphrase123!',
            'identity_masked' => '2301****99',
        ]);

        // Bisa login untuk mengakses halaman verifikasi KTM
        $this->post(route('login'), [
            'email' => 'pending.member@example.com',
            'password' => 'MemberPassphrase123!',
        ])->assertRedirect(route('dashboard'));

        $this->actingAs($member)->get(route('member.verification.show'))->assertOk();

        // Diblokir oleh middleware dari mengajukan peminjaman
        $this->actingAs($member)
            ->post(route('member.loans.store'), ['book_id' => $book->id])
            ->assertRedirect(route('member.verification.show'));

        // Diblokir juga di level LoanService (defense-in-depth)
        try {
            app(LoanService::class)->createLoanRequest($member, $book->id);
            $this->fail('LoanService seharusnya menolak anggota yang belum terverifikasi.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('loan', $e->errors());
        }

        // Upload foto KTM disimpan di disk privat `local`, bukan `public`
        $this->actingAs($member)
            ->post(route('member.verification.upload'), [
                'ktm_photo' => UploadedFile::fake()->image('ktm.png', 640, 400),
            ])
            ->assertRedirect(route('member.verification.show'));

        $member->refresh();
        $this->assertNotNull($member->ktm_photo_path);
        $this->assertStringStartsWith('ktm/', $member->ktm_photo_path);
        $this->assertStringEndsWith('.jpg', $member->ktm_photo_path);
        $this->assertSame(1, (int) $member->ktm_upload_attempts);
        Storage::disk('local')->assertExists($member->ktm_photo_path);
        Storage::disk('public')->assertMissing($member->ktm_photo_path);
    }

    public function test_only_petugas_can_view_ktm_and_approve_which_deletes_ktm_file_permanently(): void
    {
        Storage::fake('local');

        $category = Category::query()->create(['name' => 'Teknologi', 'slug' => 'teknologi']);
        $book = Book::factory()->create([
            'category_id' => $category->id,
            'title' => 'Arsitektur Keamanan',
            'author' => 'Penulis Keamanan',
            'total_stock' => 3,
            'available_stock' => 3,
        ]);

        $member = User::factory()->anggota()->pendingVerification()->create([
            'identity_masked' => '2301****88',
        ]);
        $otherMember = User::factory()->anggota()->create();
        $admin = User::factory()->admin()->create();
        $petugas = User::factory()->petugas()->create();

        // Guest dilarang mengakses halaman verifikasi staf
        $this->get(route('staff.verifications.ktm', $member))->assertRedirect(route('login'));

        $this->actingAs($member)
            ->post(route('member.verification.upload'), [
                'ktm_photo' => UploadedFile::fake()->image('ktm.jpg', 500, 320),
            ])
            ->assertRedirect(route('member.verification.show'));

        $ktmPath = $member->fresh()->ktm_photo_path;
        $this->assertNotNull($ktmPath);
        Storage::disk('local')->assertExists($ktmPath);

        // Anggota lain dan admin dilarang mengakses foto KTM maupun approve (Segregation of Duties)
        $this->actingAs($otherMember)->get(route('staff.verifications.ktm', $member))->assertForbidden();
        $this->actingAs($admin)->get(route('staff.verifications.ktm', $member))->assertForbidden();
        $this->actingAs($admin)->patch(route('staff.verifications.approve', $member))->assertForbidden();

        // Petugas bisa membuka foto KTM privat dengan header no-store & nosniff serta audit log
        $ktmRes = $this->actingAs($petugas)->get(route('staff.verifications.ktm', $member));
        $ktmRes->assertOk();
        $ktmRes->assertHeader('Content-Type', 'image/jpeg');
        $ktmRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $ktmRes->headers->get('Cache-Control'));

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $petugas->id,
            'action' => ActivityLog::ACTION_MEMBER_KTM_VIEWED,
            'subject_id' => $member->id,
        ]);

        // Petugas menyetujui -> status Active, file KTM langsung terhapus permanen, anggota bisa meminjam
        $this->actingAs($petugas)
            ->patch(route('staff.verifications.approve', $member))
            ->assertRedirect(route('staff.verifications.index'));

        $member->refresh();
        $this->assertSame(UserStatus::Active, $member->status);
        $this->assertNotNull($member->member_verified_at);
        $this->assertSame($petugas->id, $member->member_verified_by);
        $this->assertNull($member->ktm_photo_path);
        Storage::disk('local')->assertMissing($ktmPath);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $petugas->id,
            'action' => ActivityLog::ACTION_MEMBER_VERIFIED,
            'subject_id' => $member->id,
        ]);

        // Sekarang anggota bisa meminjam buku
        $this->actingAs($member)
            ->post(route('member.loans.store'), ['book_id' => $book->id])
            ->assertRedirect();

        $this->assertSame(1, Loan::query()->where('member_id', $member->id)->count());
    }

    public function test_rejection_deletes_old_ktm_and_enforces_max_upload_attempts(): void
    {
        Storage::fake('local');
        config(['library.member_verification.max_upload_attempts' => 2]);

        $member = User::factory()->anggota()->pendingVerification()->create();
        $petugas = User::factory()->petugas()->create();

        // Upload ke-1
        $this->actingAs($member)
            ->post(route('member.verification.upload'), [
                'ktm_photo' => UploadedFile::fake()->image('ktm1.jpg', 400, 260),
            ])->assertRedirect(route('member.verification.show'));

        $firstPath = $member->fresh()->ktm_photo_path;
        Storage::disk('local')->assertExists($firstPath);

        // Tolak oleh Petugas -> file ke-1 dihapus
        $this->actingAs($petugas)
            ->patch(route('staff.verifications.reject', $member), [
                'reason' => 'Foto KTM terlalu buram dan tidak terbaca.',
            ])
            ->assertRedirect(route('staff.verifications.index'));

        $member->refresh();
        $this->assertSame(UserStatus::PendingVerification, $member->status);
        $this->assertNull($member->ktm_photo_path);
        $this->assertSame('Foto KTM terlalu buram dan tidak terbaca.', $member->verification_rejection_reason);
        Storage::disk('local')->assertMissing($firstPath);

        // Upload ke-2 (masih diizinkan)
        $this->actingAs($member)
            ->post(route('member.verification.upload'), [
                'ktm_photo' => UploadedFile::fake()->image('ktm2.jpg', 500, 320),
            ])->assertRedirect(route('member.verification.show'));

        // Upload ke-3 ditolak karena max_upload_attempts = 2
        $this->actingAs($member)
            ->post(route('member.verification.upload'), [
                'ktm_photo' => UploadedFile::fake()->image('ktm3.jpg', 500, 320),
            ])
            ->assertSessionHasErrors('ktm_photo');
    }

    public function test_prune_unverified_members_removes_stale_accounts_and_ktm_files(): void
    {
        Storage::fake('local');

        $stalePath = 'ktm/stale-member.jpg';
        Storage::disk('local')->put($stalePath, 'dummy-bytes');

        $staleMember = User::factory()->anggota()->pendingVerification()->create([
            'ktm_photo_path' => $stalePath,
        ]);
        User::query()->whereKey($staleMember->id)->update([
            'created_at' => now()->subDays(10),
        ]);

        $recentMember = User::factory()->anggota()->pendingVerification()->create();
        $verifiedMember = User::factory()->anggota()->create();
        User::query()->whereKey($verifiedMember->id)->update([
            'created_at' => now()->subDays(30),
        ]);

        $this->artisan('app:prune-unverified-members')
            ->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $staleMember->id]);
        Storage::disk('local')->assertMissing($stalePath);
        $this->assertDatabaseHas('users', ['id' => $recentMember->id]);
        $this->assertDatabaseHas('users', ['id' => $verifiedMember->id]);
    }

    public function test_unicode_ignorable_email_characters_are_rejected_on_login_and_register(): void
    {
        // U+034F COMBINING GRAPHEME JOINER & U+200B ZERO WIDTH SPACE
        $poisonedEmail = "member\u{034F}@example.com";
        $zwspEmail = "member\u{200B}@example.com";

        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $poisonedEmail,
                'password' => 'StrongPassphrase123!',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->from(route('register'))
            ->post(route('register'), [
                'name' => 'Unicode Test',
                'email' => $zwspEmail,
                'identity_number' => '2301018888',
                'password' => 'StrongPassphrase123!',
                'password_confirmation' => 'StrongPassphrase123!',
            ])
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('email');
    }

    public function test_admin_cannot_activate_pending_verification_member_via_toggle_and_deactivation_deletes_ktm_file(): void
    {
        Storage::fake('local');

        $admin = User::factory()->admin()->create();
        $member = User::factory()->anggota()->pendingVerification()->create();

        $this->actingAs($member)
            ->post(route('member.verification.upload'), [
                'ktm_photo' => UploadedFile::fake()->image('ktm.jpg', 500, 320),
            ])
            ->assertRedirect(route('member.verification.show'));

        $ktmPath = $member->fresh()->ktm_photo_path;
        $this->assertNotNull($ktmPath);
        Storage::disk('local')->assertExists($ktmPath);

        // Admin tidak boleh mengaktifkan akun pending_verification lewat toggleStatus (Segregation of Duties)
        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $member))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('user');

        $this->assertSame(UserStatus::PendingVerification, $member->fresh()->status);
        Storage::disk('local')->assertExists($ktmPath);

        // Jika Admin menonaktifkan akun pending_verification lewat reviewAccess, file KTM privat harus ikut terhapus
        $this->actingAs($admin)
            ->post(route('admin.users.review', $member), [
                'decision' => 'deactivated',
                'note' => 'Akun ditolak pada tinjauan akses',
            ])
            ->assertRedirect(route('admin.users.index'));

        $member->refresh();
        $this->assertSame(UserStatus::Inactive, $member->status);
        $this->assertNull($member->ktm_photo_path);
        Storage::disk('local')->assertMissing($ktmPath);
    }

    public function test_prune_unverified_members_deletes_only_stale_unverified_members_and_preserves_verified_ones(): void
    {
        Storage::fake('local');

        $stale = User::factory()->anggota()->pendingVerification()->create([
            'created_at' => now()->subDays(10),
        ]);
        $staleKtm = 'ktm/stale-member.jpg';
        Storage::disk('local')->put($staleKtm, 'stale-bytes');
        $stale->ktm_photo_path = $staleKtm;
        $stale->save();

        $verified = User::factory()->anggota()->create([
            'created_at' => now()->subDays(10),
        ]);

        $deleted = app(MemberVerificationService::class)->pruneUnverifiedMembers(7);

        $this->assertSame(1, $deleted);
        $this->assertDatabaseMissing('users', ['id' => $stale->id]);
        Storage::disk('local')->assertMissing($staleKtm);
        $this->assertDatabaseHas('users', ['id' => $verified->id]);
    }
}
