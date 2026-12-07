<?php

namespace App\Console\Commands;

use App\Services\LoanService;
use Illuminate\Console\Command;
use Throwable;

class ExpirePendingLoansCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:expire-pending-loans';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tandai otomatis permintaan peminjaman pending yang melewati batas waktu pengambilan sebagai kedaluwarsa';

    public function handle(LoanService $loanService): int
    {
        try {
            $expiredCount = $loanService->expirePendingLoans();

            if ($expiredCount > 0) {
                $this->info("Berhasil menandai {$expiredCount} permintaan peminjaman pending sebagai kedaluwarsa.");
            } else {
                $this->info('Tidak ada permintaan peminjaman pending yang kedaluwarsa.');
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Gagal memproses kedaluwarsa permintaan peminjaman: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
