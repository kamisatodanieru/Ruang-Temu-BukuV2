<?php

namespace Tests\Feature\Admin;

use App\Enums\AdminApprovalAction;
use App\Enums\AdminApprovalStatus;
use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\AdminApprovalRequest;
use App\Models\User;
use App\Models\WebAuthnCredential;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminFourEyesApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_single_active_admin_invites_second_admin_directly_without_deadlock(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'AdminPass12345!']);

        $res = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Admin Kedua',
            'email' => 'admin2@example.com',
            'email_confirmation' => 'admin2@example.com',
            'role' => RoleName::Admin->value,
            'current_password' => 'AdminPass12345!',
        ]);

        $res->assertRedirect(route('admin.users.index'));
        $res->assertSessionHas('invitation_handoff');
        $this->assertDatabaseHas('users', [
            'email' => 'admin2@example.com',
            'status' => UserStatus::Invited->value,
        ]);
        $this->assertDatabaseCount('admin_approval_requests', 0);
    }

    public function test_two_active_admins_require_four_eyes_for_inviting_third_admin_and_block_self_approval(): void
    {
        $adminA = User::factory()->admin()->create(['password' => 'AdminAPass12345!']);
        $adminB = User::factory()->admin()->create(['password' => 'AdminBPass12345!']);
        $petugas = User::factory()->petugas()->create();

        // Maker (Admin A) mengajukan undangan Admin ke-3
        $reqRes = $this->actingAs($adminA)->post(route('admin.users.store'), [
            'name' => 'Admin Ketiga',
            'email' => 'admin3@example.com',
            'email_confirmation' => 'admin3@example.com',
            'role' => RoleName::Admin->value,
            'current_password' => 'AdminAPass12345!',
        ]);

        $reqRes->assertRedirect(route('admin.approvals.index'));
        $this->assertDatabaseMissing('users', ['email' => 'admin3@example.com']);

        $approval = AdminApprovalRequest::query()->firstOrFail();
        $this->assertSame(AdminApprovalAction::InviteAdmin, $approval->action);
        $this->assertSame(AdminApprovalStatus::Pending, $approval->status);
        $this->assertSame($adminA->id, $approval->maker_id);

        // Non-admin dan Maker tidak boleh menyetujui atau menolak
        $this->actingAs($petugas)->get(route('admin.approvals.index'))->assertForbidden();
        $this->actingAs($petugas)->patch(route('admin.approvals.approve', $approval))->assertForbidden();
        $this->actingAs($adminA)->patch(route('admin.approvals.approve', $approval))->assertForbidden();
        $this->actingAs($adminA)->patch(route('admin.approvals.reject', $approval), [
            'decision_note' => 'Self reject test',
        ])->assertForbidden();

        // Admin B (Checker) wajib konfirmasi password terlebih dahulu
        $this->actingAs($adminB)
            ->patch(route('admin.approvals.approve', $approval))
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($adminB)
            ->post(route('password.confirm.store'), ['password' => 'AdminBPass12345!']);

        $approveRes = $this->actingAs($adminB)
            ->patch(route('admin.approvals.approve', $approval));

        $approveRes->assertRedirect(route('admin.approvals.index'));
        $approveRes->assertSessionHas('invitation_handoff');

        $approval->refresh();
        $this->assertSame(AdminApprovalStatus::Approved, $approval->status);
        $this->assertSame($adminB->id, $approval->checker_id);
        $this->assertDatabaseHas('users', [
            'email' => 'admin3@example.com',
            'status' => UserStatus::Invited->value,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $adminB->id,
            'action' => ActivityLog::ACTION_ADMIN_APPROVAL_APPROVED,
            'subject_id' => $approval->id,
        ]);
    }

    public function test_reset_admin_2fa_uses_four_eyes_and_blocks_both_maker_and_target_admin(): void
    {
        $adminA = User::factory()->admin()->create(['password' => 'AdminAPass12345!']);
        $adminB = User::factory()->admin()->create([
            'password' => 'AdminBPass12345!',
            'two_factor_enabled_at' => now(),
        ]);
        $adminC = User::factory()->admin()->create(['password' => 'AdminCPass12345!']);

        $credential = new WebAuthnCredential([
            'name' => 'Admin B Key',
        ]);
        $credential->user_id = $adminB->id;
        $credential->credential_id = base64_encode('admin-b-cred');
        $credential->credential_id_hash = hash('sha256', 'admin-b-cred');
        $credential->public_key_pem = "-----BEGIN PUBLIC KEY-----\nTEST\n-----END PUBLIC KEY-----";
        $credential->sign_count = 1;
        $credential->save();

        // Admin A meminta reset 2FA milik Admin B (konfirmasi password dulu)
        $this->actingAs($adminA)
            ->post(route('password.confirm.store'), ['password' => 'AdminAPass12345!']);

        $this->actingAs($adminA)
            ->delete(route('admin.users.reset-two-factor', $adminB))
            ->assertRedirect(route('admin.approvals.index'));

        $approval = AdminApprovalRequest::query()->firstOrFail();
        $this->assertSame(AdminApprovalAction::ResetAdminTwoFactor, $approval->action);
        $this->assertSame($adminB->id, $approval->target_user_id);

        // 2FA Admin B tetap aktif selama belum disetujui Admin ke-3
        $this->assertTrue($adminB->fresh()->hasTwoFactorEnabled());

        // Maker (Admin A) maupun Target (Admin B) dilarang menyetujui
        $this->actingAs($adminA)->patch(route('admin.approvals.approve', $approval))->assertForbidden();
        $this->actingAs($adminB)->patch(route('admin.approvals.approve', $approval))->assertForbidden();

        // Admin C (independen) menyetujui
        $this->actingAs($adminC)
            ->post(route('password.confirm.store'), ['password' => 'AdminCPass12345!']);

        $this->actingAs($adminC)
            ->patch(route('admin.approvals.approve', $approval))
            ->assertRedirect(route('admin.approvals.index'));

        $this->assertFalse($adminB->fresh()->hasTwoFactorEnabled());
        $this->assertDatabaseCount('webauthn_credentials', 0);
    }

    public function test_maker_can_cancel_and_expired_approval_cannot_be_approved(): void
    {
        $adminA = User::factory()->admin()->create(['password' => 'AdminAPass12345!']);
        $adminB = User::factory()->admin()->create(['password' => 'AdminBPass12345!']);

        // 1. Maker bisa membatalkan pengajuan miliknya
        $this->actingAs($adminA)->post(route('admin.users.store'), [
            'name' => 'Cancel Admin',
            'email' => 'cancel.admin@example.com',
            'email_confirmation' => 'cancel.admin@example.com',
            'role' => RoleName::Admin->value,
            'current_password' => 'AdminAPass12345!',
        ])->assertRedirect(route('admin.approvals.index'));

        $first = AdminApprovalRequest::query()->firstOrFail();
        $this->actingAs($adminB)->delete(route('admin.approvals.cancel', $first))->assertForbidden();
        $this->actingAs($adminA)->delete(route('admin.approvals.cancel', $first))->assertRedirect(route('admin.approvals.index'));
        $this->assertSame(AdminApprovalStatus::Cancelled, $first->fresh()->status);

        // 2. Pengajuan yang kedaluwarsa otomatis berstatus Expired saat dicoba disetujui
        $this->actingAs($adminA)->post(route('admin.users.store'), [
            'name' => 'Expired Admin',
            'email' => 'expired.admin@example.com',
            'email_confirmation' => 'expired.admin@example.com',
            'role' => RoleName::Admin->value,
            'current_password' => 'AdminAPass12345!',
        ])->assertRedirect(route('admin.approvals.index'));

        $second = AdminApprovalRequest::query()->latest('id')->firstOrFail();
        $second->expires_at = now()->subMinute();
        $second->save();

        $this->actingAs($adminB)
            ->post(route('password.confirm.store'), ['password' => 'AdminBPass12345!']);

        $this->actingAs($adminB)
            ->from(route('admin.approvals.index'))
            ->patch(route('admin.approvals.approve', $second))
            ->assertRedirect(route('admin.approvals.index'))
            ->assertSessionHasErrors('approval');

        $this->assertSame(AdminApprovalStatus::Expired, $second->fresh()->status);
        $this->assertDatabaseMissing('users', ['email' => 'expired.admin@example.com']);
    }

    public function test_unilateral_admin_deactivation_is_blocked_in_toggle_and_review_to_prevent_four_eyes_bypass(): void
    {
        $adminA = User::factory()->admin()->create(['password' => 'AdminAPass12345!']);
        $adminB = User::factory()->admin()->create(['password' => 'AdminBPass12345!']);

        $this->actingAs($adminA)
            ->post(route('password.confirm.store'), ['password' => 'AdminAPass12345!']);

        // Dengan tepat 2 Admin aktif, Admin A tidak boleh menonaktifkan Admin B secara sepihak via toggleStatus atau reviewAccess
        $this->actingAs($adminA)
            ->patch(route('admin.users.toggle-status', $adminB))
            ->assertRedirect(route('admin.approvals.index'));
        $this->assertSame(UserStatus::Active, $adminB->fresh()->status);

        $approval = AdminApprovalRequest::query()->firstOrFail();
        $this->assertSame(AdminApprovalAction::DeactivateAdmin, $approval->action);
        $this->assertSame($adminB->id, $approval->target_user_id);

        // Baik Maker (Admin A) maupun Target (Admin B) tidak boleh menyetujui penonaktifan ini
        $this->actingAs($adminA)->patch(route('admin.approvals.approve', $approval))->assertForbidden();
        $this->actingAs($adminB)->patch(route('admin.approvals.approve', $approval))->assertForbidden();

        // Batalkan lalu uji lewat jalur reviewAccess('deactivated') — juga wajib antre Four-Eyes
        $this->actingAs($adminA)->delete(route('admin.approvals.cancel', $approval));
        $this->actingAs($adminA)
            ->post(route('admin.users.review', $adminB), [
                'decision' => 'deactivated',
                'note' => 'Uji bypass review',
            ])
            ->assertRedirect(route('admin.approvals.index'));
        $this->assertSame(UserStatus::Active, $adminB->fresh()->status);

        // Bila ada Admin ke-3 (Admin C), persetujuan independen berhasil menonaktifkan Admin B
        $adminC = User::factory()->admin()->create(['password' => 'AdminCPass12345!']);
        $secondApproval = AdminApprovalRequest::query()->latest('id')->firstOrFail();

        $this->actingAs($adminC)
            ->post(route('password.confirm.store'), ['password' => 'AdminCPass12345!']);
        $this->actingAs($adminC)
            ->patch(route('admin.approvals.approve', $secondApproval))
            ->assertRedirect(route('admin.approvals.index'));

        $this->assertSame(UserStatus::Inactive, $adminB->fresh()->status);
    }

    public function test_four_eyes_required_for_reactivating_inactive_admin(): void
    {
        $adminA = User::factory()->admin()->create(['password' => 'AdminAPass12345!']);
        $adminB = User::factory()->admin()->create(['password' => 'AdminBPass12345!']);
        $inactiveAdmin = User::factory()->admin()->inactive()->create([
            'member_verified_at' => now()->subDay(),
        ]);

        $this->actingAs($adminA)
            ->post(route('password.confirm.store'), ['password' => 'AdminAPass12345!']);

        $this->actingAs($adminA)
            ->patch(route('admin.users.toggle-status', $inactiveAdmin))
            ->assertRedirect(route('admin.approvals.index'));

        $this->assertSame(UserStatus::Inactive, $inactiveAdmin->fresh()->status);

        $approval = AdminApprovalRequest::query()->latest('id')->firstOrFail();
        $this->assertSame(AdminApprovalAction::ReactivateAdmin, $approval->action);
        $this->assertSame($inactiveAdmin->id, $approval->target_user_id);

        $this->actingAs($adminA)->patch(route('admin.approvals.approve', $approval))->assertForbidden();

        $this->actingAs($adminB)
            ->post(route('password.confirm.store'), ['password' => 'AdminBPass12345!']);

        $this->actingAs($adminB)
            ->patch(route('admin.approvals.approve', $approval))
            ->assertRedirect(route('admin.approvals.index'));

        $this->assertSame(UserStatus::Active, $inactiveAdmin->fresh()->status);
    }

    public function test_four_eyes_required_for_regenerating_invited_admin_invitation(): void
    {
        $adminA = User::factory()->admin()->create(['password' => 'AdminAPass12345!']);
        $adminB = User::factory()->admin()->create(['password' => 'AdminBPass12345!']);
        $invitedAdmin = User::factory()->admin()->invited()->create();

        $this->actingAs($adminA)
            ->post(route('password.confirm.store'), ['password' => 'AdminAPass12345!']);

        $this->actingAs($adminA)
            ->post(route('admin.users.invitation.regenerate', $invitedAdmin))
            ->assertRedirect(route('admin.approvals.index'))
            ->assertSessionMissing('invitation_handoff');

        $approval = AdminApprovalRequest::query()->latest('id')->firstOrFail();
        $this->assertSame(AdminApprovalAction::RegenerateAdminInvitation, $approval->action);
        $this->assertSame($invitedAdmin->id, $approval->target_user_id);

        $this->actingAs($adminA)->patch(route('admin.approvals.approve', $approval))->assertForbidden();

        $this->actingAs($adminB)
            ->post(route('password.confirm.store'), ['password' => 'AdminBPass12345!']);

        $response = $this->actingAs($adminB)
            ->patch(route('admin.approvals.approve', $approval));

        $response->assertRedirect(route('admin.approvals.index'));
        $response->assertSessionHas('invitation_handoff');

        $handoff = session('invitation_handoff');
        $this->assertSame($invitedAdmin->email, $handoff['email']);
        $this->assertNotEmpty($handoff['activation_code']);
    }
}
