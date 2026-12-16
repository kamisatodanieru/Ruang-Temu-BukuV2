<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\PasswordRecoveryService;
use App\Support\EmailNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminResetAccessCommand extends Command
{
    protected $signature = 'app:admin-reset-access
        {email : Email akun Admin atau Petugas}
        {--reset-2fa : Sekaligus mereset seluruh kredensial 2FA WebAuthn dan kode pemulihan}';

    protected $description = 'Break-glass CLI untuk menerbitkan tautan pemulihan kata sandi staf/admin (dan opsional mereset 2FA).';

    public function handle(PasswordRecoveryService $recoveryService): int
    {
        $rawEmail = (string) $this->argument('email');

        if (EmailNormalizer::containsDisallowedUnicode($rawEmail)) {
            $this->error('Format alamat email mengandung karakter yang tidak diizinkan.');

            return self::FAILURE;
        }

        $email = EmailNormalizer::normalize($rawEmail);
        $user = User::query()->with('role')->where('email', $email)->first();

        if ($user === null || (! $user->isAdmin() && ! $user->isPetugas())) {
            $this->error('Akun Admin atau Petugas dengan email tersebut tidak ditemukan.');

            return self::FAILURE;
        }

        if (! $user->isActive()) {
            $this->error('Akun tersebut tidak aktif sehingga tidak dapat dipulihkan.');

            return self::FAILURE;
        }

        $resetTwoFactor = (bool) $this->option('reset-2fa');

        if ($resetTwoFactor) {
            DB::transaction(function () use ($user): void {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                $locked->webAuthnCredentials()->delete();
                $locked->recoveryCodes()->delete();
                $locked->two_factor_enabled_at = null;
                $locked->setRememberToken(Str::random(60));
                $locked->save();

                DB::table('sessions')->where('user_id', $locked->id)->delete();
            });
        }

        $handoff = $recoveryService->issueRecoveryLink($user->fresh('role'), null, null);

        ActivityLogger::record(
            action: ActivityLog::ACTION_ADMIN_BREAK_GLASS_RESET,
            description: $resetTwoFactor
                ? "CLI break-glass menerbitkan tautan pemulihan dan mereset 2FA untuk {$user->email}."
                : "CLI break-glass menerbitkan tautan pemulihan kata sandi untuk {$user->email}.",
            subject: $user,
            actor: null,
        );

        $this->info('Pemulihan akses break-glass berhasil diterbitkan:');
        $this->line('Nama            : '.$handoff['user']->name);
        $this->line('Email           : '.$handoff['user']->email);
        $this->line('Peran           : '.strtoupper((string) $handoff['user']->role?->name));
        $this->line('Reset 2FA       : '.($resetTwoFactor ? 'Ya' : 'Tidak'));
        $this->line('Tautan Reset    : '.$handoff['url']);
        $this->line('Kode Konfirmasi : '.$handoff['confirmation_code']);
        $this->line('Kedaluwarsa     : '.$handoff['expires_at']->format('d M Y H:i'));

        return self::SUCCESS;
    }
}
