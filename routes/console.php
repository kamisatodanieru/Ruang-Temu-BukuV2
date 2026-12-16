<?php

use App\Services\BackupScheduleService;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Jadwal Otomatis Backup & Verifikasi Integritas Dinamis (ISO/IEC 27001 A.8.13, NIST CP-9 & CIS Control 11.2)
$schedule = app(ConsoleSchedule::class);
$tz = (string) config('app.timezone', 'Asia/Jakarta');

app(BackupScheduleService::class)->registerSchedule($schedule);

// Uji Restore Otomatis Mingguan ke DB Uji Terisolasi (Anti-Kasus GitLab & Verifikasi RTO)
$schedule->command('app:backup-restore-test')
    ->weeklyOn(0, '03:00')
    ->timezone($tz)
    ->withoutOverlapping()
    ->name('library-backup-restore-test');

// Arsip & Retensi Audit Log Bulanan (Hot 90 Hari -> Cold Terenkripsi 365 Hari)
$schedule->command('app:audit-archive')
    ->monthlyOn(1, '01:00')
    ->timezone($tz)
    ->withoutOverlapping()
    ->name('library-audit-archive');

// Auto-Expire Permintaan Peminjaman Pending yang Melewati Batas Waktu Pengambilan
$schedule->command('app:expire-pending-loans')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->name('library-expire-pending-loans');

// Pembersihan Akun Anggota Belum Terverifikasi Usang (> 7 hari) beserta Foto KTM Privatnya
$schedule->command('app:prune-unverified-members')
    ->dailyAt('03:30')
    ->timezone($tz)
    ->withoutOverlapping()
    ->name('library-prune-unverified-members');
