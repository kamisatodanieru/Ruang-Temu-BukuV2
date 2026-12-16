<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\CaptchaService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CaptchaSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        config(['captcha.enabled' => true]);
    }

    /**
     * @return array{0: TestResponse, 1: string}
     */
    private function fetchCaptchaAndCaptureCode(string $context, ?string $token = null): array
    {
        $capturedCode = null;
        $realService = new CaptchaService;

        $this->instance(CaptchaService::class, new class($capturedCode, $realService) extends CaptchaService
        {
            public function __construct(private ?string &$captured, private CaptchaService $inner) {}

            public function generate(Request $request, string $context, ?string $token = null): string
            {
                $this->captured = $this->inner->generate($request, $context, $token);

                return $this->captured;
            }
        });

        $params = ['context' => $context];
        if ($token !== null) {
            $params['token'] = $token;
        }

        $response = $this->get(route('captcha.image', $params));

        return [$response, (string) $capturedCode];
    }

    public function test_login_and_register_pages_render_captcha_field_when_enabled(): void
    {
        $loginRes = $this->get(route('login'));
        $loginRes->assertOk();
        $this->assertStringContainsString('no-store', (string) $loginRes->headers->get('Cache-Control'));
        $loginRes->assertSee('id="captcha-image-login"', false);
        $loginRes->assertSee('data-captcha-refresh="captcha-image-login"', false);
        $loginRes->assertSee('name="captcha"', false);
        $loginRes->assertSee('name="captcha_token"', false);

        $registerRes = $this->get(route('register'));
        $registerRes->assertOk();
        $this->assertStringContainsString('no-store', (string) $registerRes->headers->get('Cache-Control'));
        $registerRes->assertSee('id="captcha-image-register"', false);
        $registerRes->assertSee('data-captcha-refresh="captcha-image-register"', false);
        $registerRes->assertSee('name="captcha"', false);
        $registerRes->assertSee('name="captcha_token"', false);
    }

    public function test_captcha_endpoint_returns_valid_non_cacheable_png_and_rejects_invalid_context(): void
    {
        foreach (['login', 'register', 'forgot-password'] as $context) {
            [$res, $code] = $this->fetchCaptchaAndCaptureCode($context);

            $res->assertOk();
            $res->assertHeader('Content-Type', 'image/png');
            $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
            $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", (string) $res->getContent());
            $this->assertSame((int) config('captcha.length', 6), strlen($code));
            $this->assertMatchesRegularExpression('/[A-Z]/', $code);
            $this->assertMatchesRegularExpression('/[a-z]/', $code);
            $this->assertMatchesRegularExpression('/[2-9]/', $code);
        }

        $this->get('/captcha/other')->assertNotFound();
    }

    public function test_login_requires_valid_single_use_captcha_and_consumes_on_failure(): void
    {
        $user = User::factory()->anggota()->create([
            'email' => 'captcha.login@example.com',
            'password' => 'CorrectPassphrase123!',
        ]);

        // 1. Kosong -> ditolak
        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();

        // 2. Salah -> ditolak
        [$_, $code1] = $this->fetchCaptchaAndCaptureCode('login');
        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
                'captcha' => 'WRONG1',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();

        // Kode lama langsung hangus setelah gagal
        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
                'captcha' => $code1,
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();

        // 3. CAPTCHA benar + password salah -> login gagal, CAPTCHA tetap hangus (anti-replay)
        [$_, $code2] = $this->fetchCaptchaAndCaptureCode('login');
        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'WrongPassword123!',
                'captcha' => $code2,
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
                'captcha' => $code2,
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();

        // 4a. CAPTCHA salah kapitalisasi (case-sensitive) -> ditolak dan hangus
        [$_, $code3] = $this->fetchCaptchaAndCaptureCode('login');
        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
                'captcha' => strtoupper($code3),
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();

        // 4b. CAPTCHA benar (persis sesuai huruf besar/kecil/angka) + password benar -> sukses
        [$_, $code4] = $this->fetchCaptchaAndCaptureCode('login');
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'CorrectPassphrase123!',
            'captcha' => $code4,
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_register_requires_valid_single_use_context_isolated_captcha(): void
    {
        // 1. CAPTCHA konteks login tidak dapat dipakai untuk register (cross-context isolation)
        [$_, $loginCode] = $this->fetchCaptchaAndCaptureCode('login');
        $this->from(route('register'))
            ->post(route('register'), [
                'name' => 'Anggota Uji',
                'email' => 'uji.register@example.com',
                'identity_number' => '2301010099',
                'password' => 'RegisterSecret12345!',
                'password_confirmation' => 'RegisterSecret12345!',
                'captcha' => $loginCode,
            ])
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('captcha');

        // 2. Validasi field lain gagal tetap menghanguskan CAPTCHA register (anti-replay enumerasi)
        [$_, $regCode1] = $this->fetchCaptchaAndCaptureCode('register');
        $this->from(route('register'))
            ->post(route('register'), [
                'name' => 'Anggota Uji',
                'email' => 'uji.register@example.com',
                'identity_number' => '2301010099',
                'password' => 'pendek',
                'password_confirmation' => 'pendek',
                'captcha' => $regCode1,
            ])
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('password');

        $this->from(route('register'))
            ->post(route('register'), [
                'name' => 'Anggota Uji',
                'email' => 'uji.register@example.com',
                'identity_number' => '2301010099',
                'password' => 'RegisterSecret12345!',
                'password_confirmation' => 'RegisterSecret12345!',
                'captcha' => $regCode1,
            ])
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('captcha');

        // 3. CAPTCHA benar -> registrasi berhasil
        [$_, $regCode2] = $this->fetchCaptchaAndCaptureCode('register');
        $this->post(route('register'), [
            'name' => 'Anggota Uji',
            'email' => 'uji.register@example.com',
            'identity_number' => '2301010099',
            'password' => 'RegisterSecret12345!',
            'password_confirmation' => 'RegisterSecret12345!',
            'captcha' => $regCode2,
        ])->assertRedirect(route('login'));

        $this->assertDatabaseHas('users', [
            'email' => 'uji.register@example.com',
        ]);
    }

    public function test_expired_captcha_is_rejected_and_captcha_endpoint_is_throttled(): void
    {
        $user = User::factory()->anggota()->create([
            'email' => 'ttl.captcha@example.com',
            'password' => 'CorrectPassphrase123!',
        ]);

        [$_, $code] = $this->fetchCaptchaAndCaptureCode('login');

        // Lewati TTL 300 detik
        $this->travel(301)->seconds();

        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
                'captcha' => $code,
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();

        // Pastikan rate limit 30 req/menit aktif pada endpoint CAPTCHA
        for ($i = 1; $i < 30; $i++) {
            $this->get(route('captcha.image', ['context' => 'login']))->assertOk();
        }

        $this->get(route('captcha.image', ['context' => 'login']))->assertStatus(429);
    }

    public function test_captcha_excludes_visually_ambiguous_characters(): void
    {
        for ($i = 0; $i < 20; $i++) {
            [$res, $code] = $this->fetchCaptchaAndCaptureCode('login', "sample{$i}");

            $res->assertOk();
            $this->assertDoesNotMatchRegularExpression('/[01OoIiLlBSZbfn]/', $code);
            $this->assertMatchesRegularExpression('/[2-9]/', $code);
            $this->assertMatchesRegularExpression('/[A-Z]/', $code);
            $this->assertMatchesRegularExpression('/[a-z]/', $code);
        }
    }

    public function test_multi_tab_captcha_tokens_are_isolated_single_use_and_capped(): void
    {
        $user = User::factory()->anggota()->create([
            'email' => 'multitab.captcha@example.com',
            'password' => 'CorrectPassphrase123!',
        ]);

        // Tab 1 dan Tab 2 masing-masing memuat gambar CAPTCHA dengan token berbeda
        [$_, $codeTab1] = $this->fetchCaptchaAndCaptureCode('login', 'tab1token');
        [$_, $codeTab2] = $this->fetchCaptchaAndCaptureCode('login', 'tab2token');

        // Kode milik Tab 1 tidak boleh dipakai dengan token milik Tab 2 (dan langsung menghanguskan Tab 2)
        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
                'captcha' => $codeTab1,
                'captcha_token' => 'tab2token',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();

        // Token Tab 2 sudah hangus akibat kegagalan di atas
        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
                'captcha' => $codeTab2,
                'captcha_token' => 'tab2token',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();

        // Tab 1 tetap valid dan tidak tertimpa oleh Tab 2
        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'CorrectPassphrase123!',
            'captcha' => $codeTab1,
            'captcha_token' => 'tab1token',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);

        $this->post(route('logout'));

        // Batas maksimal 3 token aktif: token ke-4 menggusur token ke-1
        [$_, $codeCap1] = $this->fetchCaptchaAndCaptureCode('login', 'cap1');
        $this->fetchCaptchaAndCaptureCode('login', 'cap2');
        $this->fetchCaptchaAndCaptureCode('login', 'cap3');
        $this->fetchCaptchaAndCaptureCode('login', 'cap4');

        $this->from(route('login'))
            ->post(route('login'), [
                'email' => $user->email,
                'password' => 'CorrectPassphrase123!',
                'captcha' => $codeCap1,
                'captcha_token' => 'cap1',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('captcha');
        $this->assertGuest();
    }

    public function test_forgot_password_renders_and_enforces_single_use_context_isolated_captcha(): void
    {
        $user = User::factory()->anggota()->create([
            'email' => 'forgot.captcha@example.com',
        ]);

        $pageRes = $this->get(route('password.request'));
        $pageRes->assertOk();
        $this->assertStringContainsString('no-store', (string) $pageRes->headers->get('Cache-Control'));
        $pageRes->assertSee('id="captcha-image-forgot-password"', false);
        $pageRes->assertSee('name="captcha"', false);
        $pageRes->assertSee('name="captcha_token"', false);

        // 1. Kosong -> ditolak
        $this->post(route('password.email'), [
            'email' => $user->email,
        ])->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('captcha');

        // 2. Konteks login tidak dapat dipakai pada forgot-password (cross-context isolation)
        [$_, $loginCode] = $this->fetchCaptchaAndCaptureCode('login');
        $this->post(route('password.email'), [
            'email' => $user->email,
            'captcha' => $loginCode,
        ])->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('captcha');

        // 3. Kode forgot-password valid hanya berlaku satu kali (anti-replay)
        [$_, $forgotCode] = $this->fetchCaptchaAndCaptureCode('forgot-password');
        $this->post(route('password.email'), [
            'email' => $user->email,
            'captcha' => $forgotCode,
        ])->assertRedirect(route('password.request'))
            ->assertSessionHas('status');

        $this->post(route('password.email'), [
            'email' => $user->email,
            'captcha' => $forgotCode,
        ])->assertRedirect(route('password.request'))
            ->assertSessionHasErrors('captcha');
    }

    public function test_concurrent_session_snapshots_cannot_replay_single_use_captcha(): void
    {
        $sessionManager = app('session');
        $encrypter = app('encrypter');
        $handler = $sessionManager->driver('database')->getHandler();
        $sessionId = str_repeat('a', 40);

        $service = app(CaptchaService::class);

        $storeInitial = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeInitial->setId($sessionId);
        $storeInitial->start();
        $reqInitial = Request::create('/captcha/register', 'GET');
        $reqInitial->setLaravelSession($storeInitial);
        $code1 = $service->generate($reqInitial, 'register', 'tok1');
        $storeInitial->save();

        // Dua request paralel membaca row sessions yang sama sebelum salah satunya menyimpan perubahan
        $storeConcurrent1 = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeConcurrent1->setId($sessionId);
        $storeConcurrent1->start();
        $req1 = Request::create('/register', 'POST');
        $req1->setLaravelSession($storeConcurrent1);

        $storeConcurrent2 = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeConcurrent2->setId($sessionId);
        $storeConcurrent2->start();
        $req2 = Request::create('/register', 'POST');
        $req2->setLaravelSession($storeConcurrent2);

        $this->assertTrue($service->verifyAndConsume($req1, 'register', $code1, 'tok1'));
        $this->assertFalse($service->verifyAndConsume($req2, 'register', $code1, 'tok1'));

        $storeConcurrent1->save();
        $storeConcurrent2->save();

        // Request berurutan setelah sesi tersimpan tetap ditolak
        $storeSequential = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeSequential->setId($sessionId);
        $storeSequential->start();
        $reqSequential = Request::create('/register', 'POST');
        $reqSequential->setLaravelSession($storeSequential);

        $this->assertFalse($service->verifyAndConsume($reqSequential, 'register', $code1, 'tok1'));

        // Tantangan baru pada token key yang sama memakai nonce unik dan tetap berfungsi normal
        $code2 = $service->generate($reqSequential, 'register', 'tok1');
        $storeSequential->save();

        $storeFresh = new EncryptedStore('rtb_session', $handler, $encrypter);
        $storeFresh->setId($sessionId);
        $storeFresh->start();
        $reqFresh = Request::create('/register', 'POST');
        $reqFresh->setLaravelSession($storeFresh);

        $this->assertTrue($service->verifyAndConsume($reqFresh, 'register', $code2, 'tok1'));
    }
}
