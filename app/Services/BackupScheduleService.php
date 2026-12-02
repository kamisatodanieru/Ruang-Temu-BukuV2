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
    public const DB_FREQUENCIES = [
        'every_six_hours',
        'twice_daily',
        'daily',
        'weekly',
    ];

    /**
     * @var list<string>
     */
    public const FULL_FREQUENCIES = [
        'daily',
        'weekly',
        'monthly',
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
     *     db: array{enabled: bool, frequency: string, time: string, day_of_week: int},
     *     full: array{enabled: bool, frequency: string, time: string, day_of_week: int, day_of_month: int},
     *     verify: array{enabled: bool, time: string},
     *     updated_at: string|null,
     *     updated_by: string|null
     * }
     */
    public function defaultSchedule(): array
    {
        return $this->sanitizePayload([
            'auto_prune' => (bool) config('library.backup.schedule.auto_prune', true),
            'db' => [
                'enabled' => (bool) config('library.backup.schedule.db.enabled', true),
                'frequency' => (string) config('library.backup.schedule.db.frequency', 'daily'),
                'time' => (string) config('library.backup.schedule.db.time', '02:00'),
                'day_of_week' => (int) config('library.backup.schedule.db.day_of_week', 0),
            ],
            'full' => [
                'enabled' => (bool) config('library.backup.schedule.full.enabled', true),
                'frequency' => (string) config('library.backup.schedule.full.frequency', 'weekly'),
                'time' => (string) config('library.backup.schedule.full.time', '03:00'),
                'day_of_week' => (int) config('library.backup.schedule.full.day_of_week', 0),
                'day_of_month' => (int) config('library.backup.schedule.full.day_of_month', 1),
            ],
            'verify' => [
                'enabled' => (bool) config('library.backup.schedule.verify.enabled', true),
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
     *     db: array{enabled: bool, frequency: string, time: string, day_of_week: int},
     *     full: array{enabled: bool, frequency: string, time: string, day_of_week: int, day_of_month: int},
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
            if ($providedSignature === '' || ! hash_equals($expectedSignature, $providedSignature)) {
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
     *     db: array{enabled: bool, frequency: string, time: string, day_of_week: int},
     *     full: array{enabled: bool, frequency: string, time: string, day_of_week: int, day_of_month: int},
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

        $stored = $payload;
        $stored['signature'] = $this->signPayload($payload);

        $json = (string) json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        Storage::disk($this->scheduleDisk())->put(self::STORAGE_FILENAME, $json);

        return $payload;
    }

    /**
     * Hapus kustomisasi jadwal dan kembalikan ke pengaturan bawaan.
     *
     * @return array{
     *     auto_prune: bool,
     *     db: array{enabled: bool, frequency: string, time: string, day_of_week: int},
     *     full: array{enabled: bool, frequency: string, time: string, day_of_week: int, day_of_month: int},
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

        $dbCron = $this->buildCronExpression($cfg['db']['frequency'], $cfg['db']['time'], $cfg['db']['day_of_week']);
        $fullCron = $this->buildCronExpression($cfg['full']['frequency'], $cfg['full']['time'], $cfg['full']['day_of_week'], $cfg['full']['day_of_month']);
        $verifyCron = $this->buildCronExpression('daily', $cfg['verify']['time']);

        $dbNext = $cfg['db']['enabled'] ? $this->nextRunAt($dbCron) : null;
        $fullNext = $cfg['full']['enabled'] ? $this->nextRunAt($fullCron) : null;
        $verifyNext = $cfg['verify']['enabled'] ? $this->nextRunAt($verifyCron) : null;

        $enabledBackupCount = ($cfg['db']['enabled'] ? 1 : 0) + ($cfg['full']['enabled'] ? 1 : 0);

        $earliestCarbon = null;
        $earliestLabel = null;
        if ($dbNext !== null) {
            $earliestCarbon = $dbNext;
            $earliestLabel = 'Basis Data';
        }
        if ($fullNext !== null && ($earliestCarbon === null || $fullNext->lt($earliestCarbon))) {
            $earliestCarbon = $fullNext;
            $earliestLabel = 'Lengkap';
        }

        return [
            'auto_prune' => $cfg['auto_prune'],
            'updated_at' => $cfg['updated_at'],
            'updated_by' => $cfg['updated_by'],
            'db' => [
                ...$cfg['db'],
                'cron' => $dbCron,
                'next_run_at' => $dbNext,
                'summary' => $cfg['db']['enabled']
                    ? $this->describeTask($cfg['db']['frequency'], $cfg['db']['time'], $cfg['db']['day_of_week'])
                    : 'Nonaktif',
            ],
            'full' => [
                ...$cfg['full'],
                'cron' => $fullCron,
                'next_run_at' => $fullNext,
                'summary' => $cfg['full']['enabled']
                    ? $this->describeTask($cfg['full']['frequency'], $cfg['full']['time'], $cfg['full']['day_of_week'], $cfg['full']['day_of_month'])
                    : 'Nonaktif',
            ],
            'verify' => [
                ...$cfg['verify'],
                'cron' => $verifyCron,
                'next_run_at' => $verifyNext,
                'summary' => $cfg['verify']['enabled']
                    ? $this->describeTask('daily', $cfg['verify']['time'])
                    : 'Nonaktif',
            ],
            'overview' => [
                'is_active' => $enabledBackupCount > 0,
                'enabled_count' => $enabledBackupCount,
                'headline' => $enabledBackupCount > 0 ? "{$enabledBackupCount} Jadwal Aktif" : 'Nonaktif',
                'next_backup_at' => $earliestCarbon,
                'next_backup_label' => $earliestLabel,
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

        if ($cfg['db']['enabled']) {
            $dbCron = $this->buildCronExpression($cfg['db']['frequency'], $cfg['db']['time'], $cfg['db']['day_of_week']);
            $schedule->command("app:backup --type=db{$pruneSuffix}")
                ->cron($dbCron)
                ->timezone($tz)
                ->withoutOverlapping()
                ->description('Backup database terjadwal');
        }

        if ($cfg['verify']['enabled']) {
            $verifyCron = $this->buildCronExpression('daily', $cfg['verify']['time']);
            $schedule->command('app:backup-verify')
                ->cron($verifyCron)
                ->timezone($tz)
                ->withoutOverlapping()
                ->description('Verifikasi integritas SHA-256 harian atas backup terbaru (NIST CP-9(1))');
        }

        if ($cfg['full']['enabled']) {
            $fullCron = $this->buildCronExpression($cfg['full']['frequency'], $cfg['full']['time'], $cfg['full']['day_of_week'], $cfg['full']['day_of_month']);
            $schedule->command("app:backup --type=full{$pruneSuffix}")
                ->cron($fullCron)
                ->timezone($tz)
                ->withoutOverlapping()
                ->description('Full backup terjadwal (Database + Sampul Buku)');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     auto_prune: bool,
     *     db: array{enabled: bool, frequency: string, time: string, day_of_week: int},
     *     full: array{enabled: bool, frequency: string, time: string, day_of_week: int, day_of_month: int},
     *     verify: array{enabled: bool, time: string},
     *     updated_at: string|null,
     *     updated_by: string|null
     * }
     */
    private function sanitizePayload(array $input): array
    {
        $dbIn = is_array($input['db'] ?? null) ? $input['db'] : [];
        $fullIn = is_array($input['full'] ?? null) ? $input['full'] : [];
        $verifyIn = is_array($input['verify'] ?? null) ? $input['verify'] : [];

        $dbFreq = (string) ($dbIn['frequency'] ?? 'daily');
        if (! in_array($dbFreq, self::DB_FREQUENCIES, true)) {
            $dbFreq = 'daily';
        }

        $fullFreq = (string) ($fullIn['frequency'] ?? 'weekly');
        if (! in_array($fullFreq, self::FULL_FREQUENCIES, true)) {
            $fullFreq = 'weekly';
        }

        return [
            'auto_prune' => (bool) ($input['auto_prune'] ?? true),
            'db' => [
                'enabled' => (bool) ($dbIn['enabled'] ?? true),
                'frequency' => $dbFreq,
                'time' => $this->normalizeTime((string) ($dbIn['time'] ?? '02:00'), '02:00'),
                'day_of_week' => max(0, min(6, (int) ($dbIn['day_of_week'] ?? 0))),
            ],
            'full' => [
                'enabled' => (bool) ($fullIn['enabled'] ?? true),
                'frequency' => $fullFreq,
                'time' => $this->normalizeTime((string) ($fullIn['time'] ?? '03:00'), '03:00'),
                'day_of_week' => max(0, min(6, (int) ($fullIn['day_of_week'] ?? 0))),
                'day_of_month' => max(1, min(28, (int) ($fullIn['day_of_month'] ?? 1))),
            ],
            'verify' => [
                'enabled' => (bool) ($verifyIn['enabled'] ?? true),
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
    private function signPayload(array $payload): string
    {
        $sorted = $this->sortRecursive($payload);
        $canonical = (string) json_encode($sorted, JSON_UNESCAPED_SLASHES);
        $secret = (string) config('app.key', 'ruang-temu-buku-schedule-key');

        return hash_hmac('sha256', $canonical, $secret);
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
