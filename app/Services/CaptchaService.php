<?php

namespace App\Services;

use Illuminate\Http\Request;

class CaptchaService
{
    public const CONTEXT_LOGIN = 'login';

    public const CONTEXT_REGISTER = 'register';

    /**
     * @var list<string>
     */
    public const ALLOWED_CONTEXTS = [
        self::CONTEXT_LOGIN,
        self::CONTEXT_REGISTER,
    ];

    /**
     * Pool karakter bebas karakter ambigu (tanpa 0/O/1/I/l/c/k/o/p/s/u/v/w/x/y/z/g/q/i).
     */
    private const DIGITS = '23456789';

    private const UPPERCASE = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const LOWERCASE = 'abdefhmnrt';

    private const ALPHABET = self::DIGITS.self::UPPERCASE.self::LOWERCASE;

    private const IMAGE_WIDTH = 200;

    private const IMAGE_HEIGHT = 64;

    /**
     * Bitmap font 5x7 (7 baris x 5 bit per baris) untuk seluruh karakter pada ALPHABET.
     *
     * @var array<string, list<int>>
     */
    private const FONT_5X7 = [
        '2' => [0b01110, 0b10001, 0b00001, 0b00110, 0b01000, 0b10000, 0b11111],
        '3' => [0b11110, 0b00001, 0b00001, 0b01110, 0b00001, 0b00001, 0b11110],
        '4' => [0b00010, 0b00110, 0b01010, 0b10010, 0b11111, 0b00010, 0b00010],
        '5' => [0b11111, 0b10000, 0b11110, 0b00001, 0b00001, 0b10001, 0b01110],
        '6' => [0b00110, 0b01000, 0b10000, 0b11110, 0b10001, 0b10001, 0b01110],
        '7' => [0b11111, 0b00001, 0b00010, 0b00100, 0b01000, 0b01000, 0b01000],
        '8' => [0b01110, 0b10001, 0b10001, 0b01110, 0b10001, 0b10001, 0b01110],
        '9' => [0b01110, 0b10001, 0b10001, 0b01111, 0b00001, 0b00010, 0b01100],
        'A' => [0b01110, 0b10001, 0b10001, 0b11111, 0b10001, 0b10001, 0b10001],
        'B' => [0b11110, 0b10001, 0b10001, 0b11110, 0b10001, 0b10001, 0b11110],
        'C' => [0b01110, 0b10001, 0b10000, 0b10000, 0b10000, 0b10001, 0b01110],
        'D' => [0b11100, 0b10010, 0b10001, 0b10001, 0b10001, 0b10010, 0b11100],
        'E' => [0b11111, 0b10000, 0b10000, 0b11110, 0b10000, 0b10000, 0b11111],
        'F' => [0b11111, 0b10000, 0b10000, 0b11110, 0b10000, 0b10000, 0b10000],
        'G' => [0b01110, 0b10001, 0b10000, 0b10111, 0b10001, 0b10001, 0b01110],
        'H' => [0b10001, 0b10001, 0b10001, 0b11111, 0b10001, 0b10001, 0b10001],
        'J' => [0b00111, 0b00010, 0b00010, 0b00010, 0b10010, 0b10010, 0b01100],
        'K' => [0b10001, 0b10010, 0b10100, 0b11000, 0b10100, 0b10010, 0b10001],
        'L' => [0b10000, 0b10000, 0b10000, 0b10000, 0b10000, 0b10000, 0b11111],
        'M' => [0b10001, 0b11011, 0b10101, 0b10101, 0b10001, 0b10001, 0b10001],
        'N' => [0b10001, 0b11001, 0b10101, 0b10011, 0b10001, 0b10001, 0b10001],
        'P' => [0b11110, 0b10001, 0b10001, 0b11110, 0b10000, 0b10000, 0b10000],
        'Q' => [0b01110, 0b10001, 0b10001, 0b10001, 0b10101, 0b10010, 0b01101],
        'R' => [0b11110, 0b10001, 0b10001, 0b11110, 0b10100, 0b10010, 0b10001],
        'S' => [0b01111, 0b10000, 0b10000, 0b01110, 0b00001, 0b00001, 0b11110],
        'T' => [0b11111, 0b00100, 0b00100, 0b00100, 0b00100, 0b00100, 0b00100],
        'U' => [0b10001, 0b10001, 0b10001, 0b10001, 0b10001, 0b10001, 0b01110],
        'V' => [0b10001, 0b10001, 0b10001, 0b10001, 0b10001, 0b01010, 0b00100],
        'W' => [0b10001, 0b10001, 0b10001, 0b10101, 0b10101, 0b11011, 0b10001],
        'X' => [0b10001, 0b10001, 0b01010, 0b00100, 0b01010, 0b10001, 0b10001],
        'Y' => [0b10001, 0b10001, 0b01010, 0b00100, 0b00100, 0b00100, 0b00100],
        'Z' => [0b11111, 0b00001, 0b00010, 0b00100, 0b01000, 0b10000, 0b11111],
        'a' => [0b00000, 0b01110, 0b00001, 0b01111, 0b10001, 0b10001, 0b01111],
        'b' => [0b10000, 0b10000, 0b10110, 0b11001, 0b10001, 0b10001, 0b11110],
        'd' => [0b00001, 0b00001, 0b01101, 0b10011, 0b10001, 0b10001, 0b01111],
        'e' => [0b00000, 0b01110, 0b10001, 0b11111, 0b10000, 0b10001, 0b01110],
        'f' => [0b00110, 0b01001, 0b01000, 0b11110, 0b01000, 0b01000, 0b01000],
        'h' => [0b10000, 0b10000, 0b10110, 0b11001, 0b10001, 0b10001, 0b10001],
        'm' => [0b00000, 0b00000, 0b11010, 0b10101, 0b10101, 0b10001, 0b10001],
        'n' => [0b00000, 0b00000, 0b10110, 0b11001, 0b10001, 0b10001, 0b10001],
        'r' => [0b00000, 0b00000, 0b10110, 0b11001, 0b10000, 0b10000, 0b10000],
        't' => [0b01000, 0b01000, 0b11110, 0b01000, 0b01000, 0b01001, 0b00110],
    ];

    /**
     * Bangkitkan kode CAPTCHA baru untuk konteks tertentu dan simpan hash-nya di session.
     */
    public function generate(Request $request, string $context): string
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

        $request->session()->put($this->sessionKey($context), [
            'hash' => $this->hashCode($code),
            'expires_at' => now()->addSeconds($ttlSeconds)->timestamp,
        ]);

        return $code;
    }

    /**
     * Verifikasi input CAPTCHA dan langsung hapus dari session (single-use anti-replay).
     */
    public function verifyAndConsume(Request $request, string $context, mixed $input): bool
    {
        if (! in_array($context, self::ALLOWED_CONTEXTS, true)) {
            return false;
        }

        $record = $request->session()->pull($this->sessionKey($context));

        if (! is_array($record) || ! isset($record['hash'], $record['expires_at'])) {
            return false;
        }

        if (now()->timestamp > (int) $record['expires_at']) {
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
     * Hapus state CAPTCHA untuk konteks tertentu dari session.
     */
    public function forget(Request $request, string $context): void
    {
        if (in_array($context, self::ALLOWED_CONTEXTS, true)) {
            $request->session()->forget($this->sessionKey($context));
        }
    }

    /**
     * Render kode CAPTCHA menjadi gambar PNG biner 24-bit RGB secara murni di PHP (tanpa ext-gd).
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

        // Garis gangguan diagonal & gelombang sinus ringan
        $linePalette = [
            [180, 172, 158],
            [168, 184, 175],
            [196, 166, 154],
        ];
        $lineCount = random_int(4, 5);
        for ($i = 0; $i < $lineCount; $i++) {
            $color = $linePalette[random_int(0, count($linePalette) - 1)];
            $y1 = random_int(6, $height - 7);
            $y2 = random_int(6, $height - 7);
            $this->drawLine($rows, $width, $height, 0, $y1, $width - 1, $y2, $color[0], $color[1], $color[2]);
        }

        // Gelombang halus melintasi kanvas
        $waveColor = $linePalette[random_int(0, count($linePalette) - 1)];
        $amp = random_int(4, 8);
        $phase = random_int(0, 628) / 100;
        $baseY = random_int(22, $height - 22);
        for ($x = 0; $x < $width; $x++) {
            $wy = (int) round($baseY + sin(($x / 22) + $phase) * $amp);
            $this->setPixel($rows, $width, $height, $x, $wy, $waveColor[0], $waveColor[1], $waveColor[2]);
            $this->setPixel($rows, $width, $height, $x, $wy + 1, $waveColor[0], $waveColor[1], $waveColor[2]);
        }

        // Render karakter kode dengan ukuran, posisi vertikal, dan kemiringan bervariasi
        $chars = str_split($code);
        $charCount = max(1, count($chars));
        $slotWidth = (int) floor(($width - 20) / $charCount);
        $inkPalette = [
            [31, 75, 59],   // Pine Green
            [28, 25, 23],   // Deep Charcoal
            [140, 63, 39],  // Terracotta Dark
            [41, 37, 36],   // Warm Stone Dark
        ];

        foreach ($chars as $idx => $char) {
            $glyph = self::FONT_5X7[$char] ?? self::FONT_5X7['X'];
            $scale = random_int(3, 4);
            $glyphW = 5 * $scale;
            $glyphH = 7 * $scale;
            $originX = 12 + ($idx * $slotWidth) + random_int(0, max(0, $slotWidth - $glyphW));
            $originY = (int) floor(($height - $glyphH) / 2) + random_int(-5, 5);
            $shear = random_int(-1, 1) * 0.18;
            $ink = $inkPalette[random_int(0, count($inkPalette) - 1)];

            for ($gy = 0; $gy < 7; $gy++) {
                $rowMask = $glyph[$gy];
                for ($gx = 0; $gx < 5; $gx++) {
                    if ((($rowMask >> (4 - $gx)) & 1) === 0) {
                        continue;
                    }

                    $skewOffset = (int) round(($gy - 3) * $scale * $shear);
                    $pxStart = $originX + ($gx * $scale) + $skewOffset;
                    $pyStart = $originY + ($gy * $scale);

                    for ($sy = 0; $sy < $scale; $sy++) {
                        for ($sx = 0; $sx < $scale; $sx++) {
                            $this->setPixel($rows, $width, $height, $pxStart + $sx, $pyStart + $sy, $ink[0], $ink[1], $ink[2]);
                        }
                    }
                }
            }
        }

        // Titik noise acak ringan agar lebih tahan terhadap OCR sederhana
        for ($i = 0; $i < 180; $i++) {
            $nx = random_int(0, $width - 1);
            $ny = random_int(0, $height - 1);
            $shade = random_int(110, 185);
            $this->setPixel($rows, $width, $height, $nx, $ny, $shade, $shade - 5, $shade - 10);
        }

        return $this->encodePng($rows, $width, $height);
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
            $this->setPixel($rows, $width, $height, $x, $y + 1, $r, $g, $b);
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
