<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Services\CaptchaService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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
    private function fetchCaptchaAndCaptureCode(string $context): array
    {
        $capturedCode = null;
        $realService = new CaptchaService;

        $this->instance(CaptchaService::class, new class($capturedCode, $realService) extends CaptchaService
        {
            public function __construct(private ?string &$captured, private CaptchaService $inner) {}

            public function generate(Request $request, string $context): string
            {
                $this->captured = $this->inner->generate($request, $context);

                return $this->captured;
            }
        });

        $response = $this->get(route('captcha.image', ['context' => $context]));

        return [$response, (string) $capturedCode];
    }

    public function test_login_and_register_pages_render_captcha_field_when_enabled(): void
    {
        $loginRes = $this->get(route('login'));
        $loginRes->assertOk();
        $loginRes->assertSee('id="captcha-image-login"', false);
        $loginRes->assertSee('data-captcha-refresh="captcha-image-login"', false);
        $loginRes->assertSee('name="captcha"', false);

        $registerRes = $this->get(route('register'));
        $registerRes->assertOk();
        $registerRes->assertSee('id="captcha-image-register"', false);
        $registerRes->assertSee('data-captcha-refresh="captcha-image-register"', false);
        $registerRes->assertSee('name="captcha"', false);
    }

    public function test_captcha_endpoint_returns_valid_non_cacheable_png_and_rejects_invalid_context(): void
    {
        foreach (['login', 'register'] as $context) {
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
}
