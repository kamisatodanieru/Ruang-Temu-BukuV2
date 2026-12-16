<?php

namespace Tests\Feature\Security;

use App\Enums\FineStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserStatus;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\Book;
use App\Models\Fine;
use App\Models\Loan;
use App\Models\Payment;
use App\Models\Tag;
use App\Models\User;
use App\Services\MidtransService;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Midtrans\Config;
use Mockery\MockInterface;
use Tests\TestCase;

class GuestAndMemberSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        config([
            'midtrans.server_key' => 'SB-Mid-server-test-key-12345',
            'midtrans.client_key' => 'SB-Mid-client-test-key-67890',
            'midtrans.is_production' => false,
            'library.fine_per_day' => 1000,
        ]);
    }

    public function test_untrusted_proxy_cannot_spoof_x_forwarded_for_while_trusted_proxy_works(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1', '::1']]);

        $targetUser = User::factory()->anggota()->create([
            'email' => 'victim@example.com',
            'password' => 'CorrectPassword123!',
        ]);

        // Klien eksternal tak tepercaya (203.0.113.77) memalsukan X-Forwarded-For berbeda tiap request
        for ($i = 1; $i <= 3; $i++) {
            $res = $this->from(route('login'))
                ->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
                ->withHeaders(['X-Forwarded-For' => "198.51.100.{$i}"])
                ->post(route('login'), [
                    'email' => $targetUser->email,
                    'password' => 'WrongPassword123!',
                ]);
        }

        // Request ke-3 wajib memicu lockout meskipun X-Forwarded-For diganti-ganti
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) $res->getSession()->get('errors')?->first('email')
        );

        // Request dari proxy tepercaya (127.0.0.1) membaca X-Forwarded-For yang berbeda dan tidak ikut terblokir
        $trustedRes = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '192.0.2.55'])
            ->post(route('login'), [
                'email' => $targetUser->email,
                'password' => 'CorrectPassword123!',
            ]);

        $this->assertAuthenticatedAs($targetUser);
        $trustedRes->assertRedirect(route('dashboard'));
    }

    public function test_password_reset_link_is_pinned_to_canonical_app_url_against_host_poisoning(): void
    {
        Notification::fake();

        config([
            'app.url' => 'https://perpustakaan.example.test',
            'trustedproxy.proxies' => ['127.0.0.1', '::1'],
        ]);

        $user = User::factory()->anggota()->create([
            'email' => 'reset.target@example.com',
        ]);

        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'evil.attacker.test',
        ])->withHeaders([
            'Host' => 'evil.attacker.test',
            'X-Forwarded-Host' => 'evil.attacker.test',
        ])->post(route('password.email'), [
            'email' => $user->email,
        ])->assertSessionHas('status');

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $mail = $notification->toMail($user);

            return str_starts_with($mail->actionUrl, 'https://perpustakaan.example.test/reset-password/')
                && ! str_contains($mail->actionUrl, 'evil.attacker.test');
        });
    }

    public function test_valid_login_does_not_clear_global_ip_spray_counter(): void
    {
        $attackerMember = User::factory()->anggota()->create([
            'email' => 'attacker.member@example.com',
            'password' => 'MemberPassphrase123!',
        ]);

        $ip = '203.0.113.88';

        // 19 percobaan gagal lintas akun dari satu IP
        for ($i = 1; $i <= 19; $i++) {
            $this->from(route('login'))
                ->withServerVariables(['REMOTE_ADDR' => $ip])
                ->post(route('login'), [
                    'email' => "spray_{$i}@example.com",
                    'password' => 'WrongPass123!',
                ]);
        }

        // Penyerang login sukses 1x dengan akun miliknya sendiri lalu logout
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('login'), [
                'email' => $attackerMember->email,
                'password' => 'MemberPassphrase123!',
            ])
            ->assertRedirect(route('dashboard'));

        $this->post(route('logout'));

        // Percobaan gagal ke-20 dari IP yang sama harus langsung memicu IP lockout (counter IP tidak ter-reset)
        $blockedRes = $this->from(route('login'))
            ->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post(route('login'), [
                'email' => 'spray_20@example.com',
                'password' => 'WrongPass123!',
            ]);

        $this->assertGuest();
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) $blockedRes->getSession()->get('errors')?->first('email')
        );
    }

    public function test_distributed_multi_ip_attempts_block_unknown_ips_without_locking_out_known_owner_ip(): void
    {
        $owner = User::factory()->anggota()->create([
            'email' => 'owner.protected@example.com',
            'password' => 'OwnerPassphrase123!',
        ]);

        $ownerIp = '198.51.100.10';

        // Pemilik akun login terlebih dahulu dari IP tepercayanya
        $this->withServerVariables(['REMOTE_ADDR' => $ownerIp])
            ->post(route('login'), [
                'email' => $owner->email,
                'password' => 'OwnerPassphrase123!',
            ])
            ->assertRedirect(route('dashboard'));

        $this->post(route('logout'));

        // 15 percobaan gagal dari 15 IP asing berbeda terhadap email pemilik
        for ($i = 1; $i <= 15; $i++) {
            $this->from(route('login'))
                ->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->post(route('login'), [
                    'email' => $owner->email,
                    'password' => 'WrongPassword123!',
                ]);
        }

        // IP asing ke-16 ditolak oleh proteksi lintas-IP meskipun menggunakan password benar atau salah
        $unknownIpRes = $this->from(route('login'))
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->post(route('login'), [
                'email' => $owner->email,
                'password' => 'OwnerPassphrase123!',
            ]);

        $this->assertGuest();
        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) $unknownIpRes->getSession()->get('errors')?->first('email')
        );

        // Pemilik asli dari IP yang sudah dikenalnya tetap dapat masuk
        $ownerRes = $this->withServerVariables(['REMOTE_ADDR' => $ownerIp])
            ->post(route('login'), [
                'email' => $owner->email,
                'password' => 'OwnerPassphrase123!',
            ]);

        $this->assertAuthenticatedAs($owner);
        $ownerRes->assertRedirect(route('dashboard'));
    }

    public function test_dummy_password_hash_matches_configured_bcrypt_rounds(): void
    {
        config(['hashing.bcrypt.rounds' => 12]);
        $request = new LoginRequest;
        $hash12 = $request->dummyPasswordHash();
        $this->assertStringStartsWith('$2y$12$', $hash12);
        $this->assertSame($hash12, $request->dummyPasswordHash());

        config(['hashing.bcrypt.rounds' => 6]);
        $hash6 = $request->dummyPasswordHash();
        $this->assertStringStartsWith('$2y$06$', $hash6);
        $this->assertSame($hash6, Cache::get('auth:dummy_bcrypt_hash:v1:6'));
    }

    public function test_failed_login_and_password_reset_enforce_timebox_equalization(): void
    {
        config(['auth.timing_equalization_ms' => 120]);

        $user = User::factory()->anggota()->create([
            'email' => 'timing.target@example.com',
            'password' => 'CorrectPassphrase123!',
        ]);

        // 1. Login gagal: baik email terdaftar maupun tidak terdaftar ditahan minimal 120ms oleh Timebox
        $t0 = microtime(true);
        $this->from(route('login'))->post(route('login'), [
            'email' => $user->email,
            'password' => 'WrongPassword123!',
        ])->assertSessionHasErrors('email');
        $elapsedExistingLoginMs = (microtime(true) - $t0) * 1000;

        $t1 = microtime(true);
        $this->from(route('login'))->post(route('login'), [
            'email' => 'tidak.terdaftar@example.com',
            'password' => 'WrongPassword123!',
        ])->assertSessionHasErrors('email');
        $elapsedUnknownLoginMs = (microtime(true) - $t1) * 1000;

        $this->assertGreaterThanOrEqual(100, $elapsedExistingLoginMs);
        $this->assertGreaterThanOrEqual(100, $elapsedUnknownLoginMs);

        // 2. Reset password gagal: juga ditahan oleh Timebox untuk menyamakan durasi
        $t2 = microtime(true);
        $this->from(route('password.reset', ['token' => 'invalid-token']))->post(route('password.store'), [
            'token' => 'invalid-token',
            'email' => 'tidak.terdaftar@example.com',
            'password' => 'NewSecurePass12345!',
            'password_confirmation' => 'NewSecurePass12345!',
        ])->assertSessionHasErrors('email');
        $elapsedResetMs = (microtime(true) - $t2) * 1000;

        $this->assertGreaterThanOrEqual(100, $elapsedResetMs);

        // 3. Permintaan tautan lupa kata sandi: email terdaftar maupun tidak terdaftar ditahan Timebox
        $t3 = microtime(true);
        $this->post(route('password.email'), [
            'email' => 'tidak.terdaftar@example.com',
        ])->assertRedirect(route('password.request'));
        $elapsedForgotUnknownMs = (microtime(true) - $t3) * 1000;

        $t4 = microtime(true);
        $this->post(route('password.email'), [
            'email' => $user->email,
        ])->assertRedirect(route('password.request'));
        $elapsedForgotKnownMs = (microtime(true) - $t4) * 1000;

        $this->assertGreaterThanOrEqual(100, $elapsedForgotUnknownMs);
        $this->assertGreaterThanOrEqual(100, $elapsedForgotKnownMs);
    }

    public function test_trusted_proxy_ignores_x_forwarded_prefix_and_reset_password_page_sets_no_store(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1', '::1']]);

        // Header X-Forwarded-Prefix dari proxy tidak boleh memengaruhi URL atau tag aset Vite yang dihasilkan
        $catalogRes = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-Prefix' => '/injected-prefix'])
            ->get(route('catalog.index'));

        $catalogRes->assertOk();
        $catalogRes->assertDontSee('/injected-prefix', false);

        // Halaman form reset password dengan token di URL wajib menerapkan header anti-cache
        $resetFormRes = $this->get(route('password.reset', ['token' => 'sample-secret-token']));
        $resetFormRes->assertOk();
        $cacheControl = (string) $resetFormRes->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $resetFormRes->assertHeader('Pragma', 'no-cache');
        $resetFormRes->assertHeader('Expires', '0');
    }

    public function test_payment_initiation_respects_atomic_lock(): void
    {
        $member = User::factory()->anggota()->create();
        $book = Book::factory()->create();
        $loan = Loan::factory()->returned()->create([
            'member_id' => $member->id,
            'book_id' => $book->id,
        ]);

        $fine = Fine::query()->create([
            'loan_id' => $loan->id,
            'member_id' => $member->id,
            'overdue_days' => 5,
            'fine_per_day' => 1000,
            'total_amount' => 5000,
        ]);

        // Jika lock inisiasi sedang dipegang proses paralel lain, permintaan harus ditolak 422 tanpa memanggil Midtrans
        $heldLock = Cache::lock("fine_payment_init:{$fine->id}", 15);
        $this->assertTrue($heldLock->get());

        $this->mock(MidtransService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('createSnapToken');
        });

        try {
            $lockedRes = $this->actingAs($member)->postJson(route('member.fines.pay', $fine));
            $lockedRes->assertStatus(422)
                ->assertJsonValidationErrors('fine');
        } finally {
            $heldLock->release();
        }
    }

    public function test_payment_initiation_revalidates_amount_in_phase_3_and_cancels_stale_order(): void
    {
        $member = User::factory()->anggota()->create();
        $book = Book::factory()->create();
        $loan = Loan::factory()->returned()->create([
            'member_id' => $member->id,
            'book_id' => $book->id,
        ]);

        $fine = Fine::query()->create([
            'loan_id' => $loan->id,
            'member_id' => $member->id,
            'overdue_days' => 5,
            'fine_per_day' => 1000,
            'total_amount' => 5000,
        ]);

        // Jika sisa tagihan berubah saat Fase 2 (panggilan HTTP Midtrans), Fase 3 menolak & membatalkan order baru ke Midtrans
        $this->partialMock(MidtransService::class, function (MockInterface $mock) use ($fine) {
            $mock->shouldReceive('createSnapToken')
                ->once()
                ->andReturnUsing(function () use ($fine): string {
                    Fine::query()->whereKey($fine->id)->update(['paid_amount' => 2000]);

                    return 'dummy-snap-token-stale';
                });

            $mock->shouldReceive('cancelTransaction')
                ->once()
                ->withArgs(fn (string $orderId): bool => str_starts_with($orderId, "FINE-{$fine->id}-"))
                ->andReturn((object) ['status_code' => '200']);
        });

        $staleRes = $this->actingAs($member)->postJson(route('member.fines.pay', $fine));
        $staleRes->assertStatus(422)
            ->assertJsonValidationErrors('fine');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_midtrans_overpayment_is_logged_in_activity_logs(): void
    {
        $member = User::factory()->anggota()->create();
        $loan = Loan::factory()->returned()->create(['member_id' => $member->id]);

        $fine = Fine::query()->create([
            'loan_id' => $loan->id,
            'member_id' => $member->id,
            'overdue_days' => 3,
            'fine_per_day' => 1000,
            'total_amount' => 3000,
        ]);

        Payment::query()->create([
            'order_id' => 'FINE-OVR-01',
            'fine_id' => $fine->id,
            'user_id' => $member->id,
            'gross_amount' => 2000,
            'snap_token' => 'snap-ovr-1',
        ]);

        Payment::query()->create([
            'order_id' => 'FINE-OVR-02',
            'fine_id' => $fine->id,
            'user_id' => $member->id,
            'gross_amount' => 2000,
            'snap_token' => 'snap-ovr-2',
        ]);

        $serverKey = 'SB-Mid-server-test-key-12345';

        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-OVR-01',
            'status_code' => '200',
            'gross_amount' => '2000.00',
            'signature_key' => hash('sha512', 'FINE-OVR-01'.'200'.'2000.00'.$serverKey),
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
            'transaction_id' => 'TRX-OVR-1',
        ])->assertOk();

        // Simulasikan order kedua yang sempat dibayar di gateway ikut masuk settlement
        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-OVR-02',
            'status_code' => '200',
            'gross_amount' => '2000.00',
            'signature_key' => hash('sha512', 'FINE-OVR-02'.'200'.'2000.00'.$serverKey),
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
            'transaction_id' => 'TRX-OVR-2',
        ])->assertOk();

        $this->assertSame(3000, $fine->fresh()->paid_amount);
        $this->assertSame(FineStatus::Paid, $fine->fresh()->status);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'fine.overpaid',
            'subject_id' => $fine->id,
        ]);
    }

    public function test_midtrans_webhook_rejects_non_scalar_payload_preserves_paid_immutability_and_handles_refund(): void
    {
        // 1. Non-scalar / array payload harus ditolak 400, bukan 500
        $this->postJson(route('midtrans.notification'), [
            'order_id' => ['array_injection'],
            'status_code' => '200',
            'gross_amount' => '1000.00',
            'signature_key' => ['invalid'],
        ])->assertStatus(400)
            ->assertJson(['message' => 'Invalid payload data']);

        // 2. Uji immutability setelah Paid, fraud challenge, dan refund reversal
        $member = User::factory()->anggota()->create();
        $loan = Loan::factory()->returned()->create(['member_id' => $member->id]);
        $fine = Fine::query()->create([
            'loan_id' => $loan->id,
            'member_id' => $member->id,
            'overdue_days' => 4,
            'fine_per_day' => 1000,
            'total_amount' => 4000,
        ]);

        $payment = Payment::query()->create([
            'order_id' => 'FINE-WH-01',
            'fine_id' => $fine->id,
            'user_id' => $member->id,
            'gross_amount' => 4000,
            'snap_token' => 'snap-wh-1',
        ]);

        $serverKey = 'SB-Mid-server-test-key-12345';
        $sig = hash('sha512', 'FINE-WH-01'.'200'.'4000.00'.$serverKey);

        // Fraud challenge tidak melunasi pembayaran
        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-01',
            'status_code' => '200',
            'gross_amount' => '4000.00',
            'signature_key' => $sig,
            'transaction_status' => 'capture',
            'fraud_status' => 'challenge',
            'payment_type' => 'credit_card',
            'transaction_id' => 'TRX-CHALLENGE',
        ])->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(FineStatus::Unpaid, $fine->fresh()->status);

        // Settlement sukses
        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-01',
            'status_code' => '200',
            'gross_amount' => '4000.00',
            'signature_key' => $sig,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
            'transaction_id' => 'TRX-SETTLED',
        ])->assertOk();

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(FineStatus::Paid, $fine->fresh()->status);

        // Out-of-order pending webhook tidak boleh menimpa status maupun payment_details asli
        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-01',
            'status_code' => '200',
            'gross_amount' => '4000.00',
            'signature_key' => $sig,
            'transaction_status' => 'pending',
            'payment_type' => 'bank_transfer',
            'transaction_id' => 'TRX-OVERWRITE-ATTEMPT',
        ])->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertSame('TRX-SETTLED', $payment->transaction_id);
        $this->assertSame('settlement', $payment->payment_details['transaction_status'] ?? null);

        // Refund webhook membalikkan status Payment & mengembalikan tagihan Fine ke Unpaid
        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-01',
            'status_code' => '200',
            'gross_amount' => '4000.00',
            'signature_key' => $sig,
            'transaction_status' => 'refund',
            'payment_type' => 'qris',
            'transaction_id' => 'TRX-SETTLED',
        ])->assertOk();

        $payment->refresh();
        $fine->refresh();
        $this->assertSame(PaymentStatus::Refunded, $payment->status);
        $this->assertSame(FineStatus::Unpaid, $fine->status);
        $this->assertSame(0, $fine->paid_amount);
        $this->assertNull($fine->paid_at);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'fine.payment_reversed',
            'subject_id' => $fine->id,
        ]);

        // Pastikan MidtransService menetapkan curl timeout dan menjaga CURLOPT_HTTPHEADER
        app(MidtransService::class);
        $this->assertSame(5, Config::$curlOptions[CURLOPT_CONNECTTIMEOUT] ?? null);
        $this->assertSame(10, Config::$curlOptions[CURLOPT_TIMEOUT] ?? null);
        $this->assertNotEmpty(Config::$curlOptions[CURLOPT_HTTPHEADER] ?? []);
    }

    public function test_profile_update_clears_reset_tokens_on_password_change_and_enforces_throttle(): void
    {
        $member = User::factory()->anggota()->create([
            'email' => 'profile.guard@example.com',
            'password' => 'InitialSecurePass123!',
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => $member->email,
            'token' => 'stale-reset-token-hash',
            'created_at' => now(),
        ]);

        $this->actingAs($member)->put(route('profile.update'), [
            'name' => $member->name,
            'email' => $member->email,
            'current_password' => 'InitialSecurePass123!',
            'password' => 'UpdatedSecurePass456!',
            'password_confirmation' => 'UpdatedSecurePass456!',
        ])->assertRedirect(route('profile.edit'));

        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => $member->email,
        ]);

        // 9 request berikutnya masih diizinkan (total 10), request ke-11 ditolak 429
        for ($i = 2; $i <= 10; $i++) {
            $this->actingAs($member)->put(route('profile.update'), [
                'name' => "Nama Ke {$i}",
                'email' => $member->email,
            ])->assertRedirect(route('profile.edit'));
        }

        $this->actingAs($member)->put(route('profile.update'), [
            'name' => 'Nama Ke 11',
            'email' => $member->email,
        ])->assertStatus(429);
    }

    public function test_array_query_parameters_do_not_crash_catalog_or_member_loans_and_csp_excludes_cdn(): void
    {
        $member = User::factory()->anggota()->create([
            'name' => "Budi'); alert(1)//",
        ]);
        $tag = Tag::createWithSlug('Keamanan');
        $book = Book::factory()->create([
            'title' => "Buku Uji'); alert(2)//",
        ]);
        $book->tags()->attach($tag);

        Loan::factory()->borrowed()->create([
            'member_id' => $member->id,
            'book_id' => $book->id,
        ]);

        // Array query params pada /catalog tidak memicu HTTP 500 dan tidak memantulkan parameter liar
        $catalogRes = $this->get('/catalog?search[]=abc&category[]=1&tag[]=x&availability[]=available&junk=999');
        $catalogRes->assertOk();
        $catalogRes->assertDontSee('junk=999');
        $catalogRes->assertDontSee('https://cdn.tailwindcss.com', false);

        $csp = (string) $catalogRes->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('cdn.tailwindcss.com', $csp);

        // Array query params pada /my-loans tidak memicu HTTP 500 dan data-confirm aman tanpa onsubmit inline
        $loansRes = $this->actingAs($member)->get('/my-loans?status[]=borrowed');
        $loansRes->assertOk();
        $loansRes->assertDontSee('onsubmit=', false);
        $loansRes->assertSee('data-confirm="Apakah Anda ingin mengajukan pengembalian untuk buku', false);
    }

    public function test_midtrans_webhook_validates_status_code_and_blocks_refunded_resettlement(): void
    {
        $member = User::factory()->anggota()->create();
        $loan = Loan::factory()->returned()->create(['member_id' => $member->id]);
        $fine = Fine::query()->create([
            'loan_id' => $loan->id,
            'member_id' => $member->id,
            'overdue_days' => 4,
            'fine_per_day' => 1000,
            'total_amount' => 4000,
        ]);
        $payment = Payment::query()->create([
            'order_id' => 'FINE-WH-SEC-01',
            'fine_id' => $fine->id,
            'user_id' => $member->id,
            'gross_amount' => 4000,
            'snap_token' => 'snap-wh-sec-1',
        ]);

        $serverKey = 'SB-Mid-server-test-key-12345';

        // 1. status_code non-200 ('201') dengan transaction_status='settlement' tidak boleh melunasi
        $sig201 = hash('sha512', 'FINE-WH-SEC-01'.'201'.'4000.00'.$serverKey);
        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-SEC-01',
            'status_code' => '201',
            'gross_amount' => '4000.00',
            'signature_key' => $sig201,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
            'transaction_id' => 'TRX-FORGED-201',
        ])->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(FineStatus::Unpaid, $fine->fresh()->status);

        // 2. Setelah Paid -> Refunded, replay settlement tidak boleh mengembalikan Payment/Fine ke Paid
        $sig200 = hash('sha512', 'FINE-WH-SEC-01'.'200'.'4000.00'.$serverKey);
        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-SEC-01',
            'status_code' => '200',
            'gross_amount' => '4000.00',
            'signature_key' => $sig200,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
            'transaction_id' => 'TRX-REAL-SETTLED',
        ])->assertOk();
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);

        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-SEC-01',
            'status_code' => '200',
            'gross_amount' => '4000.00',
            'signature_key' => $sig200,
            'transaction_status' => 'refund',
            'payment_type' => 'qris',
            'transaction_id' => 'TRX-REAL-SETTLED',
        ])->assertOk();
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(FineStatus::Unpaid, $fine->fresh()->status);

        // Replay settlement pada status Refunded wajib ditahan
        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-SEC-01',
            'status_code' => '200',
            'gross_amount' => '4000.00',
            'signature_key' => $sig200,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
            'transaction_id' => 'TRX-REAL-SETTLED',
        ])->assertOk();
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(FineStatus::Unpaid, $fine->fresh()->status);
        $this->assertSame(0, $fine->fresh()->paid_amount);
    }

    public function test_midtrans_webhook_queries_authoritative_api_when_enabled(): void
    {
        $member = User::factory()->anggota()->create();
        $loan = Loan::factory()->returned()->create(['member_id' => $member->id]);
        $fine = Fine::query()->create([
            'loan_id' => $loan->id,
            'member_id' => $member->id,
            'overdue_days' => 4,
            'fine_per_day' => 1000,
            'total_amount' => 4000,
        ]);
        $payment = Payment::query()->create([
            'order_id' => 'FINE-WH-API-01',
            'fine_id' => $fine->id,
            'user_id' => $member->id,
            'gross_amount' => 4000,
            'snap_token' => 'snap-wh-api-1',
        ]);

        config(['midtrans.verify_webhook_via_api' => true]);
        $this->partialMock(MidtransService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getTransactionStatus')
                ->once()
                ->with('FINE-WH-API-01')
                ->andReturn((object) [
                    'order_id' => 'FINE-WH-API-01',
                    'status_code' => '201',
                    'gross_amount' => '4000.00',
                    'transaction_status' => 'pending',
                    'payment_type' => 'qris',
                    'transaction_id' => 'TRX-AUTH-PENDING',
                ]);
        });

        $serverKey = 'SB-Mid-server-test-key-12345';
        $sig200 = hash('sha512', 'FINE-WH-API-01'.'200'.'4000.00'.$serverKey);

        $this->postJson(route('midtrans.notification'), [
            'order_id' => 'FINE-WH-API-01',
            'status_code' => '200',
            'gross_amount' => '4000.00',
            'signature_key' => $sig200,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
        ])->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(FineStatus::Unpaid, $fine->fresh()->status);
    }

    public function test_profile_update_rejects_whitespace_only_password_without_current_password(): void
    {
        $member = User::factory()->anggota()->create([
            'password' => 'OriginalPassphrase123!',
        ]);

        $response = $this->actingAs($member)
            ->from(route('profile.edit'))
            ->put(route('profile.update'), [
                'name' => $member->name,
                'email' => $member->email,
                'password' => '   ',
            ]);

        $response->assertRedirect(route('profile.edit'));
        $response->assertSessionHasErrors(['password', 'current_password']);
        $this->assertTrue(Hash::check('OriginalPassphrase123!', $member->fresh()->password));
        $this->assertFalse(Hash::check('   ', $member->fresh()->password));
    }

    public function test_inactive_user_cannot_create_or_redeem_password_reset_token(): void
    {
        Notification::fake();

        $inactive = User::factory()->anggota()->create([
            'email' => 'inactive.reset@example.com',
            'password' => 'InitialInactivePass123!',
            'status' => UserStatus::Inactive,
        ]);

        // 1. /forgot-password tetap merespons generik, tapi tidak menerbitkan token atau email
        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $inactive->email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHas('status');

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $inactive->email]);

        // 2. Token lama yang sudah ada tetap gagal ditebus selama status akun Inactive
        $token = Password::createToken($inactive);
        $this->from(route('password.reset', $token))
            ->post(route('password.store'), [
                'token' => $token,
                'email' => $inactive->email,
                'password' => 'AttemptedResetPass123!',
                'password_confirmation' => 'AttemptedResetPass123!',
            ])
            ->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('InitialInactivePass123!', $inactive->fresh()->password));
    }

    public function test_empty_trusted_proxies_ignores_forwarded_for_and_forwarded_proto_from_loopback(): void
    {
        config([
            'trustedproxy.proxies' => [],
            'session.secure' => false,
            'captcha.enabled' => false,
        ]);

        $targetUser = User::factory()->anggota()->create([
            'email' => 'empty.proxy@example.com',
            'password' => 'CorrectPassword123!',
        ]);

        // Ketika trustedproxy.proxies kosong, 127.0.0.1 tidak boleh dipercaya memalsukan X-Forwarded-For
        for ($i = 1; $i <= 3; $i++) {
            $res = $this->from('/login')
                ->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
                ->withHeaders(['X-Forwarded-For' => "198.51.100.{$i}"])
                ->post('/login', [
                    'email' => $targetUser->email,
                    'password' => 'WrongPassword123!',
                ]);
        }

        $this->assertStringContainsString(
            'Terlalu banyak percobaan login',
            (string) $res->getSession()->get('errors')?->first('email')
        );

        // X-Forwarded-Proto: https dari 127.0.0.1 di atas HTTP polos juga harus diabaikan (isSecure=false, cookie tidak Secure)
        $getRes = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localhost/login');

        $getRes->assertOk();
        $this->assertFalse(request()->isSecure());

        $cookies = $getRes->headers->getCookies();
        $this->assertNotEmpty($cookies);
        foreach ($cookies as $cookie) {
            $this->assertFalse($cookie->isSecure());
        }
    }
}
