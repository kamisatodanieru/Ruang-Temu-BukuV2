<?php

namespace App\Console\Commands;

use App\Enums\RoleName;
use App\Models\User;
use App\Services\UserInvitationService;
use App\Support\EmailNormalizer;
use Illuminate\Console\Command;

class AdminInviteCommand extends Command
{
    protected $signature = 'app:admin-invite
        {name : Nama lengkap staf yang diundang}
        {email : Alamat email staf}
        {--role=admin : Peran akun (admin atau petugas)}';

    protected $description = 'Menerbitkan tautan undangan sekali pakai dan kode aktivasi out-of-band untuk Admin/Petugas baru.';

    public function handle(UserInvitationService $invitationService): int
    {
        $name = trim((string) $this->argument('name'));
        $rawEmail = (string) $this->argument('email');
        $roleInput = strtolower(trim((string) $this->option('role')));

        if ($name === '' || mb_strlen($name) > 150) {
            $this->error('Nama lengkap wajib diisi (maksimal 150 karakter).');

            return self::FAILURE;
        }

        if (EmailNormalizer::containsDisallowedUnicode($rawEmail)) {
            $this->error('Format alamat email mengandung karakter yang tidak diizinkan.');

            return self::FAILURE;
        }

        $email = EmailNormalizer::normalize($rawEmail);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $this->error('Format alamat email tidak valid.');

            return self::FAILURE;
        }

        $roleName = match ($roleInput) {
            RoleName::Admin->value => RoleName::Admin,
            RoleName::Petugas->value => RoleName::Petugas,
            default => null,
        };

        if ($roleName === null) {
            $this->error('Peran hanya mendukung admin atau petugas.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->error('Alamat email tersebut sudah terdaftar di sistem.');

            return self::FAILURE;
        }

        $handoff = $invitationService->createInvitedUser(
            name: $name,
            email: $email,
            roleName: $roleName,
            inviter: null,
            request: null,
        );

        $this->info('Undangan akun staf berhasil dibuat (berlaku sekali pakai):');
        $this->line('Nama            : '.$handoff['user']->name);
        $this->line('Email           : '.$handoff['user']->email);
        $this->line('Peran           : '.$roleName->label());
        $this->line('Tautan Aktivasi : '.$handoff['url']);
        $this->line('Kode Aktivasi   : '.$handoff['activation_code']);
        $this->line('Kedaluwarsa     : '.$handoff['expires_at']->format('d M Y H:i'));

        return self::SUCCESS;
    }
}
