<?php

namespace Tests\Feature\Auth;

use App\Models\ActivityLog;
use App\Models\PasswordRecoveryToken;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Services\TwoFactorService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_petugas_can_issue_recovery_link_for_anggota_and_member_resets_password(): void
    {
        $petugas = User::factory()->petugas()->create();
        $member = User::factory()->anggota()->create([
            'email' => 'lupa.sandi@example.com',
            'password' => 'OldPassphrase123!',
        ]);

        DB::table('sessions')->insert([
            'id' => 'member-stale-session-id',
            'user_id' => $member->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'OldBrowser',
            'payload' => base64_encode('old'),
            'last_activity' => time(),
        ]);

        // Petugas dilarang menerbitkan reset untuk sesama Petugas atau Admin
        $otherPetugas = User::factory()->petugas()->create();
        $admin = User::factory()->admin()->create();
        $this->actingAs($petugas)->post(route('staff.recovery.issue', $otherPetugas))->assertForbidden();
        $this->actingAs($petugas)->post(route('staff.recovery.issue', $admin))->assertForbidden();

        // Petugas menerbitkan tautan reset untuk Anggota
        $issueRes = $this->actingAs($petugas)
            ->post(route('staff.recovery.issue', $member));

        $issueRes->assertRedirect(route('staff.recovery.index'));
        $issueRes->assertSessionHas('recovery_handoff');

        /** @var array{url: string, confirmation_code: string} $handoff */
        $handoff = session('recovery_handoff');
        $token = basename((string) parse_url($handoff['url'], PHP_URL_PATH));

        // Token & kode tidak boleh bocor ke audit log
        $logs = ActivityLog::query()->pluck('description')->implode(' ');
        $this->assertStringNotContainsString($token, $logs);
        $this->assertStringNotContainsString(str_replace('-', '', $handoff['confirmation_code']), $logs);

        $this->post('/logout');

        // Halaman GET wajib no-store dan no-referrer
        $getRes = $this->get(route('account.recovery.show', ['token' => $token]));
        $getRes->assertOk();
        $this->assertStringContainsString('no-store', (string) $getRes->headers->get('Cache-Control'));
        $getRes->assertHeader('Referrer-Policy', 'no-referrer');

        // Anggota menebus tautan dengan kode konfirmasi dan kata sandi baru
        $storeRes = $this->post(route('account.recovery.store', ['token' => $token]), [
            'confirmation_code' => $handoff['confirmation_code'],
            'password' => 'BrandNewMemberPass123!',
            'password_confirmation' => 'BrandNewMemberPass123!',
        ]);

        $storeRes->assertRedirect(route('login'));
        $this->assertGuest();

        $member->refresh();
        $this->assertTrue(Hash::check('BrandNewMemberPass123!', $member->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'member-stale-session-id']);
        $this->assertDatabaseCount('password_recovery_tokens', 0);

        // Replay token wajib ditolak (HTTP 410)
        $this->get(route('account.recovery.show', ['token' => $token]))->assertStatus(410);

        // Login menggunakan sandi baru berhasil
        $this->post(route('login'), [
            'email' => 'lupa.sandi@example.com',
            'password' => 'BrandNewMemberPass123!',
        ])->assertRedirect(route('dashboard'));
    }

    public function test_admin_can_issue_recovery_for_petugas_with_password_confirm_but_not_anggota_or_admin(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'AdminPass12345!']);
        $otherAdmin = User::factory()->admin()->create();
        $petugas = User::factory()->petugas()->create();
        $member = User::factory()->anggota()->create();

        // Admin tidak boleh menerbitkan reset untuk Anggota (Segregation of Duties), diri sendiri, atau sesama Admin via panel
        $this->actingAs($admin)->post(route('admin.users.password-recovery', $member))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.users.password-recovery', $admin))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.users.password-recovery', $otherAdmin))->assertForbidden();

        // Untuk Petugas, wajib konfirmasi kata sandi Admin terlebih dahulu
        $this->actingAs($admin)
            ->post(route('admin.users.password-recovery', $petugas))
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($admin)
            ->post(route('password.confirm.store'), ['password' => 'AdminPass12345!']);

        $res = $this->actingAs($admin)
            ->post(route('admin.users.password-recovery', $petugas));

        $res->assertRedirect(route('admin.users.index'));
        $res->assertSessionHas('recovery_handoff');
        $this->assertDatabaseHas('password_recovery_tokens', ['user_id' => $petugas->id]);
    }

    public function test_wrong_confirmation_code_persists_attempts_and_voids_token_after_five_failures(): void
    {
        $petugas = User::factory()->petugas()->create();
        $member = User::factory()->anggota()->create();

        $this->actingAs($petugas)->post(route('staff.recovery.issue', $member));
        /** @var array{url: string} $handoff */
        $handoff = session('recovery_handoff');
        $token = basename((string) parse_url($handoff['url'], PHP_URL_PATH));
        $this->post('/logout');

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->from(route('account.recovery.show', ['token' => $token]))
                ->post(route('account.recovery.store', ['token' => $token]), [
                    'confirmation_code' => 'BAD-CODE1',
                    'password' => 'BrandNewMemberPass123!',
                    'password_confirmation' => 'BrandNewMemberPass123!',
                ])
                ->assertSessionHasErrors('confirmation_code');

            $this->assertSame($attempt, PasswordRecoveryToken::query()->firstOrFail()->attempts);
        }

        // Kegagalan ke-5 menghanguskan token
        $this->from(route('account.recovery.show', ['token' => $token]))
            ->post(route('account.recovery.store', ['token' => $token]), [
                'confirmation_code' => 'BAD-CODE1',
                'password' => 'BrandNewMemberPass123!',
                'password_confirmation' => 'BrandNewMemberPass123!',
            ])
            ->assertSessionHasErrors('confirmation_code');

        $this->assertDatabaseCount('password_recovery_tokens', 0);
        $this->get(route('account.recovery.show', ['token' => $token]))->assertStatus(410);
    }

    public function test_cli_break_glass_command_resets_2fa_and_issues_recovery_link(): void
    {
        $admin = User::factory()->admin()->create([
            'email' => 'locked.admin@example.com',
            'two_factor_enabled_at' => now(),
        ]);

        $cred = new WebAuthnCredential(['name' => 'Lost Key']);
        $cred->user_id = $admin->id;
        $cred->credential_id = base64_encode('lost-cred');
        $cred->credential_id_hash = hash('sha256', 'lost-cred');
        $cred->public_key_pem = "-----BEGIN PUBLIC KEY-----\nTEST\n-----END PUBLIC KEY-----";
        $cred->sign_count = 5;
        $cred->save();

        app(TwoFactorService::class)->generateRecoveryCodes($admin);

        DB::table('sessions')->insert([
            'id' => 'admin-locked-session',
            'user_id' => $admin->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Test',
            'payload' => base64_encode('x'),
            'last_activity' => time(),
        ]);

        $this->artisan('app:admin-reset-access', [
            'email' => 'locked.admin@example.com',
            '--reset-2fa' => true,
        ])->assertSuccessful();

        $this->assertFalse($admin->fresh()->hasTwoFactorEnabled());
        $this->assertDatabaseCount('webauthn_credentials', 0);
        $this->assertDatabaseCount('two_factor_recovery_codes', 0);
        $this->assertDatabaseMissing('sessions', ['id' => 'admin-locked-session']);
        $this->assertDatabaseHas('password_recovery_tokens', ['user_id' => $admin->id]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => ActivityLog::ACTION_ADMIN_BREAK_GLASS_RESET,
            'subject_id' => $admin->id,
        ]);
    }

    public function test_changing_password_or_deactivating_user_revokes_pending_recovery_tokens_and_rejects_unicode_emails(): void
    {
        $petugas = User::factory()->petugas()->create();
        $admin = User::factory()->admin()->create();
        $member = User::factory()->anggota()->create([
            'email' => 'revoke.test@example.com',
            'password' => 'OldPassphrase123!',
        ]);

        // 1. Terbitkan tautan pemulihan lalu pengguna mengubah sandinya sendiri di Profil -> token lama hangus
        $this->actingAs($petugas)->post(route('staff.recovery.issue', $member));
        /** @var array{url: string} $handoff1 */
        $handoff1 = session('recovery_handoff');
        $token1 = basename((string) parse_url($handoff1['url'], PHP_URL_PATH));
        $this->assertDatabaseHas('password_recovery_tokens', ['user_id' => $member->id]);

        $this->actingAs($member)->put(route('profile.update'), [
            'name' => $member->name,
            'email' => $member->email,
            'current_password' => 'OldPassphrase123!',
            'password' => 'SelfUpdatedPass123!',
            'password_confirmation' => 'SelfUpdatedPass123!',
        ])->assertRedirect(route('profile.edit'));

        $this->assertDatabaseCount('password_recovery_tokens', 0);
        $this->post('/logout');
        $this->get(route('account.recovery.show', ['token' => $token1]))->assertStatus(410);

        // 2. Terbitkan tautan pemulihan lalu Admin menonaktifkan akun -> token ikut terhapus
        $this->actingAs($petugas)->post(route('staff.recovery.issue', $member));
        /** @var array{url: string} $handoff2 */
        $handoff2 = session('recovery_handoff');
        $token2 = basename((string) parse_url($handoff2['url'], PHP_URL_PATH));
        $this->assertDatabaseHas('password_recovery_tokens', ['user_id' => $member->id]);

        $this->actingAs($admin)->patch(route('admin.users.toggle-status', $member));
        $this->assertDatabaseCount('password_recovery_tokens', 0);
        $this->post('/logout');
        $this->get(route('account.recovery.show', ['token' => $token2]))->assertStatus(410);

        // 3. Karakter Unicode ignorable (U+034F) ditolak pada endpoint forgot-password & reset-password
        $poisonedEmail = "member\u{034F}@example.com";
        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $poisonedEmail])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('email');

        $this->from(route('password.reset', ['token' => 'dummy-token']))
            ->post(route('password.store'), [
                'token' => 'dummy-token',
                'email' => $poisonedEmail,
                'password' => 'NewSecurePass123!',
                'password_confirmation' => 'NewSecurePass123!',
            ])
            ->assertRedirect(route('password.reset', ['token' => 'dummy-token']))
            ->assertSessionHasErrors('email');
    }
}
