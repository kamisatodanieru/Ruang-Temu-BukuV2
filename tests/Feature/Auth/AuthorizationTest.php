<?php

namespace Tests\Feature\Auth;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\Book;
use App\Models\Loan;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_guest_cannot_access_private_pages(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->get(route('admin.users.index'))->assertRedirect(route('login'));
    }

    public function test_anggota_is_forbidden_from_admin_routes(): void
    {
        $anggota = User::factory()->anggota()->create();
        $target = User::factory()->anggota()->create();

        $this->actingAs($anggota)->get(route('admin.users.index'))->assertForbidden();

        $this->actingAs($anggota)->post(route('admin.users.store'), [
            'name' => 'Petugas Baru',
            'email' => 'petugasbaru@example.com',
            'role' => RoleName::Petugas->value,
            'password' => 'SecretPassphrase123!',
            'password_confirmation' => 'SecretPassphrase123!',
        ])->assertForbidden();

        $this->actingAs($anggota)
            ->patch(route('admin.users.toggle-status', $target))
            ->assertForbidden();
    }

    public function test_petugas_is_forbidden_from_admin_user_management(): void
    {
        $petugas = User::factory()->petugas()->create();
        $target = User::factory()->anggota()->create();

        $this->actingAs($petugas)->get(route('admin.users.index'))->assertForbidden();

        $this->actingAs($petugas)->post(route('admin.users.store'), [
            'name' => 'Admin Gelap',
            'email' => 'admingelap@example.com',
            'role' => RoleName::Admin->value,
            'password' => 'SecretPassphrase123!',
            'password_confirmation' => 'SecretPassphrase123!',
        ])->assertForbidden();

        $this->actingAs($petugas)
            ->patch(route('admin.users.toggle-status', $target))
            ->assertForbidden();
    }

    public function test_admin_can_create_petugas_and_toggle_other_user_status(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->anggota()->create();

        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk();

        $createRes = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Petugas Layanan',
            'email' => 'petugas@ruangtemubuku.local',
            'email_confirmation' => 'petugas@ruangtemubuku.local',
            'role' => RoleName::Petugas->value,
        ]);

        $createRes->assertRedirect(route('admin.users.index'));
        $createRes->assertSessionHas('invitation_handoff');
        $createdPetugas = User::query()->with('role')->where('email', 'petugas@ruangtemubuku.local')->firstOrFail();
        $this->assertSame(RoleName::Petugas->value, $createdPetugas->role->name);
        $this->assertSame(UserStatus::Invited, $createdPetugas->status);

        $toggleRes = $this->actingAs($admin)->patch(route('admin.users.toggle-status', $member));
        $toggleRes->assertRedirect(route('admin.users.index'));
        $this->assertSame(UserStatus::Inactive, $member->fresh()->status);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => 'user.status_changed',
            'subject_id' => $member->id,
        ]);
    }

    public function test_admin_cannot_deactivate_own_account(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->patch(route('admin.users.toggle-status', $admin));

        $response->assertForbidden();
        $this->assertSame(UserStatus::Active, $admin->fresh()->status);
    }

    public function test_admin_is_forbidden_from_staff_loan_circulation_routes_for_segregation_of_duties(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->anggota()->create();
        $book = Book::factory()->create(['total_stock' => 3, 'available_stock' => 2]);

        $pendingLoan = Loan::factory()->create([
            'member_id' => $member->id,
            'book_id' => $book->id,
        ]);
        $returnPendingLoan = Loan::factory()->returnPending()->create([
            'member_id' => $member->id,
            'book_id' => $book->id,
        ]);

        // Admin tidak boleh mengakses rute operasional sirkulasi peminjaman/pengembalian (khusus Petugas)
        $this->actingAs($admin)->get(route('staff.loans.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('staff.loans.show', $pendingLoan))->assertForbidden();
        $this->actingAs($admin)->patch(route('staff.loans.approve', $pendingLoan))->assertForbidden();
        $this->actingAs($admin)->patch(route('staff.loans.reject', $pendingLoan), [
            'rejection_reason' => 'Ditolak langsung oleh admin',
        ])->assertForbidden();
        $this->actingAs($admin)->patch(route('staff.loans.return', $returnPendingLoan))->assertForbidden();

        // Dashboard Admin menampilkan tautan Laporan (bukan rute sirkulasi /loans) dan Laporan tetap bisa diakses
        $dashboardRes = $this->actingAs($admin)->get(route('dashboard'));
        $dashboardRes->assertOk();
        $dashboardRes->assertSee('Lihat Laporan');
        $dashboardRes->assertDontSee(route('staff.loans.index'), false);
        $dashboardRes->assertDontSee(route('staff.loans.show', $pendingLoan), false);

        $this->actingAs($admin)->get(route('admin.reports.index'))->assertOk();
    }

    public function test_member_can_update_own_profile_but_cannot_escalate_role(): void
    {
        $member = User::factory()->anggota()->create();

        $response = $this->actingAs($member)->put(route('profile.update'), [
            'name' => 'Nama Baru Anggota',
            'email' => 'namabaru@example.com',
            'current_password' => 'PasswordAman12345!',
            'role_id' => 1,
            'status' => UserStatus::Inactive->value,
        ]);

        $response->assertRedirect(route('profile.edit'));

        $member->refresh()->load('role');
        $this->assertSame('Nama Baru Anggota', $member->name);
        $this->assertSame('namabaru@example.com', $member->email);
        $this->assertSame(RoleName::Anggota->value, $member->role->name);
        $this->assertSame(UserStatus::Active, $member->status);
    }

    public function test_changing_email_requires_current_password_while_updating_name_only_does_not(): void
    {
        $member = User::factory()->anggota()->create([
            'email' => 'awal@example.com',
        ]);

        // Mengubah nama saja tanpa current_password diperbolehkan
        $resNameOnly = $this->actingAs($member)->put(route('profile.update'), [
            'name' => 'Nama Saja Diubah',
            'email' => 'awal@example.com',
        ]);
        $resNameOnly->assertRedirect(route('profile.edit'));
        $this->assertSame('Nama Saja Diubah', $member->fresh()->name);

        // Mengubah email tanpa current_password wajib ditolak tanpa membocorkan apakah email target sudah terdaftar
        $otherAdmin = User::factory()->admin()->create([
            'email' => 'rahasia.admin@example.com',
        ]);

        $resEmailNoPass = $this->actingAs($member)
            ->from(route('profile.edit'))
            ->put(route('profile.update'), [
                'name' => 'Nama Saja Diubah',
                'email' => $otherAdmin->email,
            ]);
        $resEmailNoPass->assertRedirect(route('profile.edit'));
        $resEmailNoPass->assertSessionHasErrors('current_password');
        $resEmailNoPass->assertSessionDoesntHaveErrors('email');
        $this->assertSame('awal@example.com', $member->fresh()->email);

        // Dengan current_password salah juga tidak boleh membocorkan status duplikasi email target
        $resEmailWrongPass = $this->actingAs($member)
            ->from(route('profile.edit'))
            ->put(route('profile.update'), [
                'name' => 'Nama Saja Diubah',
                'email' => $otherAdmin->email,
                'current_password' => 'SalahTotalPassword123!',
            ]);
        $resEmailWrongPass->assertRedirect(route('profile.edit'));
        $resEmailWrongPass->assertSessionHasErrors('current_password');
        $resEmailWrongPass->assertSessionDoesntHaveErrors('email');
        $this->assertSame('awal@example.com', $member->fresh()->email);
    }
}
