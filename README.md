# Ruang Temu Buku v2 — Sistem Informasi Perpustakaan Berbasis Web

Aplikasi pengelolaan operasional perpustakaan fisik berbasis **Laravel 12**, **Blade + Tailwind CSS (Vite)**, dan **MySQL / MariaDB** yang dibangun dengan prinsip **Security by Design**, **Clean Code**, dan integritas transaksi data.

---

## 1. Fitur Utama yang Berjalan

- **Autentikasi & Pengerasan Keamanan:**
  - Registrasi publik khusus Anggota (penetapan role `anggota` dan status `active` secara otoritatif di server) dengan standar kata sandi **NIST SP 800-63B Rev. 4** (15–64 karakter).
  - **CAPTCHA gambar *mixed-case*** berbasis sesi/token per-formulir pada halaman Login dan Register dengan auto-refresh dan rate limit khusus.
  - Login dengan *progressive rate limiting* (maks. 3 percobaan gagal per sesi dengan lockout bertingkat: 1 menit, 5 menit, 15 menit, hingga 1 jam), proteksi *password spraying* per-IP, pesan kegagalan generik anti-enumerasi, *session regeneration*, serta proteksi **anti-*session hijacking*** (`AuthenticateSession`, pengikatan sesi ke *User-Agent*, *absolute session timeout*, `Cache-Control: no-store` pada halaman terautentikasi, dan pelarangan *remember-me* untuk `Admin`/`Petugas`).
  - Logout wajib menggunakan metode `POST` dengan invalidasi session & regenerasi CSRF token.
  - Lupa & Reset Password menggunakan token broker Laravel dengan respons generik.
  - Pencabutan sesi aktif otomatis (*mid-session revocation*) apabila akun dinonaktifkan oleh Admin.
  - **Verifikasi KTM Anggota (Anti-Sybil, Tanpa Pihak Ke-3):** Pendaftar baru berstatus `pending_verification` dengan nomor KTM unik (`HMAC-SHA256`), mengunggah foto KTM ke disk privat yang di-*re-encode* ulang via GD (tanpa EXIF/polyglot), diverifikasi oleh **Petugas**, dan foto KTM otomatis dihapus permanen setelah disetujui/ditolak (serta *auto-prune* harian via `app:prune-unverified-members`).
  - **Undangan Staf & Pemulihan Sandi Out-of-Band (Tanpa SMTP):** Admin menerbitkan tautan undangan sekali pakai (`SHA-256`) + kode aktivasi 8 karakter (`HMAC-SHA256`) + QR code lokal sehingga Admin tidak pernah mengetahui kata sandi staf baru; pemulihan sandi mengikuti *Segregation of Duties* (Petugas → Anggota di loket, Admin → Petugas, CLI *break-glass* `app:admin-reset-access` untuk Admin).
  - **Kontrol Dua Admin (*Four-Eyes / Maker–Checker*):** Otomatis aktif saat Admin aktif $\ge 2$ untuk persetujuan independen atas undangan Admin baru dan reset 2FA sesama Admin.
  - **2FA Biometrik / Passkey (WebAuthn / FIDO2)** dan 8 kode pemulihan (*recovery codes*) sekali pakai: penegakan wajib aktivasi 2FA bagi peran istimewa (`admin` dan `petugas`) via middleware `EnsurePrivilegedTwoFactor` (`WEBAUTHN_ENFORCE_PRIVILEGED`), pengelolaan perangkat/kode pemulihan di halaman Profil, serta reset 2FA darurat oleh Admin di halaman Kelola Pengguna.
  - Header keamanan ketat (`SecurityHeadersMiddleware`): **CSP dengan *per-request nonce* untuk `script-src` dan `style-src` tanpa `'unsafe-inline'`**, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, dan cookie `HttpOnly` / `Secure`.
- **Role-Based Access Control (RBAC) & Anti-IDOR:**
  - Tiga role: `admin`, `petugas`, dan `anggota` (serta pengunjung `guest` untuk Katalog Publik).
  - Pemisahan tugas (*Segregation of Duties*): operasional sirkulasi peminjaman dan pengembalian (`/loans`) khusus **`petugas`**, sedangkan **`admin`** berfokus pada tata kelola sistem, katalog, pengguna (*User Access Review*), backup, audit log, dan pemantauan transaksi *read-only* lewat Dashboard dan Laporan.
  - Otorisasi berlapis menggunakan Middleware (`auth`, `active`, `role`) dan Policy (`UserPolicy`, `CategoryPolicy`, `TagPolicy`, `BookPolicy`, `LoanPolicy`, `FinePolicy`, `ActivityLogPolicy`).
  - Pemeriksaan kepemilikan (*ownership check*) ketat pada setiap transaksi dan denda anggota.
- **Manajemen Katalog & Koleksi:**
  - CRUD Kategori dengan proteksi `RESTRICT` jika masih direferensikan buku, serta manajemen **Tag** (hingga 5 tag per buku).
  - CRUD Buku dengan perhitungan `available_stock = total_stock - borrowed_count` secara otoritatif di server, *soft delete* yang diblokir bila ada transaksi aktif (`pending`/`borrowed`/`return_pending`), dan upload cover aman (allowlist JPG/PNG/WEBP, validasi MIME & dimensi, penamaan UUID acak).
  - Katalog Publik dengan pencarian judul/pengarang, filter kategori/tag, dan filter ketersediaan.
- **Sirkulasi Peminjaman, Pengembalian & Auto-Expire:**
  - Pengajuan 1 buku per request dengan kuota maksimal 3 transaksi aktif (`pending` + `borrowed` + `return_pending`), larangan duplikasi buku aktif yang sama, serta blokir otomatis jika memiliki pinjaman *overdue* atau denda belum lunas.
  - **Auto-Expire Permintaan `Pending`:** Permintaan berstatus `pending` yang melewati batas waktu pengambilan (`LIBRARY_PENDING_EXPIRE_HOURS`, default `24` jam) otomatis ditandai **`expired`** (`Kedaluwarsa`) melalui perintah terjadwal `app:expire-pending-loans` maupun *guard* saat approval, tanpa mengubah stok buku dan langsung membebaskan kuota anggota.
  - Persetujuan (*approval*), penolakan (*rejection* dengan alasan wajib), pembatalan `Pending`, pengajuan pengembalian (`return_pending`), dan konfirmasi pengembalian yang wajib diawali pengajuan anggota (*maker–checker* penuh), dilindungi `DB::transaction()` serta `lockForUpdate()` dengan urutan *row locking* konsisten.
- **Denda Keterlambatan & Pembayaran Full-Online (QRIS via Midtrans Snap):**
  - Perhitungan denda keterlambatan kumulatif (`overdue_days`, `total_amount`, `paid_amount`) berdasarkan tarif `LIBRARY_FINE_PER_DAY`.
  - Pembayaran denda hanya tersedia secara daring melalui **Midtrans Snap (QRIS / `other_qris`)** tanpa opsi pembayaran tunai maupun pembebasan manual, dengan panggilan HTTP di luar DB lock, pembatalan order usang otomatis, sinkronisasi status, dan verifikasi webhook **SHA-512** (`hash_equals`) yang idempoten.
- **Dashboard, Laporan, Audit Log & User Access Review:**
  - Dashboard aktual spesifik untuk Admin, Petugas, dan Anggota dengan Mode Terang & Gelap (otomatis mode terang saat dicetak).
  - Laporan transaksi dengan filter tanggal/status/pencarian, tampilan *print-friendly*, serta **Export CSV** dengan sanitasi anti-*CSV Formula Injection*.
  - Jejak audit (*append-only* `activity_logs`) untuk seluruh aktivitas kritis termasuk percobaan login gagal, auto-expire sistem, dan **User Access Review** (pelacakan `last_login_at`, deteksi akun *dormant* > 90 hari, dan peninjauan akses berkala di halaman Kelola Pengguna).
- **Sistem Backup Terenkripsi, Verifikasi 3 Lapis & Scheduler Admin:**
  - Pembuatan arsip backup penuh (`full`: SQL + cover) atau database (`db`) terenkripsi **AES-256** (termasuk `manifest.json`), penyimpanan temporer privat (`storage/app/private/temp`), dan streaming ekspor SQL via `cursor()`.
  - Verifikasi integritas 3 lapis (checksum SHA-256 arsip, verifikasi tanda tangan HMAC manifest, dan validasi hash tiap file internal) termasuk unggah verifikasi arsip eksternal dan unduh file sidecar `.sha256`.
  - Penjadwalan backup & verifikasi integritas dinamis dari panel Admin (`BackupScheduleService`) dengan tanda tangan integritas konfigurasi serta rotasi retensi otomatis.

---

## 2. Persyaratan Lingkungan

- **PHP:** `>= 8.2` (ekstensi `gd`, `zip`, `pdo_mysql`, `mbstring`, `openssl`)
- **Database:** MySQL 8.0+ / MariaDB 10.6+
- **Composer:** `2.x`
- **Node.js & NPM:** `18+` (untuk build aset Vite / Tailwind CSS)

---

## 3. Panduan Instalasi & Konfigurasi

1. **Pasang dependency & build aset frontend:**
   ```bash
   composer install
   npm install
   npm run build
   ```
2. **Salin konfigurasi environment:**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
3. **Konfigurasi database & layanan di `.env`:**
   Siapkan akun database dengan prinsip *least privilege* menggunakan [least_privilege_mysql.sql](database/sql/least_privilege_mysql.sql) (`rtb_app` untuk DML runtime dengan `activity_logs` append-only tanpa `UPDATE`/`DELETE`, serta `rtb_migrator` khusus saat `php artisan migrate`):
   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=ruang_temu_bukuv2
   DB_USERNAME=rtb_app
   DB_PASSWORD=

   # Midtrans Snap (Sandbox / Production) — dikunci ke QRIS
   MIDTRANS_SERVER_KEY=
   MIDTRANS_CLIENT_KEY=
   MIDTRANS_IS_PRODUCTION=false
   MIDTRANS_ENABLED_PAYMENTS=other_qris

   # Backup Terenkripsi (wajib diisi pada production)
   BACKUP_ARCHIVE_PASSWORD=
   ```
4. **Jalankan migrasi, seeder awal, dan symlink storage:**
   ```bash
   php artisan migrate --seed
   php artisan storage:link
   ```
   > **Catatan Keamanan Seeder:** `DatabaseSeeder` membuat 3 role (`admin`, `petugas`, `anggota`) dan 1 akun Admin awal dengan password acak sekali tampil di terminal (atau membaca dari variabel environment `INITIAL_ADMIN_EMAIL` dan `INITIAL_ADMIN_PASSWORD`). Tidak ada password tetap yang tertanam di kode sumber.

---

## 4. Konfigurasi Kebijakan Perpustakaan & Scheduler

Kebijakan operasional dikelola secara terpusat di [config/library.php](config/library.php):
- `LIBRARY_MAX_ACTIVE_LOANS` (default: `3` transaksi aktif `pending` + `borrowed` + `return_pending`)
- `LIBRARY_LOAN_DURATION_DAYS` (default: `7` hari sejak disetujui)
- `LIBRARY_PENDING_EXPIRE_HOURS` (default: `24` jam batas pengambilan sebelum `pending` otomatis menjadi `expired`)
- `LIBRARY_FINE_PER_DAY` (default: `1000` Rupiah/hari keterlambatan)
- `LIBRARY_DORMANT_DAYS` (default: `90` hari tidak login sebelum akun ditandai *dormant*)
- `MIDTRANS_ENABLED_PAYMENTS` (default: `other_qris` untuk mengunci kanal pembayaran QRIS)
- `CAPTCHA_ENABLED` (default: `true`)
- `WEBAUTHN_RP_NAME`, `WEBAUTHN_RP_ID` (opsional; otomatis mengambil host dari `APP_URL` jika kosong), dan `WEBAUTHN_ENFORCE_PRIVILEGED` (default: `true`)
- `MEMBER_KTM_MAX_UPLOAD_ATTEMPTS` (default: `3`), `MEMBER_UNVERIFIED_PRUNE_DAYS` (default: `7`), `MEMBER_IDENTITY_HMAC_KEY`
- `USER_INVITATION_TTL_HOURS` (default: `48`), `USER_INVITATION_MAX_ATTEMPTS` (default: `5`)
- `ADMIN_FOUR_EYES_ENABLED` (default: `true`), `ADMIN_FOUR_EYES_TTL_HOURS` (default: `24`)
- `PASSWORD_RECOVERY_TTL_MINUTES` (default: `15`), `PASSWORD_RECOVERY_MAX_ATTEMPTS` (default: `5`)
- `BACKUP_RPO_HOURS`, `BACKUP_RTO_HOURS`, `BACKUP_RETENTION_DAYS`, `BACKUP_MAX_FILES`, `BACKUP_ARCHIVE_PASSWORD`

### Menjalankan Tugas Terjadwal (Scheduler)
Agar jadwal **Auto-Expire peminjaman `pending`** (tiap 15 menit) dan **Backup & Verifikasi Integritas otomatis** berjalan sesuai jadwal di [routes/console.php](routes/console.php), aktifkan Laravel Scheduler:
- **Pengembangan lokal:**
  ```bash
  php artisan schedule:work
  ```
- **Produksi (Cron / Task Scheduler per menit):**
  ```bash
  php artisan schedule:run
  ```
- **Eksekusi manual via CLI:**
  ```bash
  php artisan app:expire-pending-loans
  php artisan app:prune-unverified-members
  php artisan app:admin-invite "Nama Staf" email@contoh.local --role=admin
  php artisan app:admin-reset-access admin@contoh.local --reset-2fa
  php artisan app:backup --type=full --prune
  php artisan app:backup-verify
  ```

---

## 5. Pengujian Otomatis & Standar Kode

- **Menjalankan seluruh test suite (Unit, Feature, Authorization, IDOR, Concurrency, Midtrans, CAPTCHA, Backup, Security Regression):**
  ```bash
  php artisan test
  ```
- **Memeriksa standar gaya kode PSR-12 / Laravel Pint:**
  ```bash
  php vendor/bin/pint --test
  ```
- **CI/CD GitHub Actions:**
  - [ci.yml](.github/workflows/ci.yml) menjalankan `composer audit`, `pint --test`, `npm run build`, seluruh `php artisan test`, serta pengujian migrasi dan integrasi pada **MySQL 8.0** di setiap *push* / *pull request* ke `main`.
  - [cd.yml](.github/workflows/cd.yml) memverifikasi gerbang kualitas rilis pada tag `v*` atau eksekusi manual (`workflow_dispatch`) dan mengemas arsip produksi (`--no-dev`) beserta checksum `.sha256`.

---

## 6. Panduan Backup & Restore Database

Selain panel **Backup & Pemulihan** di menu Admin dan CLI `php artisan app:backup`, backup/restore manual MySQL dapat dilakukan melalui:

- **Backup Database:**
  ```bash
  mysqldump -u <username> -p --single-transaction --routines --triggers ruang_temu_bukuv2 > backup_ruang_temu_buku_$(date +%F).sql
  ```
- **Restore Database:**
  ```bash
  mysql -u <username> -p ruang_temu_bukuv2 < backup_ruang_temu_buku_YYYY-MM-DD.sql
  ```
  > Jangan pernah melakukan commit file dump database, arsip backup, atau `.env` yang berisi kredensial/data pengguna ke dalam repositori Git.
