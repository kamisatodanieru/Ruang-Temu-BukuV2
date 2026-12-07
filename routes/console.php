<?php

use App\Services\BackupScheduleService;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Jadwal Otomatis Backup & Verifikasi Integritas Dinamis (ISO/IEC 27001 A.8.13, NIST CP-9 & CIS Control 11.2)
app(BackupScheduleService::class)->registerSchedule(
    app(ConsoleSchedule::class)
);

// Auto-Expire Permintaan Peminjaman Pending yang Melewati Batas Waktu Pengambilan
app(ConsoleSchedule::class)
    ->command('app:expire-pending-loans')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->name('library-expire-pending-loans');
