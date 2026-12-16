-- ============================================================================
-- Ruang Temu Buku v2 — Skrip Pembagian Hak Akses DBMS (MySQL / MariaDB)
-- Prinsip: Least Privilege, Segregation of Duties, dan Append-Only Audit Log
-- ============================================================================
-- PETUNJUK PENGGUNAAN:
-- 1. Jalankan skrip ini sebagai user DBA / root MySQL saat setup atau audit DB.
-- 2. GANTI seluruh password placeholder ('GANTI_PASSWORD_...') dengan kredensial
--    acak yang kuat sebelum menjalankan di server nyata.
-- 3. Gunakan 'rtb_app' pada .env runtime aplikasi dan 'rtb_migrator' HANYA
--    saat menjalankan `php artisan migrate`.
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `ruang_temu_bukuv2`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

CREATE DATABASE IF NOT EXISTS `ruang_temu_bukuv2_restore_test`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 1. Akun Migrasi (DDL + DML) — hanya dipakai saat rilis / `php artisan migrate`
--    Segregation of Duties: pengembang/migrator terpisah dari akun runtime.
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'rtb_migrator'@'127.0.0.1'
    IDENTIFIED BY 'GANTI_PASSWORD_MIGRATOR_KUAT'
    REQUIRE SSL;
CREATE USER IF NOT EXISTS 'rtb_migrator'@'localhost'
    IDENTIFIED BY 'GANTI_PASSWORD_MIGRATOR_KUAT'
    REQUIRE SSL;

ALTER USER 'rtb_migrator'@'127.0.0.1' REQUIRE SSL;
ALTER USER 'rtb_migrator'@'localhost' REQUIRE SSL;

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_migrator'@'127.0.0.1';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_migrator'@'localhost';

GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES
    ON `ruang_temu_bukuv2`.*
    TO 'rtb_migrator'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES
    ON `ruang_temu_bukuv2`.*
    TO 'rtb_migrator'@'localhost';

-- ----------------------------------------------------------------------------
-- 2. Akun Runtime Aplikasi (Least Privilege / DML minimum per tabel)
--    - TIDAK memiliki hak DDL (CREATE, DROP, ALTER, INDEX, REFERENCES).
--    - Tabel `activity_logs` HANYA diberi SELECT + INSERT (append-only; tanpa
--      UPDATE atau DELETE sehingga aplikasi tidak bisa memodifikasi jejak audit).
--    - Tabel inti transaksi/master (`users`, `books`, `loans`, `fines`, `payments`)
--      tidak diberi hak DELETE keras (soft-delete/status nonaktif via UPDATE).
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'rtb_app'@'127.0.0.1'
    IDENTIFIED BY 'GANTI_PASSWORD_APP_KUAT'
    REQUIRE SSL;
CREATE USER IF NOT EXISTS 'rtb_app'@'localhost'
    IDENTIFIED BY 'GANTI_PASSWORD_APP_KUAT'
    REQUIRE SSL;

ALTER USER 'rtb_app'@'127.0.0.1' REQUIRE SSL;
ALTER USER 'rtb_app'@'localhost' REQUIRE SSL;

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_app'@'127.0.0.1';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_app'@'localhost';

-- Audit Log: append-only (larang UPDATE dan DELETE)
GRANT SELECT, INSERT ON `ruang_temu_bukuv2`.`activity_logs` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT ON `ruang_temu_bukuv2`.`activity_logs` TO 'rtb_app'@'localhost';

-- Tabel referensi & migrasi: read-only / insert-only
GRANT SELECT ON `ruang_temu_bukuv2`.`migrations` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`migrations` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT ON `ruang_temu_bukuv2`.`roles` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT ON `ruang_temu_bukuv2`.`roles` TO 'rtb_app'@'localhost';

-- Tabel bisnis inti: tanpa DELETE permanen
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`users` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`users` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`books` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`books` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`loans` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`loans` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`fines` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`fines` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`payments` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`payments` TO 'rtb_app'@'localhost';

-- Tabel taksonomi & operasional framework (butuh DELETE untuk manajemen tag/sesi/cache/queue)
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`categories` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`categories` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`tags` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`tags` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`book_tag` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`book_tag` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`sessions` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`sessions` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`password_reset_tokens` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`password_reset_tokens` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`cache` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`cache` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`cache_locks` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`cache_locks` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`jobs` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`jobs` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`job_batches` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`job_batches` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`failed_jobs` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`failed_jobs` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`webauthn_credentials` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`webauthn_credentials` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`two_factor_recovery_codes` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`two_factor_recovery_codes` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`user_invitations` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`user_invitations` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`password_recovery_tokens` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE ON `ruang_temu_bukuv2`.`password_recovery_tokens` TO 'rtb_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`admin_approval_requests` TO 'rtb_app'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON `ruang_temu_bukuv2`.`admin_approval_requests` TO 'rtb_app'@'localhost';

-- ----------------------------------------------------------------------------
-- 3. Akun Auditor Read-Only (Opsional untuk Audit Hak Akses & Investigasi Eksternal)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'rtb_auditor'@'127.0.0.1'
    IDENTIFIED BY 'GANTI_PASSWORD_AUDITOR_KUAT'
    REQUIRE SSL;

ALTER USER 'rtb_auditor'@'127.0.0.1' REQUIRE SSL;

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_auditor'@'127.0.0.1';

GRANT SELECT ON `ruang_temu_bukuv2`.`activity_logs` TO 'rtb_auditor'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`users` TO 'rtb_auditor'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`roles` TO 'rtb_auditor'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`loans` TO 'rtb_auditor'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`fines` TO 'rtb_auditor'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`payments` TO 'rtb_auditor'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`admin_approval_requests` TO 'rtb_auditor'@'127.0.0.1';

-- ----------------------------------------------------------------------------
-- 4. Akun Backup Read-Only (MYSQL_BACKUP / `app:backup`)
--    Segregation of Duties: hanya dapat membaca struktur/data untuk dump,
--    tidak dapat memodifikasi data maupun menghapus tabel.
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'rtb_backup'@'127.0.0.1'
    IDENTIFIED BY 'GANTI_PASSWORD_BACKUP_KUAT'
    REQUIRE SSL;
CREATE USER IF NOT EXISTS 'rtb_backup'@'localhost'
    IDENTIFIED BY 'GANTI_PASSWORD_BACKUP_KUAT'
    REQUIRE SSL;

ALTER USER 'rtb_backup'@'127.0.0.1' REQUIRE SSL;
ALTER USER 'rtb_backup'@'localhost' REQUIRE SSL;

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_backup'@'127.0.0.1';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_backup'@'localhost';

GRANT SELECT, SHOW VIEW, LOCK TABLES, TRIGGER
    ON `ruang_temu_bukuv2`.*
    TO 'rtb_backup'@'127.0.0.1';
GRANT SELECT, SHOW VIEW, LOCK TABLES, TRIGGER
    ON `ruang_temu_bukuv2`.*
    TO 'rtb_backup'@'localhost';

-- ----------------------------------------------------------------------------
-- 5. Akun Archiver Audit Log (`app:audit-archive`)
--    Retensi log terpisah: hanya boleh membaca dan menghapus baris > 90 hari
--    pada `activity_logs` setelah arsip terenkripsi terverifikasi.
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'rtb_archiver'@'127.0.0.1'
    IDENTIFIED BY 'GANTI_PASSWORD_ARCHIVER_KUAT'
    REQUIRE SSL;
CREATE USER IF NOT EXISTS 'rtb_archiver'@'localhost'
    IDENTIFIED BY 'GANTI_PASSWORD_ARCHIVER_KUAT'
    REQUIRE SSL;

ALTER USER 'rtb_archiver'@'127.0.0.1' REQUIRE SSL;
ALTER USER 'rtb_archiver'@'localhost' REQUIRE SSL;

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_archiver'@'127.0.0.1';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_archiver'@'localhost';

GRANT SELECT, DELETE
    ON `ruang_temu_bukuv2`.`activity_logs`
    TO 'rtb_archiver'@'127.0.0.1';
GRANT SELECT, DELETE
    ON `ruang_temu_bukuv2`.`activity_logs`
    TO 'rtb_archiver'@'localhost';
-- Diperlukan khusus untuk pembersihan terjadwal akun Anggota belum terverifikasi (`app:prune-unverified-members` via MEMBER_PRUNER_DB_CONNECTION=mysql_archiver)
GRANT SELECT, DELETE
    ON `ruang_temu_bukuv2`.`users`
    TO 'rtb_archiver'@'127.0.0.1';
GRANT SELECT, DELETE
    ON `ruang_temu_bukuv2`.`users`
    TO 'rtb_archiver'@'localhost';
GRANT SELECT ON `ruang_temu_bukuv2`.`roles` TO 'rtb_archiver'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`roles` TO 'rtb_archiver'@'localhost';
GRANT SELECT ON `ruang_temu_bukuv2`.`loans` TO 'rtb_archiver'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`loans` TO 'rtb_archiver'@'localhost';
GRANT SELECT ON `ruang_temu_bukuv2`.`fines` TO 'rtb_archiver'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`fines` TO 'rtb_archiver'@'localhost';
GRANT SELECT ON `ruang_temu_bukuv2`.`payments` TO 'rtb_archiver'@'127.0.0.1';
GRANT SELECT ON `ruang_temu_bukuv2`.`payments` TO 'rtb_archiver'@'localhost';

-- ----------------------------------------------------------------------------
-- 6. Akun Uji Restore Terisolasi (`app:backup-restore-test`)
--    Hanya memiliki akses penuh ke database uji `ruang_temu_bukuv2_restore_test`,
--    sama sekali tidak memiliki akses ke database produksi `ruang_temu_bukuv2`.
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'rtb_restore_tester'@'127.0.0.1'
    IDENTIFIED BY 'GANTI_PASSWORD_RESTORE_TEST_KUAT'
    REQUIRE SSL;
CREATE USER IF NOT EXISTS 'rtb_restore_tester'@'localhost'
    IDENTIFIED BY 'GANTI_PASSWORD_RESTORE_TEST_KUAT'
    REQUIRE SSL;

ALTER USER 'rtb_restore_tester'@'127.0.0.1' REQUIRE SSL;
ALTER USER 'rtb_restore_tester'@'localhost' REQUIRE SSL;

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_restore_tester'@'127.0.0.1';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'rtb_restore_tester'@'localhost';

GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES
    ON `ruang_temu_bukuv2_restore_test`.*
    TO 'rtb_restore_tester'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES
    ON `ruang_temu_bukuv2_restore_test`.*
    TO 'rtb_restore_tester'@'localhost';

FLUSH PRIVILEGES;

-- Verifikasi grant aktif:
SHOW GRANTS FOR 'rtb_migrator'@'127.0.0.1';
SHOW GRANTS FOR 'rtb_migrator'@'localhost';
SHOW GRANTS FOR 'rtb_app'@'127.0.0.1';
SHOW GRANTS FOR 'rtb_app'@'localhost';
SHOW GRANTS FOR 'rtb_auditor'@'127.0.0.1';
SHOW GRANTS FOR 'rtb_backup'@'127.0.0.1';
SHOW GRANTS FOR 'rtb_backup'@'localhost';
SHOW GRANTS FOR 'rtb_archiver'@'127.0.0.1';
SHOW GRANTS FOR 'rtb_archiver'@'localhost';
SHOW GRANTS FOR 'rtb_restore_tester'@'127.0.0.1';
SHOW GRANTS FOR 'rtb_restore_tester'@'localhost';

-- ============================================================================
-- Fase 3 (Produksi): Aktifkan MariaDB Audit Plugin ke Syslog / SIEM terpisah
-- Jalankan pada konfigurasi server MariaDB (my.ini / my.cnf) di produksi:
--   plugin_load_add = server_audit
--   server_audit_events = CONNECT,QUERY_DDL,QUERY_DCL
--   server_audit_output_type = SYSLOG
--   server_audit_syslog_facility = LOG_LOCAL6
--   server_audit_logging = ON
-- ============================================================================
