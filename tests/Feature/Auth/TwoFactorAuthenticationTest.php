<?php

namespace Tests\Feature\Auth;

use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\TwoFactorRecoveryCode;
use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Services\TwoFactorService;
use App\Services\WebAuthnService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Validation\ValidationException;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ORIGIN = 'https://library.example.test';

    private const TEST_RP_ID = 'library.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config([
            'app.url' => self::TEST_ORIGIN,
            'webauthn.rp_id' => null,
        ]);
        URL::forceRootUrl(self::TEST_ORIGIN);
        URL::forceScheme('https');
    }

    protected function tearDown(): void
    {
        URL::forceRootUrl(null);
        URL::forceScheme(null);
        parent::tearDown();
    }

    public function test_user_can_register_webauthn_device_and_receives_eight_hashed_recovery_codes(): void
    {
        $user = User::factory()->anggota()->create([
            'password' => 'SecretPassword123!',
        ]);

        // Tanpa konfirmasi kata sandi terbaru -> 423 Locked dengan confirm_url
        $this->actingAs($user)
            ->postJson(route('profile.two-factor.webauthn.options'))
            ->assertStatus(423)
            ->assertJsonStructure(['message', 'confirm_url']);

        // Konfirmasi kata sandi -> kembali ke intended URL profil 2FA
        $this->actingAs($user)
            ->post(route('password.confirm.store'), [
                'password' => 'SecretPassword123!',
            ])
            ->assertRedirect(route('profile.edit').'#keamanan-2fa');

        $optionsRes = $this->actingAs($user)
            ->postJson(route('profile.two-factor.webauthn.options'));

        $optionsRes->assertOk();
        $publicKey = $optionsRes->json('publicKey');
        $this->assertSame(self::TEST_RP_ID, $publicKey['rp']['id']);
        $this->assertSame('required', $publicKey['authenticatorSelection']['userVerification']);

        $keyPair = $this->generateEcKeyPair();
        $credentialId = random_bytes(32);

        $registrationPayload = $this->buildRegistrationPayload(
            challengeBase64Url: (string) $publicKey['challenge'],
            origin: self::TEST_ORIGIN,
            rpId: self::TEST_RP_ID,
            credentialId: $credentialId,
            publicKey: $keyPair['public'],
            signCount: 1,
        );

        $storeRes = $this->actingAs($user)
            ->postJson(route('profile.two-factor.webauthn.store'), [
                'name' => 'Laptop Windows Hello',
                'clientDataJSON' => $registrationPayload['clientDataJSON'],
                'attestationObject' => $registrationPayload['attestationObject'],
                'transports' => ['internal', 'hybrid'],
            ]);

        $storeRes->assertOk()->assertJson([
            'reload' => true,
        ]);

        $user->refresh();
        $this->assertNotNull($user->two_factor_enabled_at);
        $this->assertTrue($user->hasTwoFactorEnabled());

        $this->assertDatabaseHas('webauthn_credentials', [
            'user_id' => $user->id,
            'name' => 'Laptop Windows Hello',
            'sign_count' => 1,
        ]);

        $flashCodes = session('two_factor_recovery_codes');
        $this->assertIsArray($flashCodes);
        $this->assertCount(8, $flashCodes);

        $storedCodes = TwoFactorRecoveryCode::query()->where('user_id', $user->id)->get();
        $this->assertCount(8, $storedCodes);
        foreach ($flashCodes as $index => $plainCode) {
            $normalized = str_replace('-', '', $plainCode);
            $this->assertTrue(Hash::check($normalized, $storedCodes[$index]->code_hash));
        }

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->id,
            'action' => ActivityLog::ACTION_2FA_CREDENTIAL_REGISTERED,
        ]);
    }

    public function test_login_with_two_factor_enabled_requires_webauthn_challenge_and_prevents_bypass(): void
    {
        $user = User::factory()->anggota()->create([
            'password' => 'SecretPassword123!',
        ]);
        $device = $this->enrollBiometricDevice($user, 'HP Android');

        $loginRes = $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ]);

        $loginRes->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        // Tidak bisa melompati challenge langsung ke dashboard
        $this->get(route('dashboard'))->assertRedirect(route('login'));

        $challengePage = $this->get(route('two-factor.challenge'));
        $challengePage->assertOk();
        $challengePage->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store, private');

        $optionsRes = $this->postJson(route('two-factor.webauthn.options'));
        $optionsRes->assertOk();
        $challenge = (string) $optionsRes->json('publicKey.challenge');

        $assertion = $this->buildAssertionPayload(
            challengeBase64Url: $challenge,
            origin: self::TEST_ORIGIN,
            rpId: self::TEST_RP_ID,
            credentialId: $device['credential_id_binary'],
            privateKey: $device['private_key'],
            signCount: 2,
        );

        $verifyRes = $this->postJson(route('two-factor.webauthn.verify'), $assertion);
        $verifyRes->assertOk()->assertJsonStructure(['message', 'redirect']);

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(session('auth.session_started_at'));
        $this->assertSame($user->id, session('auth.session_user_id'));

        $this->get(route('dashboard'))->assertOk();

        $cred = WebAuthnCredential::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(2, $cred->sign_count);
        $this->assertNotNull($cred->last_used_at);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->id,
            'action' => ActivityLog::ACTION_2FA_VERIFIED,
        ]);

        // Replay assertion dengan challenge yang sama harus ditolak
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));
        $this->postJson(route('two-factor.webauthn.options'))->assertOk();

        $replayRes = $this->postJson(route('two-factor.webauthn.verify'), $assertion);
        $replayRes->assertStatus(422);
        $this->assertGuest();
    }

    public function test_sign_count_rollback_is_rejected_and_logged_while_zero_counter_passkeys_work(): void
    {
        $user = User::factory()->anggota()->create([
            'password' => 'SecretPassword123!',
        ]);
        $device = $this->enrollBiometricDevice($user, 'Passkey Counterless', initialSignCount: 0);

        // Login dengan sign_count 0 -> 0 diizinkan sesuai spesifikasi W3C WebAuthn (synced passkeys)
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));

        $challenge1 = (string) $this->postJson(route('two-factor.webauthn.options'))->json('publicKey.challenge');
        $assertion1 = $this->buildAssertionPayload(
            challengeBase64Url: $challenge1,
            origin: self::TEST_ORIGIN,
            rpId: self::TEST_RP_ID,
            credentialId: $device['credential_id_binary'],
            privateKey: $device['private_key'],
            signCount: 0,
        );
        $this->postJson(route('two-factor.webauthn.verify'), $assertion1)->assertOk();
        $this->assertAuthenticatedAs($user);

        // Naikkan sign_count kredensial ke 5, lalu coba autentikasi dengan counter mundur (3)
        $cred = WebAuthnCredential::query()->where('user_id', $user->id)->firstOrFail();
        $cred->sign_count = 5;
        $cred->save();

        $this->post(route('logout'));
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));

        $challenge2 = (string) $this->postJson(route('two-factor.webauthn.options'))->json('publicKey.challenge');
        $assertion2 = $this->buildAssertionPayload(
            challengeBase64Url: $challenge2,
            origin: self::TEST_ORIGIN,
            rpId: self::TEST_RP_ID,
            credentialId: $device['credential_id_binary'],
            privateKey: $device['private_key'],
            signCount: 3,
        );

        $this->postJson(route('two-factor.webauthn.verify'), $assertion2)->assertStatus(422);
        $this->assertGuest();

        $anomalyLog = ActivityLog::query()
            ->where('action', ActivityLog::ACTION_2FA_SIGN_COUNT_ANOMALY)
            ->first();
        $this->assertNotNull($anomalyLog);
        $this->assertTrue($anomalyLog->isSecurityAlert());
    }

    public function test_recovery_code_login_consumes_code_and_regeneration_invalidates_old_codes(): void
    {
        $user = User::factory()->anggota()->create([
            'password' => 'SecretPassword123!',
        ]);
        $this->enrollBiometricDevice($user, 'Laptop');
        $codes = app(TwoFactorService::class)->generateRecoveryCodes($user);
        $firstCode = $codes[0];

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));

        $res = $this->post(route('two-factor.recovery'), [
            'recovery_code' => strtolower(str_replace('-', '', $firstCode)),
        ]);
        $res->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);

        // Kode yang sama tidak dapat dipakai ulang
        $this->post(route('logout'));
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));

        $reuseRes = $this->post(route('two-factor.recovery'), [
            'recovery_code' => $firstCode,
        ]);
        $reuseRes->assertRedirect(route('two-factor.challenge'));
        $reuseRes->assertSessionHasErrors('recovery_code');
        $this->assertGuest();

        // Buat ulang kode pemulihan -> kode lama hangus semua
        $secondCode = $codes[1];
        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => 'SecretPassword123!']);

        $regenRes = $this->actingAs($user)
            ->post(route('profile.two-factor.recovery-codes.regenerate'));
        $regenRes->assertRedirect(route('profile.edit').'#keamanan-2fa');

        $newCodes = session('two_factor_recovery_codes');
        $this->assertIsArray($newCodes);
        $this->assertCount(8, $newCodes);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->id,
            'action' => ActivityLog::ACTION_2FA_RECOVERY_REGENERATED,
        ]);

        $this->actingAs($user)->post(route('logout'));
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));

        $this->post(route('two-factor.recovery'), ['recovery_code' => $secondCode])
            ->assertSessionHasErrors('recovery_code');

        $this->post(route('two-factor.recovery'), ['recovery_code' => $newCodes[0]])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_pending_two_factor_session_blocks_user_agent_mismatch_and_locks_after_five_failures(): void
    {
        $user = User::factory()->anggota()->create([
            'password' => 'SecretPassword123!',
        ]);
        $this->enrollBiometricDevice($user, 'Laptop');

        $this->withHeaders(['User-Agent' => 'Browser-A'])
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'SecretPassword123!',
            ])
            ->assertRedirect(route('two-factor.challenge'));

        // Perubahan User-Agent pada sesi pending langsung membatalkan sesi challenge
        $this->withHeaders(['User-Agent' => 'Browser-B'])
            ->get(route('two-factor.challenge'))
            ->assertRedirect(route('login'));

        // Uji batas 5 kali percobaan gagal
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));

        for ($i = 1; $i <= 4; $i++) {
            $this->post(route('two-factor.recovery'), ['recovery_code' => 'WRONG-CODE'])
                ->assertRedirect(route('two-factor.challenge'));
        }

        // Percobaan ke-5 menghancurkan sesi pending dan memaksa login ulang
        $this->post(route('two-factor.recovery'), ['recovery_code' => 'WRONG-CODE'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertSame(5, ActivityLog::query()->where('action', ActivityLog::ACTION_2FA_FAILED)->count());
    }

    public function test_mandatory_enrollment_locks_privileged_roles_and_shows_red_banner_for_anggota(): void
    {
        config(['webauthn.enforce_for_privileged' => true]);

        $admin = User::factory()->admin()->create(['password' => 'SecretPassword123!']);
        $petugas = User::factory()->petugas()->create(['password' => 'SecretPassword123!']);
        $anggota = User::factory()->anggota()->create(['password' => 'SecretPassword123!']);

        // Admin & Petugas tanpa 2FA dikunci ke /profile saat mencoba akses menu operasional
        $this->actingAs($admin)->get(route('dashboard'))
            ->assertRedirect(route('profile.edit').'#keamanan-2fa');
        $this->actingAs($admin)->get(route('admin.users.index'))
            ->assertRedirect(route('profile.edit').'#keamanan-2fa');

        $this->actingAs($petugas)->get(route('staff.loans.index'))
            ->assertRedirect(route('profile.edit').'#keamanan-2fa');

        // JSON request dari privileged user tanpa 2FA ditolak 403
        $this->actingAs($admin)->getJson(route('dashboard'))->assertForbidden();

        // Halaman profil menampilkan banner wajib
        $this->actingAs($admin)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Wajib Aktivasi 2FA Biometrik', false);

        // Setelah Admin mengaktifkan 1 perangkat, menu kembali terbuka tetapi perangkat terakhir tidak boleh dihapus
        $this->enrollBiometricDevice($admin, 'Admin Key');
        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk();

        $adminCred = $admin->webAuthnCredentials()->firstOrFail();
        $this->actingAs($admin)
            ->post(route('password.confirm.store'), ['password' => 'SecretPassword123!']);

        $deleteLastRes = $this->actingAs($admin)
            ->delete(route('profile.two-factor.webauthn.destroy', $adminCred));
        $deleteLastRes->assertRedirect(route('profile.edit').'#keamanan-2fa');
        $deleteLastRes->assertSessionHasErrors('two_factor');
        $this->assertDatabaseHas('webauthn_credentials', ['id' => $adminCred->id]);

        // Anggota tanpa 2FA tetap boleh mengakses dashboard & melihat banner peringatan merah
        $dashboardRes = $this->actingAs($anggota)->get(route('dashboard'));
        $dashboardRes->assertOk();
        $dashboardRes->assertSee('Keamanan Akun Belum Optimal', false);
        $dashboardRes->assertSee('bg-rose-50', false);
        $dashboardRes->assertSee('Aktifkan 2FA', false);

        // Setelah Anggota mendaftarkan & kemudian menghapus perangkat terakhirnya, 2FA kembali nonaktif dan banner muncul/hilang sesuai status
        $this->enrollBiometricDevice($anggota, 'HP Anggota');
        $this->actingAs($anggota)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Keamanan Akun Belum Optimal', false);

        $memberCred = $anggota->webAuthnCredentials()->firstOrFail();
        $this->actingAs($anggota)
            ->post(route('password.confirm.store'), ['password' => 'SecretPassword123!']);
        $this->actingAs($anggota)
            ->delete(route('profile.two-factor.webauthn.destroy', $memberCred))
            ->assertRedirect(route('profile.edit').'#keamanan-2fa');

        $anggota->refresh();
        $this->assertFalse($anggota->hasTwoFactorEnabled());
        $this->assertDatabaseMissing('webauthn_credentials', ['id' => $memberCred->id]);
    }

    public function test_user_cannot_delete_another_users_credential_anti_idor(): void
    {
        $userA = User::factory()->anggota()->create(['password' => 'SecretPassword123!']);
        $userB = User::factory()->anggota()->create(['password' => 'SecretPassword123!']);

        $this->enrollBiometricDevice($userB, 'Milik B');
        $credB = $userB->webAuthnCredentials()->firstOrFail();

        $this->actingAs($userA)
            ->post(route('password.confirm.store'), ['password' => 'SecretPassword123!']);

        $this->actingAs($userA)
            ->delete(route('profile.two-factor.webauthn.destroy', $credB))
            ->assertNotFound();

        $this->assertDatabaseHas('webauthn_credentials', ['id' => $credB->id]);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $userA->id,
            'action' => ActivityLog::ACTION_ACCESS_DENIED,
        ]);
    }

    public function test_admin_can_reset_another_users_two_factor_for_emergency_recovery_but_not_own(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'SecretPassword123!']);
        $petugas = User::factory()->petugas()->create(['password' => 'SecretPassword123!']);

        $this->enrollBiometricDevice($admin, 'Admin Key');
        $this->enrollBiometricDevice($petugas, 'HP Hilang');
        app(TwoFactorService::class)->generateRecoveryCodes($petugas);

        DB::table('sessions')->insert([
            'id' => 'petugas-active-session-id',
            'user_id' => $petugas->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'TestBrowser',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);

        // Admin tidak bisa mereset 2FA miliknya sendiri
        $this->actingAs($admin)
            ->delete(route('admin.users.reset-two-factor', $admin))
            ->assertForbidden();

        // Reset untuk pengguna lain wajib konfirmasi kata sandi terlebih dahulu
        $this->actingAs($admin)
            ->delete(route('admin.users.reset-two-factor', $petugas))
            ->assertRedirect(route('password.confirm'));

        $this->actingAs($admin)
            ->post(route('password.confirm.store'), ['password' => 'SecretPassword123!']);

        $this->actingAs($admin)
            ->delete(route('admin.users.reset-two-factor', $petugas))
            ->assertRedirect(route('admin.users.index'));

        $petugas->refresh();
        $this->assertFalse($petugas->hasTwoFactorEnabled());
        $this->assertDatabaseCount('webauthn_credentials', 1); // Hanya milik Admin yang tersisa
        $this->assertDatabaseCount('two_factor_recovery_codes', 0);
        $this->assertDatabaseMissing('sessions', ['id' => 'petugas-active-session-id']);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $admin->id,
            'action' => ActivityLog::ACTION_2FA_RESET_BY_ADMIN,
            'subject_id' => $petugas->id,
        ]);
    }

    public function test_inactive_user_cannot_complete_pending_two_factor_challenge(): void
    {
        $user = User::factory()->anggota()->create(['password' => 'SecretPassword123!']);
        $this->enrollBiometricDevice($user, 'Laptop');

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));

        $user->status = UserStatus::Inactive;
        $user->save();

        $this->get(route('two-factor.challenge'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_csp_and_bundle_isolation_hold_for_two_factor_pages(): void
    {
        /** @var array<string, array{file?: string}> $manifest */
        $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $webauthnFile = (string) ($manifest['resources/js/webauthn.js']['file'] ?? '');
        $this->assertNotSame('', $webauthnFile);

        // Halaman publik & login tidak boleh memuat webauthn.js
        $this->get(route('catalog.index'))->assertOk()->assertDontSee($webauthnFile, false);
        $this->get(route('login'))->assertOk()->assertDontSee($webauthnFile, false);

        // Halaman profil & challenge wajib memuat webauthn.js dan mematuhi Strict CSP
        $user = User::factory()->anggota()->create(['password' => 'SecretPassword123!']);
        $this->enrollBiometricDevice($user, 'Laptop');

        $profileRes = $this->actingAs($user)->get(route('profile.edit'));
        $profileRes->assertOk();
        $profileRes->assertSee($webauthnFile, false);
        $profileRes->assertDontSee('onclick=', false);
        $profileRes->assertDontSee('style="', false);
        $profileRes->assertDontSee('<!--', false);

        $this->actingAs($user)->post(route('logout'));
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'SecretPassword123!',
        ])->assertRedirect(route('two-factor.challenge'));

        $challengeRes = $this->get(route('two-factor.challenge'));
        $challengeRes->assertOk();
        $challengeRes->assertSee($webauthnFile, false);
        $challengeRes->assertDontSee('onclick=', false);
        $challengeRes->assertDontSee('style="', false);
        $challengeRes->assertDontSee('<!--', false);
        $this->assertNotEmpty(Vite::cspNonce());
    }

    public function test_pending_two_factor_challenge_is_invalidated_after_password_reset_and_profile_password_change(): void
    {
        $user = User::factory()->anggota()->create(['password' => 'OldSecretPassword123!']);
        $this->enrollBiometricDevice($user, 'Laptop');
        $codes = app(TwoFactorService::class)->generateRecoveryCodes($user);

        // 1. Sesi pending 2FA sebelum reset password harus tertolak setelah POST /reset-password
        $sessionManager = app('session');
        $encrypter = app('encrypter');
        $handler = $sessionManager->driver('database')->getHandler();
        $pendingSessionId = str_repeat('p', 40);

        $storePending = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storePending->setId($pendingSessionId);
        $storePending->start();
        $reqLogin = Request::create('/login', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'TestAgent/1.0']);
        $reqLogin->setLaravelSession($storePending);

        $twoFactorService = app(TwoFactorService::class);
        $twoFactorService->beginChallenge($reqLogin, $user, false);
        $storePending->save();

        $resetToken = Password::createToken($user);
        $this->post(route('password.store'), [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'NewResetPassword123!',
            'password_confirmation' => 'NewResetPassword123!',
        ])->assertRedirect(route('login'));

        $storeAfterReset = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeAfterReset->setId($pendingSessionId);
        $storeAfterReset->start();
        $reqAfterReset = Request::create('/two-factor-challenge', 'GET', [], [], [], ['HTTP_USER_AGENT' => 'TestAgent/1.0']);
        $reqAfterReset->setLaravelSession($storeAfterReset);

        $this->assertNull($twoFactorService->resolvePendingState($reqAfterReset));

        // 2. Sesi pending 2FA sebelum ubah kata sandi profil (PUT /profile) juga harus tertolak
        $user->refresh();
        $pendingSessionId2 = str_repeat('q', 40);
        $storePending2 = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storePending2->setId($pendingSessionId2);
        $storePending2->start();
        $reqLogin2 = Request::create('/login', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'TestAgent/1.0']);
        $reqLogin2->setLaravelSession($storePending2);
        $twoFactorService->beginChallenge($reqLogin2, $user, false);
        $storePending2->save();

        $this->actingAs($user)->put(route('profile.update'), [
            'name' => $user->name,
            'email' => $user->email,
            'current_password' => 'NewResetPassword123!',
            'password' => 'ChangedProfilePass123!',
            'password_confirmation' => 'ChangedProfilePass123!',
        ])->assertRedirect(route('profile.edit'));

        $storeAfterProfile = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeAfterProfile->setId($pendingSessionId2);
        $storeAfterProfile->start();
        $reqAfterProfile = Request::create('/two-factor-challenge', 'GET', [], [], [], ['HTTP_USER_AGENT' => 'TestAgent/1.0']);
        $reqAfterProfile->setLaravelSession($storeAfterProfile);

        $this->assertNull($twoFactorService->resolvePendingState($reqAfterProfile));

        // Pastikan recovery code belum terkonsumsi oleh sesi invalid
        $this->assertTrue($twoFactorService->verifyAndConsumeRecoveryCode($user->fresh(), $codes[0]));
    }

    public function test_concurrent_database_session_snapshot_cannot_bypass_max_challenge_attempts(): void
    {
        $user = User::factory()->anggota()->create(['password' => 'SecretPassword123!']);
        $this->enrollBiometricDevice($user, 'Laptop');

        $sessionManager = app('session');
        $encrypter = app('encrypter');
        $handler = $sessionManager->driver('database')->getHandler();
        $sessionId = str_repeat('r', 40);

        $twoFactorService = app(TwoFactorService::class);

        $storeInit = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeInit->setId($sessionId);
        $storeInit->start();
        $reqInit = Request::create('/login', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'RaceAgent/1.0']);
        $reqInit->setLaravelSession($storeInit);
        $twoFactorService->beginChallenge($reqInit, $user, false);
        $storeInit->save();
        $actualSessionId = $storeInit->getId();

        // Buka 6 snapshot sesi paralel sebelum satu pun sempat menyimpan perubahan
        $requests = [];
        for ($i = 0; $i < 6; $i++) {
            $s = new EncryptedStore('rtb_session', $handler, $encrypter);
            $s->setId($actualSessionId);
            $s->start();
            $r = Request::create('/two-factor-challenge/recovery', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'RaceAgent/1.0']);
            $r->setLaravelSession($s);
            $requests[] = ['store' => $s, 'req' => $r];
        }

        for ($i = 0; $i < 4; $i++) {
            $this->assertNotNull($twoFactorService->resolvePendingState($requests[$i]['req']));
            $this->assertFalse($twoFactorService->recordFailedChallengeAttempt($requests[$i]['req'], $user, 'bad code'));
        }

        // Percobaan ke-5 pada snapshot paralel wajib memutus sesi (terminated === true)
        $this->assertTrue($twoFactorService->recordFailedChallengeAttempt($requests[4]['req'], $user, 'bad code'));

        // Snapshot ke-6 yang masih membawa attempts=0 di memori tetap wajib ditolak oleh resolvePendingState()
        $this->assertNull($twoFactorService->resolvePendingState($requests[5]['req']));
    }

    public function test_concurrent_database_session_snapshot_cannot_replay_webauthn_assertion_and_locks_sign_count(): void
    {
        $user = User::factory()->anggota()->create(['password' => 'SecretPassword123!']);
        $device = $this->enrollBiometricDevice($user, 'Phone', initialSignCount: 5);

        $sessionManager = app('session');
        $encrypter = app('encrypter');
        $handler = $sessionManager->driver('database')->getHandler();
        $sessionId = str_repeat('w', 40);

        $webAuthnService = app(WebAuthnService::class);

        $storeInit = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeInit->setId($sessionId);
        $storeInit->start();
        $reqInit = Request::create(self::TEST_ORIGIN.'/two-factor-challenge/webauthn/options', 'POST');
        $reqInit->setLaravelSession($storeInit);

        $options = $webAuthnService->createAuthenticationOptions($user, $reqInit);
        $challenge = (string) $options['publicKey']['challenge'];
        $storeInit->save();

        $assertion = $this->buildAssertionPayload(
            challengeBase64Url: $challenge,
            origin: self::TEST_ORIGIN,
            rpId: self::TEST_RP_ID,
            credentialId: $device['credential_id_binary'],
            privateKey: $device['private_key'],
            signCount: 6,
        );

        // Dua request paralel membaca snapshot sesi yang sama sebelum session->save() berjalan
        $store1 = new EncryptedStore('rtb_session', $handler, $encrypter);
        $store1->setId($sessionId);
        $store1->start();
        $req1 = Request::create(self::TEST_ORIGIN.'/two-factor-challenge/webauthn/verify', 'POST');
        $req1->setLaravelSession($store1);

        $store2 = new EncryptedStore('rtb_session', $handler, $encrypter);
        $store2->setId($sessionId);
        $store2->start();
        $req2 = Request::create(self::TEST_ORIGIN.'/two-factor-challenge/webauthn/verify', 'POST');
        $req2->setLaravelSession($store2);

        $verified = $webAuthnService->verifyAuthentication($user, $req1, $assertion);
        $this->assertSame(6, $verified->sign_count);

        // Snapshot kedua dengan challenge & assertion yang sama wajib ditolak secara atomik
        $replayRejected = false;
        try {
            $webAuthnService->verifyAuthentication($user, $req2, $assertion);
        } catch (ValidationException) {
            $replayRejected = true;
        }
        $this->assertTrue($replayRejected);

        // Sesi baru dengan sign_count sama (6 <= 6) wajib memicu penolakan & log anomali sign_count
        $store3 = new EncryptedStore('rtb_session', $handler, $encrypter);
        $store3->setId(str_repeat('x', 40));
        $store3->start();
        $req3 = Request::create(self::TEST_ORIGIN.'/two-factor-challenge/webauthn/options', 'POST');
        $req3->setLaravelSession($store3);
        $challenge2 = (string) $webAuthnService->createAuthenticationOptions($user, $req3)['publicKey']['challenge'];

        $staleSignAssertion = $this->buildAssertionPayload(
            challengeBase64Url: $challenge2,
            origin: self::TEST_ORIGIN,
            rpId: self::TEST_RP_ID,
            credentialId: $device['credential_id_binary'],
            privateKey: $device['private_key'],
            signCount: 6,
        );

        $anomalyRejected = false;
        try {
            $webAuthnService->verifyAuthentication($user, $req3, $staleSignAssertion);
        } catch (ValidationException) {
            $anomalyRejected = true;
        }
        $this->assertTrue($anomalyRejected);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->id,
            'action' => ActivityLog::ACTION_2FA_SIGN_COUNT_ANOMALY,
        ]);
    }

    /**
     * @return array{credential_id_binary: string, private_key: OpenSSLAsymmetricKey, public_key: OpenSSLAsymmetricKey}
     */
    private function enrollBiometricDevice(User $user, string $name, int $initialSignCount = 1): array
    {
        $keyPair = $this->generateEcKeyPair();
        $credentialId = random_bytes(32);
        $details = openssl_pkey_get_details($keyPair['public']);

        $cred = new WebAuthnCredential(['name' => $name]);
        $cred->user_id = $user->id;
        $cred->credential_id = WebAuthnService::base64UrlEncode($credentialId);
        $cred->credential_id_hash = hash('sha256', $credentialId);
        $cred->public_key_pem = (string) $details['key'];
        $cred->sign_count = $initialSignCount;
        $cred->transports = ['internal'];
        $cred->save();

        if ($user->two_factor_enabled_at === null) {
            $user->two_factor_enabled_at = now();
            $user->save();
        }

        return [
            'credential_id_binary' => $credentialId,
            'private_key' => $keyPair['private'],
            'public_key' => $keyPair['public'],
        ];
    }

    /**
     * @return array{private: OpenSSLAsymmetricKey, public: OpenSSLAsymmetricKey}
     */
    private function generateEcKeyPair(): array
    {
        $args = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];

        $privateKey = @openssl_pkey_new($args);
        if ($privateKey === false) {
            foreach ([
                'C:/xampp/php/extras/ssl/openssl.cnf',
                'C:/xampp/php/extras/openssl/openssl.cnf',
                'C:/xampp/apache/conf/openssl.cnf',
            ] as $cnfPath) {
                if (is_file($cnfPath)) {
                    $privateKey = openssl_pkey_new($args + ['config' => $cnfPath]);
                    if ($privateKey !== false) {
                        break;
                    }
                }
            }
        }

        $this->assertNotFalse($privateKey);

        $details = openssl_pkey_get_details($privateKey);
        $this->assertIsArray($details);

        $publicKey = openssl_pkey_get_public((string) $details['key']);
        $this->assertNotFalse($publicKey);

        return [
            'private' => $privateKey,
            'public' => $publicKey,
        ];
    }

    /**
     * @return array{clientDataJSON: string, attestationObject: string}
     */
    private function buildRegistrationPayload(
        string $challengeBase64Url,
        string $origin,
        string $rpId,
        string $credentialId,
        OpenSSLAsymmetricKey $publicKey,
        int $signCount,
    ): array {
        $clientDataJson = (string) json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challengeBase64Url,
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $details = openssl_pkey_get_details($publicKey);
        $x = str_pad((string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad((string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $coseKey = $this->cborMap([
            1 => $this->cborInt(2),     // kty: EC2
            3 => $this->cborInt(-7),    // alg: ES256
            -1 => $this->cborInt(1),    // crv: P-256
            -2 => $this->cborBytes($x),
            -3 => $this->cborBytes($y),
        ]);

        $authData = hash('sha256', $rpId, true)
            .chr(0x45) // UP (0x01) + UV (0x04) + AT (0x40)
            .pack('N', $signCount)
            .str_repeat("\x00", 16) // AAGUID
            .pack('n', strlen($credentialId))
            .$credentialId
            .$coseKey;

        $attestationObject = $this->cborMap([
            'fmt' => $this->cborText('none'),
            'attStmt' => $this->cborMap([]),
            'authData' => $this->cborBytes($authData),
        ]);

        return [
            'clientDataJSON' => WebAuthnService::base64UrlEncode($clientDataJson),
            'attestationObject' => WebAuthnService::base64UrlEncode($attestationObject),
        ];
    }

    /**
     * @return array{id: string, rawId: string, clientDataJSON: string, authenticatorData: string, signature: string}
     */
    private function buildAssertionPayload(
        string $challengeBase64Url,
        string $origin,
        string $rpId,
        string $credentialId,
        OpenSSLAsymmetricKey $privateKey,
        int $signCount,
    ): array {
        $clientDataJson = (string) json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challengeBase64Url,
            'origin' => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);

        $authenticatorData = hash('sha256', $rpId, true)
            .chr(0x05) // UP (0x01) + UV (0x04)
            .pack('N', $signCount);

        $signedData = $authenticatorData.hash('sha256', $clientDataJson, true);
        $signature = '';
        $ok = openssl_sign($signedData, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        $this->assertTrue($ok);

        $encodedId = WebAuthnService::base64UrlEncode($credentialId);

        return [
            'id' => $encodedId,
            'rawId' => $encodedId,
            'clientDataJSON' => WebAuthnService::base64UrlEncode($clientDataJson),
            'authenticatorData' => WebAuthnService::base64UrlEncode($authenticatorData),
            'signature' => WebAuthnService::base64UrlEncode($signature),
        ];
    }

    private function cborHead(int $majorType, int $value): string
    {
        $prefix = $majorType << 5;
        if ($value < 24) {
            return chr($prefix | $value);
        }
        if ($value < 256) {
            return chr($prefix | 24).chr($value);
        }

        return chr($prefix | 25).pack('n', $value);
    }

    private function cborInt(int $value): string
    {
        if ($value >= 0) {
            return $this->cborHead(0, $value);
        }

        return $this->cborHead(1, -1 - $value);
    }

    private function cborBytes(string $bytes): string
    {
        return $this->cborHead(2, strlen($bytes)).$bytes;
    }

    private function cborText(string $text): string
    {
        return $this->cborHead(3, strlen($text)).$text;
    }

    /**
     * @param  array<int|string, string>  $items
     */
    private function cborMap(array $items): string
    {
        $out = $this->cborHead(5, count($items));
        foreach ($items as $key => $encodedValue) {
            $out .= is_int($key) ? $this->cborInt($key) : $this->cborText($key);
            $out .= $encodedValue;
        }

        return $out;
    }
}
