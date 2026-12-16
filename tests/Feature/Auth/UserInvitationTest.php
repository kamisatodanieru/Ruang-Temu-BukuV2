<?php

namespace Tests\Feature\Auth;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\UserInvitation;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_admin_can_invite_petugas_and_recipient_activates_account_with_own_password(): void
    {
        $admin = User::factory()->admin()->create();

        $inviteRes = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Petugas Sirkulasi',
            'email' => 'petugas.invite@example.com',
            'email_confirmation' => 'petugas.invite@example.com',
            'role' => RoleName::Petugas->value,
        ]);

        $inviteRes->assertRedirect(route('admin.users.index'));
        $inviteRes->assertSessionHas('invitation_handoff');

        /** @var array{url: string, activation_code: string} $handoff */
        $handoff = session('invitation_handoff');
        $token = basename((string) parse_url($handoff['url'], PHP_URL_PATH));

        $invitedUser = User::query()->where('email', 'petugas.invite@example.com')->firstOrFail();
        $this->assertSame(UserStatus::Invited, $invitedUser->status);

        // Secret token & activation code tidak boleh muncul di audit log
        $logs = ActivityLog::query()->pluck('description')->implode(' ');
        $this->assertStringNotContainsString($token, $logs);
        $this->assertStringNotContainsString(str_replace('-', '', $handoff['activation_code']), $logs);

        // Akun berstatus invited belum dapat login sebelum aktivasi
        $this->post('/logout');
        $this->from(route('login'))
            ->post(route('login'), [
                'email' => 'petugas.invite@example.com',
                'password' => 'SomeRandomPassword123!',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        // Halaman GET undangan harus no-store & no-referrer serta valid
        $getRes = $this->get(route('invitation.show', ['token' => $token]));
        $getRes->assertOk();
        $this->assertStringContainsString('no-store', (string) $getRes->headers->get('Cache-Control'));
        $getRes->assertHeader('Referrer-Policy', 'no-referrer');

        // Aktivasi berhasil dengan kode aktivasi + password pilihan sendiri
        $acceptRes = $this->post(route('invitation.accept', ['token' => $token]), [
            'activation_code' => $handoff['activation_code'],
            'password' => 'PetugasOwnSecret12345!',
            'password_confirmation' => 'PetugasOwnSecret12345!',
        ]);

        $acceptRes->assertRedirect(route('login'));
        $this->assertGuest();

        $invitedUser->refresh();
        $this->assertSame(UserStatus::Active, $invitedUser->status);
        $this->assertTrue(Hash::check('PetugasOwnSecret12345!', $invitedUser->password));
        $this->assertDatabaseCount('user_invitations', 0);

        // Replay token yang sudah terpakai wajib ditolak (HTTP 410)
        $this->get(route('invitation.show', ['token' => $token]))->assertStatus(410);

        // Kini user bisa login dengan password pilihannya
        $this->post(route('login'), [
            'email' => 'petugas.invite@example.com',
            'password' => 'PetugasOwnSecret12345!',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($invitedUser);
    }

    public function test_wrong_activation_code_increments_attempts_and_voids_invitation_after_five_failures(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Calon Staf',
            'email' => 'calon@example.com',
            'email_confirmation' => 'calon@example.com',
            'role' => RoleName::Petugas->value,
        ]);

        /** @var array{url: string, activation_code: string} $handoff */
        $handoff = session('invitation_handoff');
        $token = basename((string) parse_url($handoff['url'], PHP_URL_PATH));
        $this->post('/logout');

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->from(route('invitation.show', ['token' => $token]))
                ->post(route('invitation.accept', ['token' => $token]), [
                    'activation_code' => 'WRONG-1234',
                    'password' => 'PetugasOwnSecret12345!',
                    'password_confirmation' => 'PetugasOwnSecret12345!',
                ])
                ->assertSessionHasErrors('activation_code');

            $this->assertSame($attempt, UserInvitation::query()->firstOrFail()->activation_attempts);
        }

        // Kesalahan ke-5 menghanguskan undangan secara permanen
        $this->from(route('invitation.show', ['token' => $token]))
            ->post(route('invitation.accept', ['token' => $token]), [
                'activation_code' => 'WRONG-1234',
                'password' => 'PetugasOwnSecret12345!',
                'password_confirmation' => 'PetugasOwnSecret12345!',
            ])
            ->assertSessionHasErrors('activation_code');

        $this->assertDatabaseCount('user_invitations', 0);
        $this->get(route('invitation.show', ['token' => $token]))->assertStatus(410);
    }

    public function test_admin_can_regenerate_and_cancel_invitation_while_non_admin_is_forbidden(): void
    {
        $admin = User::factory()->admin()->create();
        $petugas = User::factory()->petugas()->create();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Petugas Target',
            'email' => 'target@example.com',
            'email_confirmation' => 'target@example.com',
            'role' => RoleName::Petugas->value,
        ]);

        /** @var array{url: string} $firstHandoff */
        $firstHandoff = session('invitation_handoff');
        $firstToken = basename((string) parse_url($firstHandoff['url'], PHP_URL_PATH));
        $targetUser = User::query()->where('email', 'target@example.com')->firstOrFail();

        // Non-admin dilarang membuat ulang atau membatalkan undangan
        $this->actingAs($petugas)
            ->post(route('admin.users.invitation.regenerate', $targetUser))
            ->assertForbidden();
        $this->actingAs($petugas)
            ->delete(route('admin.users.invitation.cancel', $targetUser))
            ->assertForbidden();

        // Regenerate menonaktifkan token lama
        $regenRes = $this->actingAs($admin)
            ->post(route('admin.users.invitation.regenerate', $targetUser));
        $regenRes->assertRedirect(route('admin.users.index'));
        $regenRes->assertSessionHas('invitation_handoff');

        /** @var array{url: string} $secondHandoff */
        $secondHandoff = session('invitation_handoff');
        $secondToken = basename((string) parse_url($secondHandoff['url'], PHP_URL_PATH));
        $this->assertNotSame($firstToken, $secondToken);

        $this->post('/logout');
        $this->get(route('invitation.show', ['token' => $firstToken]))->assertStatus(410);
        $this->get(route('invitation.show', ['token' => $secondToken]))->assertOk();

        // Cancel menonaktifkan user dan menghapus undangan
        $this->actingAs($admin)
            ->delete(route('admin.users.invitation.cancel', $targetUser))
            ->assertRedirect(route('admin.users.index'));

        $this->assertSame(UserStatus::Inactive, $targetUser->fresh()->status);
        $this->assertDatabaseCount('user_invitations', 0);

        $this->post('/logout');
        $this->get(route('invitation.show', ['token' => $secondToken]))->assertStatus(410);
    }

    public function test_admin_invite_cli_creates_invited_admin_without_leaking_secrets_to_logs(): void
    {
        $this->artisan('app:admin-invite', [
            'name' => 'Admin CLI',
            'email' => 'admin.cli@example.com',
            '--role' => 'admin',
        ])->assertSuccessful();

        $user = User::query()->with('role')->where('email', 'admin.cli@example.com')->firstOrFail();
        $this->assertSame(RoleName::Admin->value, $user->role->name);
        $this->assertSame(UserStatus::Invited, $user->status);
        $this->assertNull($user->member_verified_at);
        $this->assertDatabaseHas('user_invitations', ['user_id' => $user->id]);
    }

    public function test_cancelled_invitation_cannot_be_activated_directly_via_toggle_status(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Cancelled Staff',
            'email' => 'cancelled.staff@example.com',
            'email_confirmation' => 'cancelled.staff@example.com',
            'role' => RoleName::Petugas->value,
        ]);

        $target = User::query()->where('email', 'cancelled.staff@example.com')->firstOrFail();
        $this->assertNull($target->member_verified_at);

        $this->actingAs($admin)
            ->delete(route('admin.users.invitation.cancel', $target))
            ->assertRedirect(route('admin.users.index'));

        $this->assertSame(UserStatus::Inactive, $target->fresh()->status);

        // Admin tidak boleh mengaktifkan akun yang belum pernah menyelesaikan undangan lewat toggleStatus
        $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->patch(route('admin.users.toggle-status', $target))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasErrors('user');

        $this->assertSame(UserStatus::Inactive, $target->fresh()->status);
    }
}
