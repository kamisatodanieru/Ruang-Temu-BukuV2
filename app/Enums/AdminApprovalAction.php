<?php

namespace App\Enums;

enum AdminApprovalAction: string
{
    case InviteAdmin = 'invite_admin';
    case ResetAdminTwoFactor = 'reset_admin_2fa';
    case DeactivateAdmin = 'deactivate_admin';

    public function label(): string
    {
        return match ($this) {
            self::InviteAdmin => 'Undang Admin Baru',
            self::ResetAdminTwoFactor => 'Reset 2FA Admin',
            self::DeactivateAdmin => 'Nonaktifkan Akun Admin',
        };
    }
}
