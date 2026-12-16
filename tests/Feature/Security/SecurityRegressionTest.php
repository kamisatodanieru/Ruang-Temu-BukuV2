<?php

namespace Tests\Feature\Security;

use App\Enums\FineStatus;
use App\Enums\LoanStatus;
use App\Enums\UserStatus;
use App\Http\Middleware\ValidateCsrfToken as AppValidateCsrfToken;
use App\Models\ActivityLog;
use App\Models\Book;
use App\Models\Category;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogger;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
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
        $this->assertStringNotContainsString('fonts.googleapis.com', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('fonts.gstatic.com', (string) $response->headers->get('Content-Security-Policy'));
        $response->assertDontSee('fonts.googleapis.com', false);
        $response->assertDontSee('fonts.gstatic.com', false);
        $response->assertHeaderMissing('X-Powered-By');

        $loginResponse = $this->get(route('login'));
        $loginResponse->assertOk();
        $loginResponse->assertDontSee('fonts.googleapis.com', false);
        $loginResponse->assertDontSee('fonts.gstatic.com', false);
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
            'identity_number' => '2301010077',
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
        $this->assertStringNotContainsString(
            'perangkat/peramban',
            (string) $hijackRes->getSession()->get('errors')?->first('email')
        );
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

    public function test_health_endpoint_is_disabled_local_serve_is_disabled_and_csp_and_rate_headers_are_tightened(): void
    {
        // Endpoint /up bawaan Laravel dinonaktifkan dan 404 tetap menerima global security headers
        $healthRes = $this->get('/up');
        $healthRes->assertNotFound();
        $healthRes->assertHeader('X-Content-Type-Options', 'nosniff');
        $healthRes->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $healthRes->assertHeaderMissing('X-Powered-By');

        $this->assertFalse((bool) config('filesystems.disks.local.serve'));
        $this->assertFalse(Route::has('storage.local'));

        // Halaman publik (/catalog) tidak membocorkan vendor Midtrans pada CSP, tanpa X-RateLimit-*, dan bebas komentar HTML
        config(['midtrans.is_production' => false]);
        $catalogRes = $this->get(route('catalog.index'));
        $catalogRes->assertOk();
        $catalogRes->assertHeaderMissing('X-RateLimit-Limit');
        $catalogRes->assertHeaderMissing('X-RateLimit-Remaining');
        $catalogRes->assertDontSee('<!--', false);

        $publicCsp = (string) $catalogRes->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('midtrans.com', $publicCsp);
        $this->assertStringContainsString("img-src 'self' data: blob:;", $publicCsp);

        // Origin Midtrans hanya dibuka di halaman pembayaran denda anggota dan mengikuti midtrans.is_production
        $member = User::factory()->anggota()->create();
        $loan = Loan::factory()->borrowed()->create(['member_id' => $member->id]);

        $sandboxLoanCsp = (string) $this->actingAs($member)
            ->get(route('member.loans.show', $loan))
            ->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://app.sandbox.midtrans.com', $sandboxLoanCsp);
        $this->assertStringNotContainsString('https://app.midtrans.com', $sandboxLoanCsp);

        config(['midtrans.is_production' => true]);
        $prodLoanCsp = (string) $this->actingAs($member)
            ->get(route('member.loans.show', $loan))
            ->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://app.midtrans.com', $prodLoanCsp);
        $this->assertStringNotContainsString('https://app.sandbox.midtrans.com', $prodLoanCsp);
    }

    public function test_external_referer_never_causes_open_redirect_across_get_validation_and_actions(): void
    {
        $admin = User::factory()->admin()->create();
        $petugas = User::factory()->petugas()->create();
        $member = User::factory()->anggota()->create();
        $bookPending = Book::factory()->create(['total_stock' => 3, 'available_stock' => 2]);
        $bookBorrowed = Book::factory()->create(['total_stock' => 3, 'available_stock' => 2]);

        $pendingLoan = Loan::factory()->create([
            'member_id' => $member->id,
            'book_id' => $bookPending->id,
        ]);
        $borrowedLoan = Loan::factory()->borrowed()->create([
            'member_id' => $member->id,
            'book_id' => $bookBorrowed->id,
        ]);

        $evilReferer = 'https://evil.attacker.test/phish';

        // 1. POST /forgot-password (guest) dengan Referer eksternal
        $forgotRes = $this->withHeaders(['Referer' => $evilReferer])
            ->post(route('password.email'), ['email' => 'nobody@example.com']);
        $forgotRes->assertRedirect(route('password.request'));
        $this->assertStringNotContainsString('evil.attacker.test', (string) $forgotRes->headers->get('Location'));

        // 2. POST /login (guest) gagal validasi dengan Referer eksternal tetap dijaga same-origin oleh middleware
        $loginFailRes = $this->withHeaders(['Referer' => $evilReferer])
            ->post(route('login'), [
                'email' => 'not-an-email',
                'password' => '',
            ]);
        $loginFailRes->assertStatus(302);
        $this->assertStringNotContainsString('evil.attacker.test', (string) $loginFailRes->headers->get('Location'));

        // 3. GET /admin/reports dengan parameter tanggal tidak valid + Referer eksternal
        $reportRes = $this->actingAs($admin)
            ->withHeaders(['Referer' => $evilReferer])
            ->get(route('admin.reports.index', ['start_date' => 'INVALID']));
        $reportRes->assertRedirect(route('admin.reports.index'));
        $this->assertStringNotContainsString('evil.attacker.test', (string) $reportRes->headers->get('Location'));

        // 4. PATCH request-return oleh anggota dengan Referer eksternal
        $returnReqRes = $this->actingAs($member)
            ->withHeaders(['Referer' => $evilReferer])
            ->patch(route('member.loans.request-return', $borrowedLoan));
        $returnReqRes->assertRedirect(route('member.loans.show', $borrowedLoan));
        $this->assertStringNotContainsString('evil.attacker.test', (string) $returnReqRes->headers->get('Location'));

        // 5. PATCH approve oleh petugas dengan Referer eksternal
        $approveRes = $this->actingAs($petugas)
            ->withHeaders(['Referer' => $evilReferer])
            ->patch(route('staff.loans.approve', $pendingLoan));
        $approveRes->assertRedirect(route('staff.loans.show', $pendingLoan));
        $this->assertStringNotContainsString('evil.attacker.test', (string) $approveRes->headers->get('Location'));
    }

    public function test_login_rejects_oversized_password_above_64_characters(): void
    {
        $res = $this->from(route('login'))->post(route('login'), [
            'email' => 'member@example.com',
            'password' => str_repeat('A', 65),
        ]);

        $res->assertRedirect(route('login'));
        $res->assertSessionHasErrors('password');
    }

    public function test_method_not_allowed_routes_return_custom_404_without_allow_header(): void
    {
        $postOnlyPaths = [
            '/admin/backups/prune',
            '/loans/1/approve',
            '/midtrans/notification',
        ];

        foreach ($postOnlyPaths as $path) {
            $guestRes = $this->get($path);
            $guestRes->assertNotFound();
            $guestRes->assertHeaderMissing('Allow');
            $guestRes->assertSee('Halaman Tidak Ditemukan');
            $guestRes->assertSee('Ruang Temu Buku');
            $guestRes->assertDontSee('<!--', false);
        }

        // Anggota login pun tidak boleh menerima 405 + Allow pada endpoint admin
        $member = User::factory()->anggota()->create();
        $memberRes = $this->actingAs($member)->get('/admin/backups/prune');
        $memberRes->assertNotFound();
        $memberRes->assertHeaderMissing('Allow');

        // Permintaan JSON juga mengembalikan 404 bersih tanpa Allow
        $jsonRes = $this->getJson('/midtrans/notification');
        $jsonRes->assertNotFound();
        $jsonRes->assertHeaderMissing('Allow');
    }

    public function test_xsrf_token_cookie_is_disabled_and_custom_error_pages_render_without_laravel_fingerprint(): void
    {
        $csrfMiddleware = app(AppValidateCsrfToken::class);
        $this->assertFalse($csrfMiddleware->shouldAddXsrfTokenCookie());

        foreach ([route('catalog.index'), route('login')] as $url) {
            $res = $this->get($url);
            $res->assertOk();
            $res->assertCookieMissing('XSRF-TOKEN');
        }

        // 404 kustom
        $notFoundRes = $this->get('/rute-tidak-tersedia-sama-sekali');
        $notFoundRes->assertNotFound();
        $notFoundRes->assertSee('Halaman Tidak Ditemukan');
        $notFoundRes->assertDontSee('Laravel');

        // 403 kustom (tanpa pesan teknis default)
        $member = User::factory()->anggota()->create();
        $forbiddenRes = $this->actingAs($member)->get(route('admin.users.index'));
        $forbiddenRes->assertForbidden();
        $forbiddenRes->assertSee('Akses Ditolak');
        $forbiddenRes->assertDontSee('This action is unauthorized');

        // 419 kustom (tanpa teks khas "Page Expired")
        $html419 = view('errors.419')->render();
        $this->assertStringContainsString('Sesi Formulir Berakhir', $html419);
        $this->assertStringNotContainsString('Page Expired', $html419);
        $this->assertStringNotContainsString('Laravel', $html419);
    }

    public function test_js_bundles_are_isolated_between_public_admin_and_payment_pages(): void
    {
        $manifestPath = public_path('build/manifest.json');
        $this->assertFileExists($manifestPath);

        /** @var array<string, array{file?: string}> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $appFile = (string) ($manifest['resources/js/app.js']['file'] ?? '');
        $adminFile = (string) ($manifest['resources/js/admin.js']['file'] ?? '');
        $paymentFile = (string) ($manifest['resources/js/payment.js']['file'] ?? '');

        $this->assertNotSame('', $appFile);
        $this->assertNotSame('', $adminFile);
        $this->assertNotSame('', $paymentFile);

        // Isi bundle publik app.js tidak boleh membawa kode admin, Midtrans, atau Axios
        $publicBundleContent = (string) file_get_contents(public_path('build/'.$appFile));
        $this->assertStringNotContainsString('rtb-access-review-modal', $publicBundleContent);
        $this->assertStringNotContainsString('backup-weekly', $publicBundleContent);
        $this->assertStringNotContainsString('window.snap', $publicBundleContent);
        $this->assertStringNotContainsString('XMLHttpRequest', $publicBundleContent);

        // Guest hanya menerima app.js
        $catalogRes = $this->get(route('catalog.index'));
        $catalogRes->assertOk();
        $catalogRes->assertSee($appFile, false);
        $catalogRes->assertDontSee($adminFile, false);
        $catalogRes->assertDontSee($paymentFile, false);

        // Member tanpa denda tidak menerima admin.js maupun payment.js
        $member = User::factory()->anggota()->create();
        $loanNoFine = Loan::factory()->borrowed()->create(['member_id' => $member->id]);
        $loanNoFineRes = $this->actingAs($member)->get(route('member.loans.show', $loanNoFine));
        $loanNoFineRes->assertOk();
        $loanNoFineRes->assertSee($appFile, false);
        $loanNoFineRes->assertDontSee($adminFile, false);
        $loanNoFineRes->assertDontSee($paymentFile, false);

        // Member dengan denda aktif menerima app.js + payment.js (tetap tanpa admin.js)
        $loanWithFine = Loan::factory()->returned()->create(['member_id' => $member->id]);
        Fine::query()->create([
            'loan_id' => $loanWithFine->id,
            'member_id' => $member->id,
            'overdue_days' => 3,
            'fine_per_day' => 1000,
            'total_amount' => 3000,
            'status' => FineStatus::Unpaid,
        ]);
        $loanFineRes = $this->actingAs($member)->get(route('member.loans.show', $loanWithFine));
        $loanFineRes->assertOk();
        $loanFineRes->assertSee($appFile, false);
        $loanFineRes->assertSee($paymentFile, false);
        $loanFineRes->assertDontSee($adminFile, false);

        // Admin menerima app.js + admin.js (tanpa payment.js)
        $admin = User::factory()->admin()->create();
        $adminRes = $this->actingAs($admin)->get(route('admin.users.index'));
        $adminRes->assertOk();
        $adminRes->assertSee($appFile, false);
        $adminRes->assertSee($adminFile, false);
        $adminRes->assertDontSee($paymentFile, false);
    }

    public function test_admin_controllers_convert_unique_constraint_race_into_validation_error(): void
    {
        $admin = User::factory()->admin()->create();
        $memberRoleId = Role::query()->where('name', 'anggota')->value('id');
        $category = Category::factory()->create();

        // 1. Race condition duplikasi email pada Admin\UserController::store()
        $userRaceInjected = false;
        User::creating(function (User $model) use (&$userRaceInjected, $memberRoleId): void {
            if (! $userRaceInjected && $model->email === 'race.user@example.com') {
                $userRaceInjected = true;
                DB::table('users')->insert([
                    'role_id' => $memberRoleId,
                    'name' => 'Concurrent User',
                    'email' => 'race.user@example.com',
                    'password' => Hash::make('ConcurrentPass123!'),
                    'status' => UserStatus::Active->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $userRes = $this->actingAs($admin)
            ->from(route('admin.users.index'))
            ->post(route('admin.users.store'), [
                'name' => 'Race Test User',
                'email' => 'race.user@example.com',
                'role' => 'anggota',
                'password' => 'ValidLongPassword123!',
                'password_confirmation' => 'ValidLongPassword123!',
            ]);
        $userRes->assertRedirect(route('admin.users.index'));
        $userRes->assertSessionHasErrors('email');

        // 2. Race condition duplikasi nama kategori pada Admin\CategoryController::store()
        $categoryRaceInjected = false;
        Category::creating(function (Category $model) use (&$categoryRaceInjected): void {
            if (! $categoryRaceInjected && $model->name === 'Kategori Race Unik') {
                $categoryRaceInjected = true;
                DB::table('categories')->insert([
                    'name' => 'Kategori Race Unik',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $categoryRes = $this->actingAs($admin)
            ->from(route('admin.categories.index'))
            ->post(route('admin.categories.store'), [
                'name' => 'Kategori Race Unik',
            ]);
        $categoryRes->assertRedirect(route('admin.categories.index'));
        $categoryRes->assertSessionHasErrors('name');

        // 3. Race condition duplikasi ISBN pada Admin\BookController::store()
        $bookRaceInjected = false;
        Book::creating(function (Book $model) use (&$bookRaceInjected, $category): void {
            if (! $bookRaceInjected && $model->isbn === '978-602-0000-999') {
                $bookRaceInjected = true;
                DB::table('books')->insert([
                    'category_id' => $category->id,
                    'title' => 'Buku Konkuren',
                    'author' => 'Penulis Konkuren',
                    'isbn' => '978-602-0000-999',
                    'total_stock' => 2,
                    'available_stock' => 2,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $bookRes = $this->actingAs($admin)
            ->from(route('admin.books.create'))
            ->post(route('admin.books.store'), [
                'category_id' => $category->id,
                'title' => 'Buku Race ISBN',
                'author' => 'Penulis Uji',
                'isbn' => '978-602-0000-999',
                'total_stock' => 3,
            ]);
        $bookRes->assertRedirect(route('admin.books.create'));
        $bookRes->assertSessionHasErrors('isbn');
    }

    public function test_database_ssl_verify_trustedproxy_and_htaccess_hardening_defaults(): void
    {
        // 1. config/database.php default MYSQL_ATTR_SSL_VERIFY_SERVER_CERT harus true
        $dbConfigRaw = (string) file_get_contents(config_path('database.php'));
        $this->assertStringNotContainsString("env('MYSQL_ATTR_SSL_VERIFY_SERVER_CERT', false)", $dbConfigRaw);
        $this->assertStringContainsString("env('MYSQL_ATTR_SSL_VERIFY_SERVER_CERT', true)", $dbConfigRaw);

        // 2. config/trustedproxy.php menolak wildcard '*'
        $tpRaw = (string) file_get_contents(config_path('trustedproxy.php'));
        $this->assertStringContainsString("\$proxy !== '*'", $tpRaw);

        // 3. .htaccess root, public/.htaccess, storage/app/public/.htaccess, dan direktori privat memiliki pelindung non-rewrite & nosniff
        $rootHtaccess = (string) file_get_contents(base_path('.htaccess'));
        $publicHtaccess = (string) file_get_contents(public_path('.htaccess'));
        $uploadHtaccess = (string) file_get_contents(storage_path('app/public/.htaccess'));

        $this->assertStringContainsString('<FilesMatch', $rootHtaccess);
        $this->assertStringContainsString('Require all denied', $rootHtaccess);
        $this->assertStringContainsString('<FilesMatch', $publicHtaccess);
        $this->assertStringContainsString('X-Content-Type-Options "nosniff"', $publicHtaccess);
        $this->assertStringContainsString('Strict-Transport-Security "max-age=31536000; includeSubDomains"', $publicHtaccess);
        $this->assertStringContainsString('(?i)', $uploadHtaccess);
        $this->assertStringContainsString('X-Content-Type-Options "nosniff"', $uploadHtaccess);
        $this->assertStringContainsString('Strict-Transport-Security "max-age=31536000; includeSubDomains"', $uploadHtaccess);

        $this->assertFileExists(database_path('.htaccess'));
        $this->assertFileExists(storage_path('app/private/.htaccess'));
        $this->assertFileExists(storage_path('logs/.htaccess'));
        $this->assertFileExists(storage_path('framework/.htaccess'));
    }

    public function test_throttle_cannot_be_disabled_outside_local_environment(): void
    {
        config(['app.disable_throttle_local' => true]);
        $this->assertFalse($this->app->environment('local'));

        for ($i = 1; $i <= 6; $i++) {
            $response = $this->post(route('password.email'), [
                'email' => "ratelimit-check-{$i}@example.test",
            ]);
            $this->assertNotSame(429, $response->status(), "Request ke-{$i} seharusnya belum terkena throttle 429.");
        }

        $blockedResponse = $this->post(route('password.email'), [
            'email' => 'ratelimit-check-7@example.test',
        ]);
        $blockedResponse->assertStatus(429);
    }
}
