<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    public const ACTION_LOGIN_FAILED = 'auth.login_failed';

    public const ACTION_ACCESS_DENIED = 'auth.access_denied';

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
            'auth.session_hijack_suspected',
            'backup.verify_failed',
            'backup.restore_test_failed',
            'backup.failed',
        ], true);
    }
}
