<?php

namespace App\Console\Commands;

use App\Services\MemberVerificationService;
use Illuminate\Console\Command;

class PruneUnverifiedMembersCommand extends Command
{
    protected $signature = 'app:prune-unverified-members {--days= : Override ambang hari pembersihan akun belum terverifikasi}';

    protected $description = 'Menghapus akun anggota yang belum terverifikasi melebihi batas hari beserta foto KTM privatnya.';

    public function handle(MemberVerificationService $verificationService): int
    {
        $daysOption = $this->option('days');
        $days = is_numeric($daysOption) ? max(1, (int) $daysOption) : null;

        $deletedCount = $verificationService->pruneUnverifiedMembers($days);

        $this->info("Pembersihan selesai: {$deletedCount} akun anggota belum terverifikasi dihapus.");

        return self::SUCCESS;
    }
}
