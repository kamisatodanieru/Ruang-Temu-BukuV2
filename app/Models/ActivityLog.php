<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    public const ACTION_LOGIN_FAILED = 'auth.login_failed';

    public const ACTION_ACCESS_DENIED = 'auth.access_denied';

    public const ACTION_2FA_VERIFIED = 'auth.2fa_verified';

    public const ACTION_2FA_FAILED = 'auth.2fa_failed';

    public const ACTION_2FA_SIGN_COUNT_ANOMALY = 'auth.2fa_sign_count_anomaly';

    public const ACTION_2FA_CREDENTIAL_REGISTERED = 'auth.2fa_credential_registered';

    public const ACTION_2FA_CREDENTIAL_DELETED = 'auth.2fa_credential_deleted';

    public const ACTION_2FA_RECOVERY_REGENERATED = 'auth.2fa_recovery_codes_regenerated';

    public const ACTION_2FA_RESET_BY_ADMIN = 'auth.2fa_reset_by_admin';

    public const ACTION_MEMBER_KTM_UPLOADED = 'member.ktm_uploaded';

    public const ACTION_MEMBER_KTM_VIEWED = 'member.ktm_viewed';

    public const ACTION_MEMBER_VERIFIED = 'member.verified';

    public const ACTION_MEMBER_VERIFICATION_REJECTED = 'member.verification_rejected';

    public const ACTION_MEMBER_UNVERIFIED_PRUNED = 'member.unverified_pruned';

    public const ACTION_USER_INVITED = 'user.invited';

    public const ACTION_USER_INVITATION_REGENERATED = 'user.invitation_regenerated';

    public const ACTION_USER_INVITATION_CANCELLED = 'user.invitation_cancelled';

    public const ACTION_USER_INVITATION_ACCEPTED = 'user.invitation_accepted';

    public const ACTION_USER_INVITATION_FAILED = 'user.invitation_failed';

    public const ACTION_ADMIN_APPROVAL_REQUESTED = 'admin.approval_requested';

    public const ACTION_ADMIN_APPROVAL_APPROVED = 'admin.approval_approved';

    public const ACTION_ADMIN_APPROVAL_REJECTED = 'admin.approval_rejected';

    public const ACTION_ADMIN_APPROVAL_CANCELLED = 'admin.approval_cancelled';

    public const ACTION_PASSWORD_RECOVERY_ISSUED = 'auth.password_recovery_issued';

    public const ACTION_PASSWORD_RECOVERY_COMPLETED = 'auth.password_recovery_completed';

    public const ACTION_PASSWORD_RECOVERY_FAILED = 'auth.password_recovery_failed';

    public const ACTION_ADMIN_BREAK_GLASS_RESET = 'admin.break_glass_reset';

    protected $fillable = [
        'user_id',
        'action',
        'subject_type',
        'subject_id',
        'description',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isLoginFailed(): bool
    {
        return $this->action === self::ACTION_LOGIN_FAILED;
    }

    public function isSecurityAlert(): bool
    {
        return in_array($this->action, [
            self::ACTION_LOGIN_FAILED,
            self::ACTION_ACCESS_DENIED,
            self::ACTION_2FA_FAILED,
            self::ACTION_2FA_SIGN_COUNT_ANOMALY,
            self::ACTION_USER_INVITATION_FAILED,
            self::ACTION_PASSWORD_RECOVERY_FAILED,
            self::ACTION_ADMIN_BREAK_GLASS_RESET,
            'auth.session_hijack_suspected',
            'backup.verify_failed',
            'backup.restore_test_failed',
            'backup.failed',
        ], true);
    }
}
