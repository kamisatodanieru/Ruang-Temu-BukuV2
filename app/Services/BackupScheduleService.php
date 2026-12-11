<?php

namespace App\Services;

use App\Models\User;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BackupScheduleService
{
    /**
     * @var list<string>
     */
    public const BACKUP_FREQUENCIES = [
        'every_six_hours',
        'twice_daily',
        'daily',
        'weekly',
        'monthly',
    ];

    /**
     * @var list<string>
     */
    public const BACKUP_STRATEGIES = [
        'full_plus_diff',
        'full_only',
    ];

    /**
     * @var array<int, string>
     */
    public const DAYS_OF_WEEK = [
        0 => 'Minggu',
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
    ];

    private const STORAGE_FILENAME = 'backup_schedule.json';

    public function scheduleDisk(): string
    {
        return (string) config('library.backup.schedule_disk', 'local');
    }

    /**
     * @return array{
     *     auto_prune: bool,
     *     backup: array{enabled: bool, strategy: string, frequency: string, time: string, day_of_week: int, day_of_month: int},
     *     verify: array{enabled: bool, time: string},
     *     updated_at: string|null,
     *     updated_by: string|null
     * }
     */
    public function defaultSchedule(): array
    {
        return $this->sanitizePayload([
            'auto_prune' => (bool) config('library.backup.schedule.auto_prune', true),
            'backup' => [
                'enabled' => true,
                'strategy' => (string) config('library.backup.schedule.backup.strategy', 'full_plus_diff'),
                'frequency' => (string) config('library.backup.schedule.backup.frequency', 'daily'),
                'time' => (string) config('library.backup.schedule.backup.time', '02:00'),
                'day_of_week' => (int) config('library.backup.schedule.backup.day_of_week', 0),
                'day_of_month' => (int) config('library.backup.schedule.backup.day_of_month', 1),
            ],
            'verify' => [
                'enabled' => true,
                'time' => (string) config('library.backup.schedule.verify.time', '02:30'),
            ],
            'updated_at' => null,
            'updated_by' => null,
        ]);
    }

    /**
     * Ambil konfigurasi jadwal backup tersimpan (bertanda tangan HMAC) atau kembalikan jadwal bawaan.
     *
     * @return array{
     *     auto_prune: bool,
     *     backup: array{enabled: bool, strategy: string, frequency: string, time: string, day_of_week: int, day_of_month: int},
     *     verify: array{enabled: bool, time: string},
     *     updated_at: string|null,
     *     updated_by: string|null
     * }
     */
    public function getSchedule(): array
    {
        try {
            $disk = Storage::disk($this->scheduleDisk());
            if (! $disk->exists(self::STORAGE_FILENAME)) {
                return $this->defaultSchedule();
            }

            $raw = $disk->get(self::STORAGE_FILENAME);
            if (! is_string($raw) || trim($raw) === '') {
                return $this->defaultSchedule();
            }

            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                return $this->defaultSchedule();
            }

            $providedSignature = (string) ($decoded['signature'] ?? '');
            $payloadWithoutSignature = $decoded;
            unset($payloadWithoutSignature['signature']);

            $expectedSignature = $this->signPayload($payloadWithoutSignature);
            $valid = $providedSignature !== '' && hash_equals($expectedSignature, $providedSignature);

            // Kompatibilitas file jadwal lama hanya aktif jika diizinkan eksplisit di konfigurasi server
            if (! $valid
                && (bool) config('library.backup.allow_legacy_app_key_signing', false)
                && ! array_key_exists('signing_key_scope', $payloadWithoutSignature)
                && app(BackupService::class)->isDedicatedSigningKeyConfigured()) {
                $legacyKey = trim((string) (config('app.key') ?? ''));
                if ($legacyKey !== '') {
                    $legacySig = $this->signPayload($payloadWithoutSignature, $legacyKey);
                    $valid = $providedSignature !== '' && hash_equals($legacySig, $providedSignature);
                }
            }

            if (! $valid) {
                try {
                    Log::warning('Tanda tangan konfigurasi jadwal backup tidak valid; menggunakan jadwal bawaan.');
                } catch (Throwable) {
                    // Abaikan bila logger tidak tersedia saat boot darurat
                }

                return $this->defaultSchedule();
            }

            return $this->sanitizePayload($payloadWithoutSignature);
        } catch (Throwable) {
            return $this->defaultSchedule();
        }
    }

    /**
     * Simpan konfigurasi jadwal backup bertanda tangan HMAC-SHA256 ke penyimpanan privat.
     *
     * @param  array<string, mixed>  $input
     * @return array{
     *     auto_prune: bool,
     *     backup: array{enabled: bool, strategy: string, frequency: string, time: string, day_of_week: int, day_of_month: int},
     *     verify: array{enabled: bool, time: string},
     *     updated_at: string|null,
     *     updated_by: string|null
     * }
     */
    public function saveSchedule(array $input, ?User $actor = null): array
    {
        $payload = $this->sanitizePayload($input);
        $payload['updated_at'] = now()->toIso8601String();
        $payload['updated_by'] = $actor?->email ?? 'admin';
        $payload['signing_key_scope'] = app(BackupService::class)->isDedicatedSigningKeyConfigured() ? 'dedicated' : 'app_key';

        $stored = $payload;
        $stored['signature'] = $this->signPayload($payload);

        $json = (string) json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        Storage::disk($this->scheduleDisk())->put(self::STORAGE_FILENAME, $json);

        unset($payload['signing_key_scope']);

        return $payload;
    }

    /**
     * Hapus kustomisasi jadwal dan kembalikan ke pengaturan bawaan.
     *
     * @return array{
     *     auto_prune: bool,
     *     backup: array{enabled: bool, strategy: string, frequency: string, time: string, day_of_week: int, day_of_month: int},
     *     verify: array{enabled: bool, time: string},
     *     updated_at: string|null,
     *     updated_by: string|null
     * }
     */
    public function resetSchedule(): array
    {
        $disk = Storage::disk($this->scheduleDisk());
        if ($disk->exists(self::STORAGE_FILENAME)) {
            $disk->delete(self::STORAGE_FILENAME);
        }

        return $this->defaultSchedule();
    }

    public function buildCronExpression(string $frequency, string $time, int $dayOfWeek = 0, int $dayOfMonth = 1): string
    {
        $safeTime = $this->normalizeTime($time, '02:00');
        [$hour, $minute] = array_map('intval', explode(':', $safeTime));
        $dayOfWeek = max(0, min(6, $dayOfWeek));
        $dayOfMonth = max(1, min(28, $dayOfMonth));

        return match ($frequency) {
            'every_six_hours' => (function () use ($hour, $minute): string {
                $h0 = $hour % 6;
                $hours = implode(',', [$h0, $h0 + 6, $h0 + 12, $h0 + 18]);

                return "{$minute} {$hours} * * *";
            })(),
            'twice_daily' => (function () use ($hour, $minute): string {
                $h0 = $hour % 12;
                $hours = implode(',', [$h0, $h0 + 12]);

                return "{$minute} {$hours} * * *";
            })(),
            'weekly' => "{$minute} {$hour} * * {$dayOfWeek}",
            'monthly' => "{$minute} {$hour} {$dayOfMonth} * *",
            default => "{$minute} {$hour} * * *",
        };
    }

    public function buildDifferentialCronExpression(string $time, int $fullDayOfWeek = 0): string
    {
        $safeTime = $this->normalizeTime($time, '02:00');
        [$hour, $minute] = array_map('intval', explode(':', $safeTime));
        $fullDayOfWeek = max(0, min(6, $fullDayOfWeek));
        $diffDays = array_values(array_filter(range(0, 6), static fn (int $d): bool => $d !== $fullDayOfWeek));

        return "{$minute} {$hour} * * ".implode(',', $diffDays);
    }

    public function nextRunAt(string $cronExpression): Carbon
    {
        $tz = (string) config('app.timezone', 'Asia/Jakarta');
        $now = Carbon::now($tz);
        $next = (new CronExpression($cronExpression))->getNextRunDate($now->toDateTimeImmutable());

        return Carbon::instance($next)->setTimezone($tz);
    }

    public function describeTask(string $frequency, string $time, int $dayOfWeek = 0, int $dayOfMonth = 1): string
    {
        $safeTime = $this->normalizeTime($time, '02:00');
        [$hour, $minute] = array_map('intval', explode(':', $safeTime));
        $mm = str_pad((string) $minute, 2, '0', STR_PAD_LEFT);
        $dayName = self::DAYS_OF_WEEK[max(0, min(6, $dayOfWeek))] ?? 'Minggu';
        $dayOfMonth = max(1, min(28, $dayOfMonth));

        return match ($frequency) {
            'every_six_hours' => (function () use ($hour, $mm): string {
                $h0 = $hour % 6;
                $slots = array_map(
                    fn (int $h): string => str_pad((string) $h, 2, '0', STR_PAD_LEFT).':'.$mm,
                    [$h0, $h0 + 6, $h0 + 12, $h0 + 18]
                );

                return 'Setiap 6 jam ('.implode(', ', $slots).' WIB)';
            })(),
            'twice_daily' => (function () use ($hour, $mm): string {
                $h0 = $hour % 12;
                $slot1 = str_pad((string) $h0, 2, '0', STR_PAD_LEFT).':'.$mm;
                $slot2 = str_pad((string) ($h0 + 12), 2, '0', STR_PAD_LEFT).':'.$mm;

                return "Setiap 12 jam ({$slot1} & {$slot2} WIB)";
            })(),
            'weekly' => "Setiap {$dayName} pukul {$safeTime} WIB",
            'monthly' => "Tanggal {$dayOfMonth} tiap bulan pukul {$safeTime} WIB",
            default => "Setiap hari pukul {$safeTime} WIB",
        };
    }

    /**
     * Siapkan data lengkap jadwal beserta ekspresi cron, ringkasan, dan waktu eksekusi berikutnya untuk UI Admin.
     *
     * @return array<string, mixed>
     */
    public function getScheduleViewData(): array
    {
        $cfg = $this->getSchedule();

        $backupCron = $this->buildCronExpression(
            $cfg['backup']['frequency'],
            $cfg['backup']['time'],
            $cfg['backup']['day_of_week'],
            $cfg['backup']['day_of_month'],
        );
        $verifyCron = $this->buildCronExpression('daily', $cfg['verify']['time']);

        $backupNext = $this->nextRunAt($backupCron);
        $verifyNext = $this->nextRunAt($verifyCron);
        $backupSummary = ($cfg['backup']['strategy'] === 'full_plus_diff' && $cfg['backup']['frequency'] === 'daily')
            ? 'Full '.(self::DAYS_OF_WEEK[$cfg['backup']['day_of_week']] ?? 'Minggu')." + Differential harian pukul {$cfg['backup']['time']} WIB"
            : $this->describeTask(
                $cfg['backup']['frequency'],
                $cfg['backup']['time'],
                $cfg['backup']['day_of_week'],
                $cfg['backup']['day_of_month'],
            );

        return [
            'auto_prune' => $cfg['auto_prune'],
            'updated_at' => $cfg['updated_at'],
            'updated_by' => $cfg['updated_by'],
            'backup' => [
                ...$cfg['backup'],
                'cron' => $backupCron,
                'next_run_at' => $backupNext,
                'summary' => $backupSummary,
            ],
            'verify' => [
                ...$cfg['verify'],
                'cron' => $verifyCron,
                'next_run_at' => $verifyNext,
                'summary' => $this->describeTask('daily', $cfg['verify']['time']),
            ],
            'overview' => [
                'is_active' => true,
                'headline' => 'Wajib Aktif',
                'next_backup_at' => $backupNext,
                'next_backup_summary' => $backupSummary,
            ],
        ];
    }

    /**
     * Daftarkan seluruh tugas backup & verifikasi terjadwal secara dinamis ke Laravel Scheduler.
     */
    public function registerSchedule(Schedule $schedule): void
    {
        $cfg = $this->getSchedule();
        $tz = (string) config('app.timezone', 'Asia/Jakarta');
        $pruneSuffix = $cfg['auto_prune'] ? ' --prune' : '';

        if ($cfg['backup']['strategy'] === 'full_plus_diff' && $cfg['backup']['frequency'] === 'daily') {
            $fullCron = $this->buildCronExpression(
                'weekly',
                $cfg['backup']['time'],
                $cfg['backup']['day_of_week'],
                $cfg['backup']['day_of_month'],
            );
            $diffCron = $this->buildDifferentialCronExpression(
                $cfg['backup']['time'],
                $cfg['backup']['day_of_week'],
            );

            $schedule->command("app:backup --type=full{$pruneSuffix}")
                ->cron($fullCron)
                ->timezone($tz)
                ->withoutOverlapping()
                ->description('Cadangan penuh mingguan otomatis (Basis Data + Seluruh Sampul Buku)');

            $schedule->command("app:backup --type=diff{$pruneSuffix}")
                ->cron($diffCron)
                ->timezone($tz)
                ->withoutOverlapping()
                ->description('Cadangan differential harian otomatis (Basis Data + Delta Sampul Buku)');
        } else {
            $backupCron = $this->buildCronExpression(
                $cfg['backup']['frequency'],
                $cfg['backup']['time'],
                $cfg['backup']['day_of_week'],
                $cfg['backup']['day_of_month'],
            );
            $schedule->command("app:backup --type=full{$pruneSuffix}")
                ->cron($backupCron)
                ->timezone($tz)
                ->withoutOverlapping()
                ->description('Cadangan otomatis terjadwal (Basis Data + Sampul Buku)');
        }

        $verifyCron = $this->buildCronExpression('daily', $cfg['verify']['time']);
        $schedule->command('app:backup-verify')
            ->cron($verifyCron)
            ->timezone($tz)
            ->withoutOverlapping()
            ->description('Verifikasi integritas SHA-256 harian atas backup terbaru (NIST CP-9(1))');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     auto_prune: bool,
     *     backup: array{enabled: bool, strategy: string, frequency: string, time: string, day_of_week: int, day_of_month: int},
     *     verify: array{enabled: bool, time: string},
     *     updated_at: string|null,
     *     updated_by: string|null
     * }
     */
    private function sanitizePayload(array $input): array
    {
        $backupIn = is_array($input['backup'] ?? null)
            ? $input['backup']
            : (is_array($input['full'] ?? null)
                ? $input['full']
                : (is_array($input['db'] ?? null) ? $input['db'] : []));
        $verifyIn = is_array($input['verify'] ?? null) ? $input['verify'] : [];

        $backupFreq = (string) ($backupIn['frequency'] ?? 'daily');
        if (! in_array($backupFreq, self::BACKUP_FREQUENCIES, true)) {
            $backupFreq = 'daily';
        }

        $strategy = (string) ($backupIn['strategy'] ?? config('library.backup.schedule.backup.strategy', 'full_plus_diff'));
        if (! in_array($strategy, self::BACKUP_STRATEGIES, true)) {
            $strategy = 'full_plus_diff';
        }

        return [
            'auto_prune' => (bool) ($input['auto_prune'] ?? true),
            'backup' => [
                'enabled' => true,
                'strategy' => $strategy,
                'frequency' => $backupFreq,
                'time' => $this->normalizeTime((string) ($backupIn['time'] ?? '02:00'), '02:00'),
                'day_of_week' => max(0, min(6, (int) ($backupIn['day_of_week'] ?? 0))),
                'day_of_month' => max(1, min(28, (int) ($backupIn['day_of_month'] ?? 1))),
            ],
            'verify' => [
                'enabled' => true,
                'time' => $this->normalizeTime((string) ($verifyIn['time'] ?? '02:30'), '02:30'),
            ],
            'updated_at' => is_string($input['updated_at'] ?? null) ? $input['updated_at'] : null,
            'updated_by' => is_string($input['updated_by'] ?? null) ? $input['updated_by'] : null,
        ];
    }

    private function normalizeTime(string $time, string $fallback): string
    {
        $trimmed = trim($time);

        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $trimmed) === 1 ? $trimmed : $fallback;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signPayload(array $payload, ?string $secret = null): string
    {
        $sorted = $this->sortRecursive($payload);
        $canonical = (string) json_encode($sorted, JSON_UNESCAPED_SLASHES);
        $key = $secret ?? app(BackupService::class)->signingKey();

        return hash_hmac('sha256', $canonical, $key);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sortRecursive(array $data): array
    {
        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortRecursive($value);
            }
        }

        return $data;
    }
}
