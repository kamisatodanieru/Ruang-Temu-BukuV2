<?php

namespace App\Enums;

enum AdminApprovalAction: string
{
    case InviteAdmin = 'invite_admin';
    case RegenerateAdminInvitation = 'regenerate_admin_invitation';
    case ResetAdminTwoFactor = 'reset_admin_2fa';
    case DeactivateAdmin = 'deactivate_admin';
    case ReactivateAdmin = 'reactivate_admin';

    public function label(): string
    {
        return match ($this) {
            self::InviteAdmin => 'Undang Admin Baru',
            self::RegenerateAdminInvitation => 'Terbitkan Ulang Undangan Admin',
            self::ResetAdminTwoFactor => 'Reset 2FA Admin',
            self::DeactivateAdmin => 'Nonaktifkan Akun Admin',
            self::ReactivateAdmin => 'Aktifkan Kembali Akun Admin',
        };
    }
}
