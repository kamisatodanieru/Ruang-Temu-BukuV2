<?php

namespace Tests\Feature\Security;

use App\Enums\LoanStatus;
use App\Enums\UserStatus;
use App\Models\ActivityLog;
use App\Models\Book;
use App\Models\Category;
use App\Models\Loan;
use App\Models\User;
use App\Services\ActivityLogger;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_security_headers_are_applied_to_responses(): void
    {
        $response = $this->get(route('catalog.index'));

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $this->assertNotEmpty($response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("default-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $response->assertHeaderMissing('X-Powered-By');
    }

    public function test_all_response_cookies_have_httponly_flag_and_redirects_have_empty_body(): void
    {
        $response = $this->get(route('login'));
        $response->assertOk();

        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertTrue(
                $cookie->isHttpOnly(),
                "Cookie [{$cookie->getName()}] harus memiliki flag HttpOnly."
            );
        }

        $user = User::factory()->anggota()->create([
            'password' => 'Password123!',
        ]);

        $redirectResponse = $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'Password123!',
        ]);

        $redirectResponse->assertRedirect(route('dashboard'));
        $this->assertSame('', $redirectResponse->getContent());
    }

    public function test_rendered_views_do_not_leak_suspicious_user_html_comments(): void
    {
        $user = User::factory()->admin()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('<!-- User Footer Card -->', false);
    }

    public function test_mass_assignment_safeguards_prevent_privileged_attribute_injection(): void
    {
        $user = new User([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'SecretPass123!',
            'role_id' => 99,
            'status' => UserStatus::Inactive->value,
        ]);
        $this->assertNull($user->role_id);
        $this->assertNull($user->getAttributes()['status'] ?? null);

        $category = Category::factory()->create();
        $book = new Book([
            'category_id' => $category->id,
            'title' => 'Judul Buku',
            'author' => 'Penulis',
            'total_stock' => 5,
            'available_stock' => 999,
        ]);
        $this->assertNull($book->getAttributes()['available_stock'] ?? null);

        $loan = new Loan([
            'member_id' => 1,
            'book_id' => 1,
            'requested_at' => now(),
            'status' => LoanStatus::Returned->value,
            'approved_by' => 1,
            'returned_confirmed_by' => 1,
        ]);
        $this->assertNull($loan->getAttributes()['status'] ?? null);
        $this->assertNull($loan->approved_by);
        $this->assertNull($loan->returned_confirmed_by);
    }

    public function test_audit_logs_never_contain_plaintext_passwords_or_tokens(): void
    {
        $plainPassword = 'UltraSecretPassword987!';

        $this->post(route('register'), [
            'name' => 'Anggota Baru',
            'email' => 'anggota@example.com',
            'password' => $plainPassword,
            'password_confirmation' => $plainPassword,
        ]);

        $logs = ActivityLog::query()->pluck('description')->implode(' ');

        $this->assertStringNotContainsString($plainPassword, $logs);
    }

    public function test_dark_mode_toggle_is_rendered_on_app_and_guest_layouts(): void
    {
        $catalogRes = $this->get(route('catalog.index'));
        $catalogRes->assertOk();
        $catalogRes->assertSee('id="theme-toggle-btn"', false);
        $catalogRes->assertSee('data-action="toggle-theme"', false);

        $loginRes = $this->get(route('login'));
        $loginRes->assertOk();
        $loginRes->assertSee('id="theme-toggle-btn"', false);
        $loginRes->assertSee('data-action="toggle-theme"', false);
    }

    public function test_password_visibility_toggle_is_rendered_on_auth_and_profile_forms(): void
    {
        $loginRes = $this->get(route('login'));
        $loginRes->assertOk();
        $loginRes->assertSee('data-password-toggle="password"', false);
        $loginRes->assertSee('eye-icon', false);
        $loginRes->assertSee('eye-slash-icon', false);

        $registerRes = $this->get(route('register'));
        $registerRes->assertOk();
        $registerRes->assertSee('data-password-toggle="password"', false);
        $registerRes->assertSee('data-password-toggle="password_confirmation"', false);

        $user = User::factory()->anggota()->create();
        $profileRes = $this->actingAs($user)->get(route('profile.edit'));
        $profileRes->assertOk();
        $profileRes->assertSee('data-password-toggle="current_password"', false);
        $profileRes->assertSee('data-password-toggle="password"', false);
        $profileRes->assertSee('data-password-toggle="password_confirmation"', false);
    }

    public function test_csp_enforces_per_request_script_nonce_without_unsafe_inline_or_inline_handlers(): void
    {
        $res1 = $this->get(route('catalog.index'));
        $res2 = $this->get(route('login'));
        $res3 = $this->get(route('register'));

        foreach ([$res1, $res2, $res3] as $response) {
            $response->assertOk();
            $csp = (string) $response->headers->get('Content-Security-Policy');
            $this->assertMatchesRegularExpression('/script-src[^;]*\'nonce-([A-Za-z0-9+\/=_-]+)\'/', $csp);
            $this->assertDoesNotMatchRegularExpression('/script-src[^;]*\'unsafe-inline\'/', $csp);
            $this->assertMatchesRegularExpression('/style-src[^;]*\'nonce-([A-Za-z0-9+\/=_-]+)\'/', $csp);
            $this->assertDoesNotMatchRegularExpression('/style-src[^;]*\'unsafe-inline\'/', $csp);
            $response->assertDontSee('onclick=', false);
            $response->assertDontSee('style="', false);
        }

        preg_match('/script-src[^;]*\'nonce-([A-Za-z0-9+\/=_-]+)\'/', (string) $res1->headers->get('Content-Security-Policy'), $m1);
        preg_match('/script-src[^;]*\'nonce-([A-Za-z0-9+\/=_-]+)\'/', (string) $res2->headers->get('Content-Security-Policy'), $m2);

        $this->assertNotEmpty($m1[1] ?? '');
        $this->assertNotEmpty($m2[1] ?? '');
        $this->assertNotSame($m1[1], $m2[1]);

        $res1->assertSee('nonce="'.$m1[1].'"', false);
        $res2->assertSee('nonce="'.$m2[1].'"', false);
    }

    public function test_login_is_rate_limited_per_ip_against_password_spraying(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $res = $this->from(route('login'))->post(route('login'), [
                'email' => "spray_target_{$i}@example.com",
                'password' => 'WrongPassword123!',
            ]);
        }

        $blockedRes = $this->from(route('login'))->post(route('login'), [
            'email' => 'another_target@example.com',
            'password' => 'WrongPassword123!',
        ]);

        $this->assertGuest();
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) $blockedRes->getSession()->get('errors')?->first('email')
        );
    }

    public function test_search_filters_escape_sql_like_wildcards(): void
    {
        $category = Category::factory()->create(['name' => 'Sains']);
        Book::factory()->create([
            'category_id' => $category->id,
            'title' => 'Buku Normal Tanpa Persen',
            'author' => 'Penulis A',
        ]);

        $response = $this->get(route('catalog.index', ['search' => '%']));
        $response->assertOk();
        $response->assertDontSee('Buku Normal Tanpa Persen');
    }

    public function test_https_urls_and_secure_cookies_are_enforced_when_https_is_enabled(): void
    {
        if (! str_starts_with((string) config('app.url'), 'https://')) {
            $this->markTestSkipped('APP_URL is not configured with HTTPS.');
        }

        $this->assertStringStartsWith('https://', route('catalog.index'));

        $response = $this->get(route('login'));
        $response->assertOk();

        $cookies = $response->headers->getCookies();
        $this->assertNotEmpty($cookies);

        foreach ($cookies as $cookie) {
            $this->assertTrue(
                $cookie->isHttpOnly(),
                "Cookie [{$cookie->getName()}] harus memiliki flag HttpOnly."
            );
            $this->assertTrue(
                $cookie->isSecure(),
                "Cookie [{$cookie->getName()}] harus memiliki flag Secure."
            );
        }
    }

    public function test_activity_logger_strips_control_characters_and_crlf_from_description_and_user_agent(): void
    {
        $user = User::factory()->anggota()->create();
        $request = Request::create('/login', 'POST', [], [], [], [
            'HTTP_USER_AGENT' => "Mozilla/5.0\r\nX-Injected-Header: evil\x00Browser",
            'REMOTE_ADDR' => '127.0.0.1',
        ]);

        $log = ActivityLogger::record(
            action: "auth.login\r\n",
            description: "Baris 1\r\nFAKE LOG\x00Selesai",
            subject: $user,
            actor: $user,
            request: $request,
        );

        $this->assertSame('auth.login', $log->action);
        $this->assertSame('Baris 1 FAKE LOG Selesai', $log->description);
        $this->assertSame('Mozilla/5.0 X-Injected-Header: evil Browser', $log->user_agent);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', (string) $log->description);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', (string) $log->user_agent);
    }

    public function test_session_hijack_via_user_agent_change_terminates_session_and_logs_audit(): void
    {
        $member = User::factory()->anggota()->create([
            'password' => 'MemberPass12345!',
        ]);

        // Login dari peramban A
        $this->withHeaders(['User-Agent' => 'BrowserA/1.0'])
            ->post(route('login'), [
                'email' => $member->email,
                'password' => 'MemberPass12345!',
            ])
            ->assertRedirect(route('dashboard'));

        $this->withHeaders(['User-Agent' => 'BrowserA/1.0'])
            ->get(route('dashboard'))
            ->assertOk();

        // Request berikutnya menggunakan sesi yang sama tetapi dari peramban B -> wajib diputus
        $hijackRes = $this->withHeaders(['User-Agent' => 'AttackerCurl/9.9'])
            ->get(route('dashboard'));

        $hijackRes->assertRedirect(route('login'));
        $hijackRes->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $member->id,
            'action' => 'auth.session_hijack_suspected',
        ]);
    }

    public function test_absolute_session_timeout_terminates_session_even_when_active(): void
    {
        config(['session.absolute_lifetime' => 60]);

        $member = User::factory()->anggota()->create([
            'password' => 'MemberPass12345!',
        ]);

        $this->withHeaders(['User-Agent' => 'BrowserA/1.0'])
            ->post(route('login'), [
                'email' => $member->email,
                'password' => 'MemberPass12345!',
            ])
            ->assertRedirect(route('dashboard'));

        // Masih di bawah 60 menit -> tetap valid
        $this->travel(30)->minutes();
        $this->withHeaders(['User-Agent' => 'BrowserA/1.0'])
            ->get(route('dashboard'))
            ->assertOk();

        // Melewati 60 menit sejak login awal -> wajib diputus meskipun baru saja aktif
        $this->travel(31)->minutes();
        $expiredRes = $this->withHeaders(['User-Agent' => 'BrowserA/1.0'])
            ->get(route('dashboard'));

        $expiredRes->assertRedirect(route('login'));
        $expiredRes->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $member->id,
            'action' => 'auth.session_expired',
        ]);
    }

    public function test_authenticated_pages_return_no_store_cache_headers_and_authenticate_session_rejects_stale_password_hash(): void
    {
        $member = User::factory()->anggota()->create([
            'password' => 'InitialPass12345!',
        ]);

        $this->withHeaders(['User-Agent' => 'BrowserA/1.0'])
            ->post(route('login'), [
                'email' => $member->email,
                'password' => 'InitialPass12345!',
            ])
            ->assertRedirect(route('dashboard'));

        $dashboardRes = $this->withHeaders(['User-Agent' => 'BrowserA/1.0'])
            ->get(route('dashboard'));
        $dashboardRes->assertOk();

        $cacheControl = (string) $dashboardRes->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $dashboardRes->assertHeader('Pragma', 'no-cache');

        // Jika password diubah dari luar sesi (DB hash berubah), AuthenticateSession wajib memutus sesi
        $member->forceFill([
            'password' => Hash::make('ChangedFromAnotherDevice123!'),
        ])->save();

        Auth::forgetGuards();

        $staleRes = $this->withHeaders(['User-Agent' => 'BrowserA/1.0'])
            ->get(route('dashboard'));
        $staleRes->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_remember_me_is_blocked_for_admin_and_petugas_but_allowed_for_anggota(): void
    {
        $admin = User::factory()->admin()->create(['password' => 'AdminPass12345!']);
        $petugas = User::factory()->petugas()->create(['password' => 'PetugasPass12345!']);
        $anggota = User::factory()->anggota()->create(['password' => 'AnggotaPass12345!']);

        $recallerName = Auth::guard('web')->getRecallerName();

        // Admin & Petugas mencentang remember -> cookie recaller tidak boleh diterbitkan
        $adminLogin = $this->post(route('login'), [
            'email' => $admin->email,
            'password' => 'AdminPass12345!',
            'remember' => 'on',
        ]);
        $adminLogin->assertRedirect(route('dashboard'));
        $adminLogin->assertCookieMissing($recallerName);
        $this->post(route('logout'));

        $petugasLogin = $this->post(route('login'), [
            'email' => $petugas->email,
            'password' => 'PetugasPass12345!',
            'remember' => 'on',
        ]);
        $petugasLogin->assertRedirect(route('dashboard'));
        $petugasLogin->assertCookieMissing($recallerName);
        $this->post(route('logout'));

        // Anggota mencentang remember -> cookie recaller diizinkan
        $anggotaLogin = $this->post(route('login'), [
            'email' => $anggota->email,
            'password' => 'AnggotaPass12345!',
            'remember' => 'on',
        ]);
        $anggotaLogin->assertRedirect(route('dashboard'));
        $anggotaLogin->assertCookie($recallerName);
    }
}
