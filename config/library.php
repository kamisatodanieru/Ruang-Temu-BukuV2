<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Kebijakan Operasional Perpustakaan (Ruang Temu Buku)
    |--------------------------------------------------------------------------
    |
    | Nilai konfigurasi terpusat sesuai PRD v2.0 Bagian 5.1 & 15.
    |
    */

    'max_active_loans' => (int) env('LIBRARY_MAX_ACTIVE_LOANS', 3),

    'loan_duration_days' => (int) env('LIBRARY_LOAN_DURATION_DAYS', 7),

    'pending_expire_hours' => max(1, (int) env('LIBRARY_PENDING_EXPIRE_HOURS', 24)),

    'fine_per_day' => (int) env('LIBRARY_FINE_PER_DAY', 1000),

    'dormant_days' => max(1, (int) env('LIBRARY_DORMANT_DAYS', 90)),

    'member_verification' => [
        'max_upload_attempts' => max(1, (int) env('MEMBER_KTM_MAX_UPLOAD_ATTEMPTS', 3)),
        'prune_days' => max(1, (int) env('MEMBER_UNVERIFIED_PRUNE_DAYS', 7)),
        'identity_key' => env('MEMBER_IDENTITY_HMAC_KEY', ''),
        'pruner_db_connection' => env('MEMBER_PRUNER_DB_CONNECTION', ''),
    ],

    'invitation' => [
        'ttl_hours' => max(1, (int) env('USER_INVITATION_TTL_HOURS', 48)),
        'max_attempts' => max(3, (int) env('USER_INVITATION_MAX_ATTEMPTS', 5)),
    ],

    'four_eyes' => [
        'enabled' => (bool) env('ADMIN_FOUR_EYES_ENABLED', true),
        'ttl_hours' => max(1, (int) env('ADMIN_FOUR_EYES_TTL_HOURS', 24)),
    ],

    'password_recovery' => [
        'ttl_minutes' => max(5, (int) env('PASSWORD_RECOVERY_TTL_MINUTES', 15)),
        'max_attempts' => max(3, (int) env('PASSWORD_RECOVERY_MAX_ATTEMPTS', 5)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Kebijakan Backup & Pemulihan Sistem (ISO/IEC 27001 A.8.13 & NIST CP-9)
    |--------------------------------------------------------------------------
    |
    | Mengatur RPO, RTO, retensi arsip, disk penyimpanan, enkripsi AES-256
    | sesuai NIST SP 800-53 Rev. 5 CP-9(1) & CP-9(8), NIST CSF 2.0 PR.DS-11,
    | serta CIS Critical Security Controls v8 Control 11.
    |
    */
    'backup' => [
        'disk' => env('BACKUP_DISK', 'local'),
        'directory' => env('BACKUP_DIRECTORY', 'backups'),
        'offsite_disk' => env('BACKUP_OFFSITE_DISK', ''),
        'offsite_directory' => env('BACKUP_OFFSITE_DIRECTORY', 'backups'),
        'offsite_immutable' => (bool) env('BACKUP_OFFSITE_IMMUTABLE', true),
        'db_connection' => env('BACKUP_DB_CONNECTION', ''),
        'restore_test_connection' => env('BACKUP_RESTORE_TEST_CONNECTION', ''),
        'restore_test_max_age_days' => max(1, (int) env('BACKUP_RESTORE_TEST_MAX_AGE_DAYS', 30)),
        'allow_ui_delete' => (bool) env('BACKUP_ALLOW_UI_DELETE', true),
        'alert_email' => env('BACKUP_ALERT_EMAIL', ''),
        'alert_webhook_url' => env('BACKUP_ALERT_WEBHOOK_URL', ''),
        'rpo_hours' => (int) env('BACKUP_RPO_HOURS', 24),
        'rto_hours' => (int) env('BACKUP_RTO_HOURS', 4),
        'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 30),
        'max_backups' => (int) env('BACKUP_MAX_FILES', 10),
        'archive_password' => env('BACKUP_ARCHIVE_PASSWORD'),
        'signing_key' => env('BACKUP_SIGNING_KEY', ''),
        'allow_legacy_app_key_signing' => (bool) env('BACKUP_ALLOW_LEGACY_APP_KEY_SIGNING', false),
        'require_encryption' => (bool) env('BACKUP_REQUIRE_ENCRYPTION', env('APP_ENV') === 'production'),
        'schedule_disk' => env('BACKUP_SCHEDULE_DISK', 'local'),
        'schedule' => [
            'auto_prune' => true,
            'backup' => [
                'enabled' => true,
                'strategy' => env('BACKUP_SCHEDULE_STRATEGY', 'full_plus_diff'),
                'frequency' => 'daily',
                'time' => '02:00',
                'day_of_week' => 0,
                'day_of_month' => 1,
            ],
            'verify' => [
                'enabled' => true,
                'time' => '02:30',
            ],
        ],
        'core_tables' => [
            'migrations',
            'roles',
            'users',
            'webauthn_credentials',
            'two_factor_recovery_codes',
            'categories',
            'books',
            'tags',
            'book_tag',
            'loans',
            'fines',
            'payments',
            'activity_logs',
            'admin_approval_requests',
        ],
        'structure_only_tables' => [
            'password_reset_tokens',
            'password_recovery_tokens',
            'user_invitations',
            'sessions',
            'cache',
            'cache_locks',
            'jobs',
            'job_batches',
            'failed_jobs',
        ],
    ],

    'audit' => [
        'hot_retention_days' => max(1, (int) env('AUDIT_HOT_RETENTION_DAYS', 90)),
        'cold_retention_days' => max(365, (int) env('AUDIT_COLD_RETENTION_DAYS', 365)),
        'archive_disk' => env('AUDIT_ARCHIVE_DISK', 'audit_archive'),
        'archive_directory' => env('AUDIT_ARCHIVE_DIRECTORY', 'audit-logs'),
        'archiver_db_connection' => env('AUDIT_ARCHIVER_DB_CONNECTION', ''),
        'siem_enabled' => (bool) env('AUDIT_SIEM_ENABLED', false),
        'siem_channel' => env('AUDIT_SIEM_CHANNEL', 'audit_siem'),
    ],

    'reports' => [
        'max_export_rows' => (int) env('REPORT_MAX_EXPORT_ROWS', 10000),
    ],
];
