<?php

namespace App\Enums;

enum UserStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case PendingVerification = 'pending_verification';
    case Invited = 'invited';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktif',
            self::Inactive => 'Nonaktif',
            self::PendingVerification => 'Menunggu Verifikasi',
            self::Invited => 'Diundang',
        };
    }
}
