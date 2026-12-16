<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CaptchaService
{
    public const CONTEXT_LOGIN = 'login';

    public const CONTEXT_REGISTER = 'register';

    public const CONTEXT_FORGOT_PASSWORD = 'forgot-password';

    /**
     * @var list<string>
     */
    public const ALLOWED_CONTEXTS = [
        self::CONTEXT_LOGIN,
        self::CONTEXT_REGISTER,
        self::CONTEXT_FORGOT_PASSWORD,
    ];

    private const DEFAULT_TOKEN = 'default';

    private const MAX_ACTIVE_TOKENS = 3;

    /**
     * Pool karakter bebas ambigu untuk mode case-sensitive:
     * tanpa 0/O/o, 1/I/i/L/l, 8/B, 5/S/s, 2/Z/z, 6/b, f/t, h/n, dan huruf yang bentuk besar-kecilnya serupa.
     */
    private const DIGITS = '23456789';

    private const UPPERCASE = 'ACDEFGHJKMNPQRTUVWXY';

    private const LOWERCASE = 'adehmrt';

    private const ALPHABET = self::DIGITS.self::UPPERCASE.self::LOWERCASE;

    private const IMAGE_WIDTH = 200;

    private const IMAGE_HEIGHT = 64;

    private const GLYPH_COLS = 9;

    private const GLYPH_ROWS = 14;

    /**
     * Bitmap font 9x14 (14 baris x 9 bit per baris, ketebalan stroke 2 bit) untuk seluruh karakter ALPHABET.
     * Huruf kapital & angka menempati baris 0..13; huruf kecil x-height menempati baris 5..13 dengan ascender jelas pada d/h/t.
     *
     * @var array<string, list<int>>
     */
    private const FONT_9X14 = [
        '2' => [
            0b001111100, 0b011111110, 0b110000011, 0b000000011,
            0b000000011, 0b000000110, 0b000001100, 0b000011000,
            0b000110000, 0b001100000, 0b011000000, 0b110000000,
            0b111111111, 0b111111111,
        ],
        '3' => [
            0b011111110, 0b111111111, 0b110000011, 0b000000011,
            0b000000011, 0b000111110, 0b000111110, 0b000000011,
            0b000000011, 0b000000011, 0b110000011, 0b110000011,
            0b111111111, 0b011111110,
        ],
        '4' => [
            0b000001110, 0b000011110, 0b000110110, 0b001100110,
            0b011000110, 0b110000110, 0b110000110, 0b111111111,
            0b111111111, 0b000000110, 0b000000110, 0b000000110,
            0b000000110, 0b000000110,
        ],
        '5' => [
            0b111111111, 0b111111111, 0b110000000, 0b110000000,
            0b110000000, 0b111111110, 0b111111111, 0b000000011,
            0b000000011, 0b000000011, 0b000000011, 0b110000011,
            0b111111111, 0b011111110,
        ],
        '6' => [
            0b001111110, 0b011111110, 0b110000000, 0b110000000,
            0b110000000, 0b111111100, 0b111111110, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b111111111, 0b011111110,
        ],
        '7' => [
            0b111111111, 0b111111111, 0b000000011, 0b000000110,
            0b000001110, 0b000001100, 0b000011100, 0b000011000,
            0b000111000, 0b000110000, 0b001110000, 0b001100000,
            0b001100000, 0b001100000,
        ],
        '8' => [
            0b011111110, 0b111111111, 0b110000011, 0b110000011,
            0b110000011, 0b011111110, 0b011111110, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b111111111, 0b011111110,
        ],
        '9' => [
            0b011111110, 0b111111111, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b111111111, 0b011111111,
            0b000000011, 0b000000011, 0b000000110, 0b000001100,
            0b011111100, 0b011111000,
        ],
        'A' => [
            0b000111000, 0b001111100, 0b011101110, 0b011000110,
            0b110000011, 0b110000011, 0b110000011, 0b111111111,
            0b111111111, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011,
        ],
        'C' => [
            0b001111110, 0b011111111, 0b111000011, 0b110000000,
            0b110000000, 0b110000000, 0b110000000, 0b110000000,
            0b110000000, 0b110000000, 0b110000000, 0b111000011,
            0b011111111, 0b001111110,
        ],
        'D' => [
            0b111111000, 0b111111100, 0b110000110, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b110000110,
            0b111111100, 0b111111000,
        ],
        'E' => [
            0b111111111, 0b111111111, 0b110000000, 0b110000000,
            0b110000000, 0b110000000, 0b111111100, 0b111111100,
            0b110000000, 0b110000000, 0b110000000, 0b110000000,
            0b111111111, 0b111111111,
        ],
        'F' => [
            0b111111111, 0b111111111, 0b110000000, 0b110000000,
            0b110000000, 0b110000000, 0b111111100, 0b111111100,
            0b110000000, 0b110000000, 0b110000000, 0b110000000,
            0b110000000, 0b110000000,
        ],
        'G' => [
            0b001111110, 0b011111111, 0b110000011, 0b110000000,
            0b110000000, 0b110000000, 0b110011111, 0b110011111,
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b011111111, 0b001111110,
        ],
        'H' => [
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b111111111, 0b111111111,
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011,
        ],
        'J' => [
            0b001111111, 0b001111111, 0b000000110, 0b000000110,
            0b000000110, 0b000000110, 0b000000110, 0b000000110,
            0b000000110, 0b000000110, 0b110000110, 0b110000110,
            0b111111100, 0b011111000,
        ],
        'K' => [
            0b110000011, 0b110000110, 0b110001110, 0b110011100,
            0b110111000, 0b111110000, 0b111100000, 0b111110000,
            0b110111000, 0b110011100, 0b110001110, 0b110000110,
            0b110000011, 0b110000011,
        ],
        'M' => [
            0b110000011, 0b111000111, 0b111101111, 0b111111111,
            0b110111011, 0b110010011, 0b110010011, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011,
        ],
        'N' => [
            0b110000011, 0b111000011, 0b111100011, 0b110110011,
            0b110110011, 0b110011011, 0b110011011, 0b110001111,
            0b110001111, 0b110000111, 0b110000111, 0b110000011,
            0b110000011, 0b110000011,
        ],
        'P' => [
            0b111111100, 0b111111110, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b111111110, 0b111111100,
            0b110000000, 0b110000000, 0b110000000, 0b110000000,
            0b110000000, 0b110000000,
        ],
        'Q' => [
            0b011111100, 0b111111110, 0b110000110, 0b110000110,
            0b110000110, 0b110000110, 0b110000110, 0b110000110,
            0b110000110, 0b110010110, 0b110001110, 0b111111110,
            0b011111101, 0b000000011,
        ],
        'R' => [
            0b111111100, 0b111111110, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b111111110, 0b111111100,
            0b110011100, 0b110001110, 0b110000110, 0b110000111,
            0b110000011, 0b110000011,
        ],
        'T' => [
            0b111111111, 0b111111111, 0b000111000, 0b000111000,
            0b000111000, 0b000111000, 0b000111000, 0b000111000,
            0b000111000, 0b000111000, 0b000111000, 0b000111000,
            0b000111000, 0b000111000,
        ],
        'U' => [
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b111111111, 0b011111110,
        ],
        'V' => [
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b011000110,
            0b011000110, 0b001101100, 0b001101100, 0b000111000,
            0b000111000, 0b000010000,
        ],
        'W' => [
            0b110000011, 0b110000011, 0b110000011, 0b110000011,
            0b110000011, 0b110000011, 0b110000011, 0b110010011,
            0b110010011, 0b110111011, 0b110111011, 0b111111111,
            0b111000111, 0b110000011,
        ],
        'X' => [
            0b110000011, 0b110000011, 0b011000110, 0b011000110,
            0b001101100, 0b000111000, 0b000111000, 0b000111000,
            0b001101100, 0b011000110, 0b011000110, 0b110000011,
            0b110000011, 0b110000011,
        ],
        'Y' => [
            0b110000011, 0b110000011, 0b011000110, 0b011000110,
            0b001101100, 0b001101100, 0b000111000, 0b000111000,
            0b000111000, 0b000111000, 0b000111000, 0b000111000,
            0b000111000, 0b000111000,
        ],
        'a' => [
            0b000000000, 0b000000000, 0b000000000, 0b000000000,
            0b000000000, 0b011111100, 0b111111110, 0b000000110,
            0b011111110, 0b111111110, 0b110000110, 0b110000110,
            0b111111111, 0b011111011,
        ],
        'd' => [
            0b000000110, 0b000000110, 0b000000110, 0b000000110,
            0b000000110, 0b011111110, 0b111111110, 0b110000110,
            0b110000110, 0b110000110, 0b110000110, 0b110000110,
            0b111111111, 0b011111011,
        ],
        'e' => [
            0b000000000, 0b000000000, 0b000000000, 0b000000000,
            0b000000000, 0b001111100, 0b011111110, 0b110000011,
            0b111111111, 0b111111111, 0b110000000, 0b110000110,
            0b011111110, 0b001111100,
        ],
        'h' => [
            0b110000000, 0b110000000, 0b110000000, 0b110000000,
            0b110000000, 0b111111100, 0b111111110, 0b110000110,
            0b110000110, 0b110000110, 0b110000110, 0b110000110,
            0b110000110, 0b110000110,
        ],
        'm' => [
            0b000000000, 0b000000000, 0b000000000, 0b000000000,
            0b000000000, 0b111101110, 0b111111110, 0b110110110,
            0b110110110, 0b110110110, 0b110110110, 0b110110110,
            0b110110110, 0b110110110,
        ],
        'r' => [
            0b000000000, 0b000000000, 0b000000000, 0b000000000,
            0b000000000, 0b110111100, 0b111111110, 0b111000110,
            0b110000000, 0b110000000, 0b110000000, 0b110000000,
            0b110000000, 0b110000000,
        ],
        't' => [
            0b000000000, 0b000000000, 0b001100000, 0b001100000,
            0b001100000, 0b111111100, 0b111111100, 0b001100000,
            0b001100000, 0b001100000, 0b001100000, 0b001100110,
            0b000111110, 0b000011100,
        ],
    ];

    /**
     * Bangkitkan kode CAPTCHA baru untuk konteks & token form tertentu, lalu simpan hash-nya di session.
     */
    public function generate(Request $request, string $context, ?string $token = null): string
    {
        if (! in_array($context, self::ALLOWED_CONTEXTS, true)) {
            abort(404);
        }

        $length = max(4, min(10, (int) config('captcha.length', 6)));

        // Pastikan setiap kode memuat minimal 1 angka, 1 huruf besar, dan 1 huruf kecil
        $chars = [
            self::DIGITS[random_int(0, strlen(self::DIGITS) - 1)],
            self::UPPERCASE[random_int(0, strlen(self::UPPERCASE) - 1)],
            self::LOWERCASE[random_int(0, strlen(self::LOWERCASE) - 1)],
        ];

        $maxIndex = strlen(self::ALPHABET) - 1;
        for ($i = count($chars); $i < $length; $i++) {
            $chars[] = self::ALPHABET[random_int(0, $maxIndex)];
        }

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        $code = implode('', $chars);

        $ttlSeconds = max(30, (int) config('captcha.ttl_seconds', 300));
        $tokenKey = $this->normalizeToken($token);
        $now = now()->timestamp;
        $nonce = bin2hex(random_bytes(16));

        $bucket = $this->readBucket($request, $context, $now);
        unset($bucket[$tokenKey]);
        $bucket[$tokenKey] = [
            'hash' => $this->hashCode($code),
            'expires_at' => $now + $ttlSeconds,
            'nonce' => $nonce,
        ];

        while (count($bucket) > self::MAX_ACTIVE_TOKENS) {
            array_shift($bucket);
        }

        $this->writeBucket($request, $context, $bucket);

        return $code;
    }

    /**
     * Verifikasi input CAPTCHA dan langsung hapus token terkait dari session (single-use anti-replay).
     */
    public function verifyAndConsume(Request $request, string $context, mixed $input, ?string $token = null): bool
    {
        if (! in_array($context, self::ALLOWED_CONTEXTS, true)) {
            return false;
        }

        $now = now()->timestamp;
        $tokenKey = $this->normalizeToken($token);
        $bucket = $this->readBucket($request, $context, $now);
        $record = $bucket[$tokenKey] ?? null;
        unset($bucket[$tokenKey]);
        $this->writeBucket($request, $context, $bucket);

        if (! is_array($record) || ! isset($record['hash'], $record['expires_at'])) {
            return false;
        }

        if ($now > (int) $record['expires_at']) {
            return false;
        }

        if (! $this->markChallengeConsumed($request, $context, $tokenKey, $record, $now)) {
            return false;
        }

        if (! is_scalar($input)) {
            return false;
        }

        $normalized = preg_replace('/\s+/', '', (string) $input) ?? '';
        if ($normalized === '') {
            return false;
        }

        return hash_equals((string) $record['hash'], $this->hashCode($normalized));
    }

    /**
     * Hapus state CAPTCHA untuk konteks (dan token form tertentu) dari session.
     */
    public function forget(Request $request, string $context, ?string $token = null): void
    {
        if (! in_array($context, self::ALLOWED_CONTEXTS, true)) {
            return;
        }

        $now = now()->timestamp;
        $tokenKey = $this->normalizeToken($token);
        $bucket = $this->readBucket($request, $context, $now);
        if (isset($bucket[$tokenKey])) {
            $this->markChallengeConsumed($request, $context, $tokenKey, $bucket[$tokenKey], $now);
        }
        unset($bucket[$tokenKey]);
        $this->writeBucket($request, $context, $bucket);
    }

    /**
     * Render kode CAPTCHA menjadi gambar PNG biner 24-bit RGB secara murni di PHP (tanpa ext-gd).
     * Menggunakan font 9x14 berskala seragam, garis dasar sejajar, dan shear per piksel agar mudah dibaca.
     */
    public function renderPng(string $code): string
    {
        $width = self::IMAGE_WIDTH;
        $height = self::IMAGE_HEIGHT;

        // Inisialisasi kanvas RGB dengan latar warm parchment (#F3EFE6)
        $rowTemplate = str_repeat("\xF3\xEF\xE6", $width);
        $rows = array_fill(0, $height, $rowTemplate);

        // Variasi latar lembut per baris
        for ($y = 0; $y < $height; $y++) {
            $delta = (int) round(sin($y / 9) * 4);
            if ($delta === 0) {
                continue;
            }
            $r = chr(max(0, min(255, 243 + $delta)));
            $g = chr(max(0, min(255, 239 + $delta)));
            $b = chr(max(0, min(255, 230 + $delta)));
            $rows[$y] = str_repeat($r.$g.$b, $width);
        }

        // Garis gangguan tipis 1px agar tidak mengaburkan detail huruf kecil vs kapital
        $linePalette = [
            [192, 184, 170],
            [178, 194, 185],
            [204, 178, 168],
        ];
        for ($i = 0; $i < 3; $i++) {
            $color = $linePalette[random_int(0, count($linePalette) - 1)];
            $y1 = random_int(8, $height - 9);
            $y2 = random_int(8, $height - 9);
            $this->drawLine($rows, $width, $height, 0, $y1, $width - 1, $y2, $color[0], $color[1], $color[2]);
        }

        // Gelombang sinus tipis melintasi kanvas
        $waveColor = $linePalette[random_int(0, count($linePalette) - 1)];
        $amp = random_int(4, 7);
        $phase = random_int(0, 628) / 100;
        $baseY = random_int(24, $height - 24);
        for ($x = 0; $x < $width; $x++) {
            $wy = (int) round($baseY + sin(($x / 24) + $phase) * $amp);
            $this->setPixel($rows, $width, $height, $x, $wy, $waveColor[0], $waveColor[1], $waveColor[2]);
        }

        $chars = str_split($code);
        $charCount = max(1, count($chars));
        $slotWidth = (int) floor(($width - 20) / $charCount);
        $scale = $slotWidth >= 22 ? 2 : 1;
        $glyphW = self::GLYPH_COLS * $scale;
        $glyphH = self::GLYPH_ROWS * $scale;
        $baseOriginY = (int) floor(($height - $glyphH) / 2);

        // Garis dasar putus-putus halus agar proporsi tinggi huruf kapital vs huruf kecil jelas terlihat
        $baselineY = $baseOriginY + $glyphH;
        for ($x = 8; $x < $width - 8; $x++) {
            if (($x % 4) < 2) {
                $this->setPixel($rows, $width, $height, $x, $baselineY, 198, 188, 172);
            }
        }

        $inkPalette = [
            [31, 75, 59],   // Pine Green
            [28, 25, 23],   // Deep Charcoal
            [140, 63, 39],  // Terracotta Dark
            [41, 37, 36],   // Warm Stone Dark
        ];
        $shearChoices = [-0.14, 0.0, 0.14];
        $maxJitterX = max(0, $slotWidth - $glyphW - 4);
        $minJitterX = min(3, $maxJitterX);
        $centerY = $glyphH / 2;

        foreach ($chars as $idx => $char) {
            $glyph = self::FONT_9X14[$char] ?? self::FONT_9X14['X'];
            $jitterX = $maxJitterX > $minJitterX ? random_int($minJitterX, min(6, $maxJitterX)) : $minJitterX;
            $originX = 10 + ($idx * $slotWidth) + $jitterX;
            $originY = $baseOriginY + random_int(-1, 1);
            $shear = $shearChoices[random_int(0, 2)];
            $ink = $inkPalette[random_int(0, count($inkPalette) - 1)];

            // Terapkan shear per baris piksel akhir agar garis diagonal (R, K, 7, 4, M, N) tetap menyambung utuh
            for ($py = 0; $py < $glyphH; $py++) {
                $gy = intdiv($py, $scale);
                $rowMask = $glyph[$gy];
                if ($rowMask === 0) {
                    continue;
                }

                $skewOffset = (int) round(($py - $centerY) * $shear);

                for ($px = 0; $px < $glyphW; $px++) {
                    $gx = intdiv($px, $scale);
                    if ((($rowMask >> (self::GLYPH_COLS - 1 - $gx)) & 1) === 0) {
                        continue;
                    }

                    $this->setPixel($rows, $width, $height, $originX + $px + $skewOffset, $originY + $py, $ink[0], $ink[1], $ink[2]);
                }
            }
        }

        // Titik noise lembut agar tahan OCR sederhana tanpa mengganggu keterbacaan manusia
        for ($i = 0; $i < 120; $i++) {
            $nx = random_int(0, $width - 1);
            $ny = random_int(0, $height - 1);
            $shade = random_int(145, 200);
            $this->setPixel($rows, $width, $height, $nx, $ny, $shade, $shade - 4, $shade - 8);
        }

        return $this->encodePng($rows, $width, $height);
    }

    private function normalizeToken(?string $token): string
    {
        if ($token === null) {
            return self::DEFAULT_TOKEN;
        }

        $trimmed = trim($token);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9_-]{1,32}$/', $trimmed) !== 1) {
            return self::DEFAULT_TOKEN;
        }

        return $trimmed;
    }

    /**
     * @return array<string, array{hash: string, expires_at: int, nonce?: string}>
     */
    private function readBucket(Request $request, string $context, int $now): array
    {
        $raw = $request->session()->get($this->sessionKey($context));
        if (! is_array($raw)) {
            return [];
        }

        // Migrasi halus bila format session lama (single-slot flat array) masih ada
        if (isset($raw['hash'], $raw['expires_at']) && is_string($raw['hash'])) {
            $raw = [
                self::DEFAULT_TOKEN => [
                    'hash' => $raw['hash'],
                    'expires_at' => (int) $raw['expires_at'],
                ],
            ];
        }

        $bucket = [];
        foreach ($raw as $key => $entry) {
            if (! is_string($key) || ! is_array($entry) || ! isset($entry['hash'], $entry['expires_at'])) {
                continue;
            }
            $expiresAt = (int) $entry['expires_at'];
            if ($now > $expiresAt) {
                continue;
            }
            $item = [
                'hash' => (string) $entry['hash'],
                'expires_at' => $expiresAt,
            ];
            if (isset($entry['nonce']) && is_string($entry['nonce']) && $entry['nonce'] !== '') {
                $item['nonce'] = $entry['nonce'];
            }
            $bucket[$key] = $item;
        }

        return $bucket;
    }

    /**
     * Pastikan setiap tantangan CAPTCHA hanya dapat dikonsumsi satu kali secara atomik
     * meskipun dua permintaan paralel membaca snapshot sesi database yang sama.
     *
     * @param  array{hash: string, expires_at: int, nonce?: string}  $record
     */
    private function markChallengeConsumed(Request $request, string $context, string $tokenKey, array $record, int $now): bool
    {
        $sessionId = $request->session()->getId();
        $challengeId = isset($record['nonce']) && is_string($record['nonce']) && $record['nonce'] !== ''
            ? $record['nonce']
            : $record['hash'].':'.$record['expires_at'];
        $cacheKey = 'rtb_captcha_consumed:'.hash('sha256', $sessionId.'|'.$context.'|'.$tokenKey.'|'.$challengeId);
        $ttlSeconds = max(1, (int) $record['expires_at'] - $now + 5);

        return Cache::add($cacheKey, 1, $ttlSeconds);
    }

    /**
     * @param  array<string, array{hash: string, expires_at: int}>  $bucket
     */
    private function writeBucket(Request $request, string $context, array $bucket): void
    {
        if ($bucket === []) {
            $request->session()->forget($this->sessionKey($context));

            return;
        }

        $request->session()->put($this->sessionKey($context), $bucket);
    }

    private function sessionKey(string $context): string
    {
        return "rtb_captcha.{$context}";
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key', 'rtb-captcha-fallback'));
    }

    /**
     * @param  list<string>  $rows
     */
    private function setPixel(array &$rows, int $width, int $height, int $x, int $y, int $r, int $g, int $b): void
    {
        if ($x < 0 || $x >= $width || $y < 0 || $y >= $height) {
            return;
        }

        $offset = $x * 3;
        $rows[$y][$offset] = chr($r);
        $rows[$y][$offset + 1] = chr($g);
        $rows[$y][$offset + 2] = chr($b);
    }

    /**
     * @param  list<string>  $rows
     */
    private function drawLine(array &$rows, int $width, int $height, int $x0, int $y0, int $x1, int $y1, int $r, int $g, int $b): void
    {
        $steps = max(abs($x1 - $x0), abs($y1 - $y0), 1);

        for ($i = 0; $i <= $steps; $i++) {
            $x = (int) round($x0 + (($x1 - $x0) * $i / $steps));
            $y = (int) round($y0 + (($y1 - $y0) * $i / $steps));
            $this->setPixel($rows, $width, $height, $x, $y, $r, $g, $b);
        }
    }

    /**
     * @param  list<string>  $rows
     */
    private function encodePng(array $rows, int $width, int $height): string
    {
        $rawScanlines = '';
        foreach ($rows as $row) {
            $rawScanlines .= "\x00".$row;
        }

        $compressed = gzcompress($rawScanlines, 6);
        if ($compressed === false) {
            $compressed = '';
        }

        $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n"
            .$this->pngChunk('IHDR', $ihdr)
            .$this->pngChunk('IDAT', $compressed)
            .$this->pngChunk('IEND', '');
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data))
            .$type
            .$data
            .pack('N', crc32($type.$data));
    }
}
