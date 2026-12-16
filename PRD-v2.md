# PRODUCT REQUIREMENTS DOCUMENT (PRD)
# Ruang Temu Buku — Sistem Informasi Perpustakaan Berbasis Web

| Informasi | Nilai |
|---|---|
| Versi | 2.1 |
| Status | Baseline kebutuhan MVP + Pengerasan Autentikasi & Email |
| Tanggal | 26 November 2026 |
| Backend | Laravel |
| Database | MySQL / MariaDB |
| UI | Blade + satu framework CSS (Tailwind CSS atau Bootstrap) |
| Target | Perpustakaan fisik + demo & simulasi attack-defense (Wi-Fi lokal / Cloudflare Tunnel) |

> Dokumen ini menjadi sumber kebenaran kebutuhan produk. Perubahan fitur atau aturan bisnis harus memperbarui PRD dan disepakati sebelum implementasi.

---

## 1. Ringkasan Produk

Ruang Temu Buku adalah aplikasi perpustakaan berbasis web untuk mengelola katalog, anggota, permintaan peminjaman, persetujuan petugas, pengembalian, dashboard, laporan, dan audit aktivitas.

Sistem memiliki tiga role: Admin, Petugas, dan Anggota. Guest dapat melihat katalog, tetapi harus login sebagai Anggota untuk meminjam.

MVP berfokus pada perpustakaan fisik disertai pengajuan pengembalian (`return_pending`), auto-expire permintaan `pending` (`expired`), perhitungan denda keterlambatan kumulatif (`fines`), pembayaran denda full-online QRIS melalui Midtrans Snap (`payments`) tanpa pelunasan tunai maupun pembebasan manual, serta pengerasan autentikasi dan alur email (Catatan: implementasi fitur email bergantung pada ketersediaan penyedia SMTP pihak ketiga).

## 2. Tujuan Produk

1. Memudahkan pengunjung menemukan koleksi buku.
2. Memudahkan anggota mengajukan dan memantau peminjaman.
3. Memudahkan petugas memproses peminjaman dan pengembalian.
4. Memudahkan admin mengelola katalog, kategori, pengguna, dan laporan.
5. Menjaga konsistensi stok dan status transaksi.
6. Melindungi akun, data anggota, dan transaksi.
7. Menyediakan jejak audit aktivitas penting.

## 3. Pengguna dan Hak Akses

### 3.1 Guest
Boleh:
- Melihat katalog dan detail buku.
- Mencari berdasarkan judul/pengarang.
- Memfilter kategori dan ketersediaan.
- Membuka login/register saat memilih Ajukan Pinjam.
- Mengakses halaman konfirmasi verifikasi email dua tahap (`GET`/`POST`) serta aksi pembatalan akun yang belum terverifikasi ("Saya tidak mendaftar").
- Mengakses halaman penerimaan undangan akun (`GET`/`POST`) untuk menetapkan password awal.
- Mengajukan lupa password dan memverifikasi OTP 6 digit serta menetapkan password baru.
- Mengakses halaman konfirmasi pembatalan permintaan perubahan email dari tautan alamat email lama (`GET`/`POST`).

Tidak boleh:
- Mengajukan peminjaman.
- Melihat dashboard, profil, atau transaksi.
- Mengakses endpoint internal.

### 3.2 Admin
Boleh:
- Melihat dashboard Admin.
- CRUD buku dan kategori.
- Melihat/mengelola akun pengguna.
- Mengundang akun baru (Admin/Petugas/Anggota) melalui alur undangan tanpa menetapkan password awal, termasuk mengirim ulang undangan dan membatalkan undangan berstatus `invited`.
- Mengaktifkan/menonaktifkan akun (Admin tidak dapat menonaktifkan atau mengubah role akunnya sendiri yang sedang login untuk mencegah self-lockout).
- Melihat seluruh transaksi.
- Menyetujui/menolak request dan mengonfirmasi pengembalian.
- Melihat laporan dan audit log.

Admin tidak boleh mengubah atau menghapus histori transaksi sehingga merusak jejak audit.

### 3.3 Petugas
Boleh:
- Melihat dashboard Petugas.
- Melihat request Pending.
- Menyetujui atau menolak request.
- Memberikan alasan penolakan.
- Mengonfirmasi pengembalian.
- Mencari anggota dan transaksi.

Petugas tidak boleh mengelola role Admin, akun Admin, konfigurasi sistem, atau katalog kecuali kewenangan tersebut ditambahkan secara eksplisit.

### 3.4 Anggota
Boleh:
- Register, login, logout.
- Melihat/mengubah profil yang diizinkan (termasuk mengajukan perubahan email tertunda).
- Melihat katalog dan detail buku.
- Mengajukan peminjaman satu buku per request.
- Membatalkan request miliknya yang masih Pending.
- Melihat buku yang sedang dipinjam, tanggal jatuh tempo, overdue, dan riwayat miliknya sendiri.

Akun yang belum memverifikasi email tetap dapat login, namun hanya diizinkan mengakses halaman notice verifikasi email, kirim ulang tautan verifikasi, halaman profil (untuk memperbaiki email), dan logout. Seluruh fitur bisnis (dashboard, peminjaman, pembayaran denda, petugas, dan admin) dilindungi middleware `verified`.

Semua pemeriksaan kepemilikan transaksi wajib dilakukan di server.

## 4. Ruang Lingkup MVP

### 4.1 Autentikasi dan akun

#### 4.1.1 Ketentuan Umum & Password
- Register publik, login, logout, verifikasi email dua tahap, undangan akun, lupa/reset password via OTP, dan perubahan email tertunda mengikuti mekanisme keamanan Laravel yang diperkeras.
- Ketentuan panjang password (registrasi, penerimaan undangan, ubah password profil, reset password, dan konfirmasi perubahan email) wajib minimal 15 karakter dan maksimal 64 karakter sesuai standar NIST Special Publication 800-63B Revision 4.
- Password menggunakan Laravel Hash (Argon2id atau Bcrypt yang kompatibel dan dikalibrasi dengan cryptographic random salt unik per pengguna).
- Email unik di level database (`users.email` unique index), validasi server-side, rate limiting bertingkat pada login (maksimal 3 percobaan gagal per sesi dengan durasi lockout bertingkat: Tier 1 selama 1 menit, Tier 2 selama 5 menit, Tier 3 selama 15 menit, dan Tier 4+ selama 1 jam), serta pesan login gagal generik.
- Session diregenerasi setelah login dan diinvalidasi saat logout.
- Status akun terdiri dari `active`, `inactive`, atau `invited`. Akun `inactive` dan `invited` ditolak saat login dengan pesan generik.
- Admin/Petugas tidak dapat dibuat melalui register publik.

#### 4.1.2 Registrasi Publik & Anti-Enumerasi
- Register publik selalu menetapkan role `anggota`, status `active`, dan `email_verified_at = NULL` di sisi server; role/status tidak pernah diterima dari browser.
- Perketat seluruh endpoint publik (`POST /register`, `POST /email/verification-notification`, dan `POST /forgot-password`) dengan respons generik, pengiriman email asinkron melalui queue, dan rate limit berbasis hash email yang berlaku identik bagi email terdaftar maupun tidak terdaftar.
- Pada registrasi publik, email duplikat tetap ditolak di server tanpa membuat akun baru dan tetap dilindungi unique index database untuk mencegah race condition; tangkap `UniqueConstraintViolationException` di controller agar tetap mengembalikan respons redirect dan pesan generik yang sama.
- Jika email yang didaftarkan ternyata sudah terdaftar, kirimkan notifikasi percobaan pendaftaran ke alamat email lama secara diam-diam dengan cooldown per email (berlaku seragam baik untuk email terdaftar maupun tidak terdaftar).
- Jalankan komputasi `Hash::make()` sebelum pemeriksaan keberadaan email agar waktu respons untuk email baru dan email yang sudah terdaftar tetap setara (mitigasi timing attack).
- Di halaman Profil yang hanya dapat diakses setelah login, pesan validasi `"Alamat email sudah digunakan oleh akun lain."` tetap dipertahankan karena membantu pengguna yang terautentikasi memperbaiki input tanpa membuka permukaan enumerasi publik.

#### 4.1.3 Verifikasi Email Dua Tahap (A2 + "Saya Tidak Mendaftar")
- Menggunakan tautan bertanda tangan (`signed:relative`, masa berlaku 60 menit) yang dikirim melalui queue.
- Alur verifikasi wajib benar-benar dua tahap (tahan terhadap link scanner dan lintas perangkat):
  - `GET /email/verify/{id}/{hash}` hanya menampilkan halaman konfirmasi berisi nama akun dan waktu pendaftaran (tanpa mengubah data apa pun), dengan header `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, dan tanpa resource eksternal.
  - `POST /email/verify/{id}/{hash}` memvalidasi ulang tautan bertanda tangan (`signed:relative`), masa berlaku, kecocokan hash email (`sha1`), token CSRF, dan status `active`, lalu menandai `email_verified_at = now()` secara idempoten, mencatat audit log, dan mengarahkan ke halaman login tanpa auto-login.
- Halaman konfirmasi menyediakan tombol aksi terpisah `POST /email/verify/{id}/{hash}/cancel` (**"Saya tidak mendaftar"**) yang juga bertanda tangan dan dilindungi CSRF untuk membatalkan/menghapus akun yang **belum terverifikasi** (`email_verified_at IS NULL` dan `status = active`), bukan efek samping saat membuka tautan GET. Aksi ini wajib ditolak jika akun sudah terverifikasi atau berstatus `invited`.
- Pengguna lama (sebelum fitur verifikasi email diterapkan) di-backfill dengan `email_verified_at = now()` lewat migration; akun admin awal dari seeder dibuat berstatus `active` dan terverifikasi.
- Middleware `verified` mengunci seluruh route bisnis (`dashboard`, `my-loans`, `fines`, `loans`, `admin/*`); akun belum terverifikasi hanya dapat mengakses halaman notice verifikasi, kirim ulang verifikasi, profil, dan logout.

#### 4.1.4 Undangan Akun oleh Admin (2C + Kode Aktivasi Out-of-Band)
- Admin tidak menetapkan atau mengetahui password awal pengguna yang diundang; formulir Admin meminta input email dua kali (`email_confirmation`) untuk mencegah kesalahan ketik.
- Akun yang diundang dibuat dengan status `invited`, `email_verified_at = NULL`, dan kolom password diisi hash acak yang tidak dapat dipakai login (`Hash::make(Str::random(64))`).
- Token undangan acak 64-byte disimpan sebagai hash SHA-256 pada tabel `user_invitations`, berlaku 48 jam, dan sekali pakai.
- **Kode aktivasi di luar email (out-of-band):** kode 8 karakter alfanumerik dari CSPRNG disimpan sebagai HMAC-SHA256 (`APP_KEY`) dan ditampilkan satu kali kepada Admin setelah pembuatan/kirim ulang undangan (tidak pernah dikirim lewat email dan tidak dicatat ke log). Kode ini **wajib** untuk role `admin`, **opsional** (checkbox) untuk role `petugas`, dan tidak dipakai untuk `anggota`. Maksimal 5 kali salah input kode sebelum undangan hangus.
- Penerimaan undangan berjalan dua tahap (`GET /invitation/{token}` menampilkan form pembuatan password + field kode aktivasi bila diwajibkan dengan header `no-store`/`no-referrer`; `POST /invitation/{token}` memvalidasi ulang token, kedaluwarsa, dan kode aktivasi), lalu dalam satu transaksi DB menyimpan password baru, menandai `email_verified_at = now()`, mengubah status menjadi `active`, menghapus token undangan, mencatat audit log, dan mengirim notifikasi penerimaan undangan ke Admin pengundang. Pengguna diarahkan ke login tanpa auto-login.
- Admin dapat mengirim ulang undangan (mengganti token & kode aktivasi lama serta mereset penghitung percobaan) atau membatalkan undangan untuk akun yang masih berstatus `invited`.

#### 4.1.5 Lupa Password dengan OTP 6 Digit (3A)
- Alur terdiri dari 3 langkah: input email → verifikasi kode OTP 6 digit → simpan password baru.
- OTP berupa 6 digit numerik yang dihasilkan CSPRNG (`random_int(0, 999999)`), disimpan sebagai hash `HMAC-SHA256` dengan menyertakan `purpose`, `user_id`, dan kode (`hash_hmac('sha256', "{$purpose}|{$userId}|{$code}", config('app.key'))`), serta dibandingkan menggunakan `hash_equals()` di dalam `DB::transaction()` + `lockForUpdate()`.
- Batasan OTP: masa berlaku 10 menit, sekali pakai, maksimal 5 kali salah per OTP (setelah ke-5 OTP dihapus), cooldown kirim ulang 60 detik, serta batas kirim maksimal 5 kali/jam dan 10 kali/hari per email di `RateLimiter` berbasis hash email (berlaku identik untuk email terdaftar dan tidak terdaftar).
- Tujuan OTP dipisahkan melalui enum `OtpPurpose` (`password_reset`) agar kode tidak dapat dipakai lintas fitur.
- Respons `POST /forgot-password`, `POST /forgot-password/resend`, dan `POST /forgot-password/verify` selalu generik sehingga tidak membocorkan apakah email terdaftar, `inactive`, `invited`, atau sedang cooldown; respons `429` hanya diberlakukan pada throttle per IP.
- Setelah OTP terverifikasi: OTP langsung dihapus, session diregenerasi (`session()->regenerate()`), lalu token reset broker Laravel (`passwords.users.expire = 15` menit) dibuat dan disimpan di **session** (tidak pernah di URL atau query string).
- Saat password baru disimpan: seluruh session aktif pengguna dihapus, `remember_token` dirotasi, data session reset dibersihkan, dan jika `email_verified_at IS NULL` serta snapshot `sent_to_email` cocok dengan `users.email` saat ini maka email akun otomatis ditandai terverifikasi (`markEmailAsVerified()`). Aktivitas dicatat di audit log dan notifikasi keamanan dikirim.
- OTP reset yang masih aktif otomatis dibatalkan apabila password diubah dari profil, perubahan email dikonfirmasi, akun menjadi `inactive`, atau berstatus `invited`.

#### 4.1.6 Perubahan Email Tertunda & Notifikasi Keamanan (5A)
- Perubahan alamat email di Profil mewajibkan `current_password`. Alamat email akun (`users.email`) **tidak langsung berubah** saat pengajuan; permintaan disimpan pada `email_change_requests` (berlaku 60 menit) dengan dua token acak independen (`confirm_token_hash` dan `cancel_token_hash` SHA-256). Permintaan baru menimpa permintaan tertunda sebelumnya.
- Tautan konfirmasi dikirim ke alamat email baru; apabila alamat email lama sudah terverifikasi, notifikasi pemberitahuan (dengan alamat baru disamarkan, mis. `b***@gmail.com`) beserta tautan **"Batalkan permintaan"** dikirim ke alamat lama.
- **Konfirmasi alamat baru:** mensyaratkan pengguna login sebagai pemilik permintaan (`auth`, `active`), validasi ulang `signed:relative`, serta **autentikasi ulang (`current_password`) pada `POST` final** dengan throttle ketat (`5/menit` per user+IP). Di dalam `DB::transaction()` dengan `lockForUpdate()` pada baris permintaan pending, sistem memastikan permintaan masih pending, terikat ke pengguna yang sedang login, token belum dipakai dan belum kedaluwarsa, memeriksa ulang keunikan email (serta menangkap `UniqueConstraintViolationException`), lalu secara atomik memperbarui `users.email`, menandai `email_verified_at = now()`, merotasi `remember_token`, menghapus permintaan pending, menghapus OTP dan token reset password lama, mengakhiri seluruh session lain milik pengguna, mencatat audit log, dan mengirim notifikasi keamanan ke alamat lama.
- **Pembatalan dari email lama:** wajib dua tahap (aman dibuka dari kotak masuk lama tanpa login): `GET /email/change/cancel/{token}` hanya menampilkan halaman konfirmasi (`Cache-Control: no-store`, `Referrer-Policy: no-referrer`); `POST /email/change/cancel/{token}` memvalidasi ulang `signed:relative` dan `cancel_token_hash` yang kedaluwarsa & sekali pakai dengan `lockForUpdate()`, lalu menghapus permintaan yang masih pending dan mencatat audit log tanpa mengubah email atau status akun. Jika permintaan sudah tidak ada/kedaluwarsa, tampilkan pesan netral.
- **Notifikasi keamanan (`SecurityAlertNotification`, `ShouldQueue`):** dikirim ke email akun (atau alamat lama untuk kasus perubahan email) saat: (1) reset password via OTP berhasil, (2) ubah password di profil berhasil, (3) permintaan perubahan email diajukan (jika alamat lama terverifikasi), dan (4) perubahan email selesai dikonfirmasi. Email hanya memuat jenis perubahan, waktu (WIB), IP yang disamarkan, ringkasan perangkat/browser, dan arahan menghubungi admin — tidak pernah memuat password, OTP, atau token.

### 4.2 Manajemen buku dan kategori
Admin dapat CRUD buku dan kategori, mengunggah/mengganti cover, dan melihat total stok, stok tersedia, serta jumlah buku yang sedang dipinjam.

Informasi buku: judul, pengarang, penerbit opsional, ISBN opsional, tahun terbit opsional, kategori, total stok, stok tersedia, cover opsional, deskripsi opsional.

Katalog publik memiliki pencarian judul/pengarang, filter kategori/ketersediaan, detail buku, dan stok tersedia. Buku soft-deleted tidak muncul dan tidak dapat dipinjam.

### 4.3 Aturan peminjaman
- Satu request hanya untuk satu buku.
- Maksimal tiga transaksi aktif per anggota.
- Transaksi aktif adalah `pending` + `borrowed` + `return_pending`.
- Anggota tidak boleh memiliki transaksi aktif untuk judul/buku yang sama.
- Anggota yang memiliki pinjaman overdue tidak boleh membuat request baru.
- Saat mengajukan request, buku wajib tidak soft-deleted dan memiliki `available_stock > 0`.
- Request Pending tidak mengurangi stok.
- Anggota dapat membatalkan request yang masih Pending.
- Petugas/Admin berwenang dapat menyetujui atau menolak.
- Saat disetujui, status langsung menjadi `borrowed`.
- Durasi peminjaman tujuh hari sejak approval.
- Stok tersedia berkurang satu saat approval berhasil.

### 4.4 Approval
Saat menyetujui request, sistem wajib:
1. Memeriksa otorisasi aktor.
2. Mengunci baris transaksi dan buku dengan urutan locking konsisten.
3. Memastikan request masih `pending`.
4. Memastikan akun anggota masih `active`.
5. Menghitung ulang kuota aktif dan memastikan belum mencapai tiga.
6. Memastikan tidak ada transaksi aktif untuk buku yang sama.
7. Memastikan anggota tidak memiliki overdue.
8. Memastikan buku tidak soft-deleted dan stok tersedia lebih dari nol.
9. Mengurangi `available_stock` satu.
10. Mengisi `approved_by`, `borrowed_at`, dan `due_at`.
11. Mengubah status menjadi `borrowed`.
12. Mencatat audit log.

Semua perubahan harus atomik dalam database transaction. Jika satu pemeriksaan gagal, tidak boleh ada perubahan parsial.

**Makna Borrowed:** buku dianggap sudah diserahkan kepada anggota saat Petugas/Admin menyetujui request. Approval hanya dilakukan ketika buku benar-benar diserahkan. Tidak ada status Approved terpisah.

### 4.5 Penolakan dan pembatalan
- Reject hanya boleh dilakukan pada status `pending`.
- Alasan penolakan wajib dicatat.
- Anggota hanya dapat membatalkan request miliknya yang masih `pending`.
- Status lain tidak dapat dibatalkan.
- Perubahan status mencatat aktor dan waktu.

### 4.6 Pengembalian
- Anggota dapat mengajukan pengembalian buku (`borrowed` → `return_pending`) dan menyerahkan fisik buku ke meja layanan.
- Hanya Petugas/Admin berwenang yang dapat mengonfirmasi pengembalian (baik dari status `return_pending` maupun langsung dari `borrowed`).
- Sistem mengisi `returned_at` dan `returned_confirmed_by`.
- Status menjadi `returned`.
- Stok bertambah satu tepat satu kali.
- Proses memakai database transaction dan locking, didahului sinkronisasi pembayaran Midtrans yang masih `pending` di luar lock DB.
- Request pengembalian berulang tidak boleh menambah stok berulang kali.
- Anggota tidak harus login/aktif agar Petugas dapat memproses pengembalian.

### 4.7 Overdue & Denda Keterlambatan (Midtrans Snap)
Overdue bukan status yang disimpan di kolom `loans.status`. Transaksi dianggap overdue jika:
- `status IN (borrowed, return_pending)`;
- `returned_at IS NULL`; dan
- `due_at < waktu sekarang`.

Sistem menghitung hari keterlambatan (`ceil(selisih_jam / 24)`) dikalikan tarif `config('library.fine_per_day')` (default Rp 1.000/hari). Anggota yang memiliki pinjaman overdue atau denda belum lunas (`unpaid` / `pending_payment`) tidak dapat mengajukan atau disetujui untuk peminjaman baru.

Tagihan denda (`fines`) menyimpan `overdue_days` dan `total_amount` secara **kumulatif**, serta `paid_amount` untuk melacak pembayaran bertahap sehingga histori total denda tetap akurat. Pembayaran diproses melalui Midtrans Snap (panggilan HTTP berada di luar `DB::transaction()` dengan urutan lock kanonik `Fine -> Payment`, pembatalan order usang ke API Midtrans, serta verifikasi signature `SHA-512` pada webhook), dengan kanal pembayaran terkunci ke QRIS (`other_qris`) secara full-online tanpa opsi pelunasan tunai maupun pembebasan manual.

### 4.8 Dashboard
**Admin:** jumlah buku, total/stok tersedia, anggota aktif, request Pending, transaksi Borrowed, transaksi Overdue, aktivitas terbaru.

**Petugas:** request Pending, pengembalian yang perlu dikonfirmasi, transaksi Borrowed/Overdue, aktivitas operasional terbaru.

**Anggota:** jumlah Pending, Borrowed, Overdue, daftar buku aktif, tanggal pinjam/jatuh tempo, sisa waktu atau hari terlambat, riwayat terbaru.

Semua dashboard menggunakan data aktual. Anggota hanya melihat data miliknya sendiri.

### 4.9 Laporan
Admin dapat melihat tabel laporan dengan:
- Filter rentang tanggal.
- Filter status.
- Pencarian anggota/judul buku.
- Pagination.
- Print-friendly view.
- Export CSV.

CSV harus menangani CSV Formula Injection, khususnya nilai yang diawali `=`, `+`, `-`, atau `@`. Laporan tidak boleh memuat password/hash/token atau data sensitif yang tidak diperlukan.

### 4.10 Audit log
Catat aktivitas penting:
- Perubahan buku/kategori.
- Perubahan status akun.
- Pembuatan, pengiriman ulang, pembatalan, dan penerimaan undangan akun Admin/Petugas/Anggota.
- Verifikasi email serta pembatalan akun yang belum terverifikasi.
- Permintaan OTP lupa password, verifikasi OTP, dan reset password.
- Pengajuan, konfirmasi, dan pembatalan permintaan perubahan email serta perubahan password profil.
- Pengajuan request.
- Approval/rejection.
- Pembatalan request dan auto-expire permintaan `pending` (`loan.expired`).
- Konfirmasi pengembalian.

Data minimal: aktor, action, jenis/ID objek, metadata terbatas, IP jika tersedia, user-agent terbatas, timestamp. Audit log hanya dapat dibaca role berwenang dan tidak dapat diubah pengguna biasa. Jangan mencatat password, kode aktivasi out-of-band, OTP, token undangan, token perubahan email, reset token, session ID, atau rahasia.

## 5. Aturan Bisnis dan Edge Cases

### 5.1 Kuota
Simpan konfigurasi terpusat:

```php
// config/library.php
return [
    'max_active_loans' => 3,
    'loan_duration_days' => 7,
    'pending_expire_hours' => 24,
];
```

`active_loans = count(status IN pending, borrowed)`

Jika sudah tiga, request baru ditolak. Pemeriksaan dilakukan backend dan dilindungi dari request bersamaan. Kunci baris user saat proses membuat request, lalu hitung ulang kuota di dalam transaction.

### 5.2 Buku yang sama
Anggota tidak boleh memiliki transaksi `pending` atau `borrowed` untuk `book_id` yang sama. Periksa di backend dalam transaction; jangan hanya mengandalkan frontend.

### 5.3 Blokir overdue
Sebelum membuat request, periksa transaksi `borrowed` dengan `due_at < now()` dan `returned_at IS NULL`. Jika ada, request ditolak dengan pesan yang jelas.

### 5.4 Pending yang lama
- Pending dihitung dalam kuota.
- Pending tidak mengurangi stok.
- Anggota dapat membatalkan Pending miliknya.
- Approval selalu memeriksa ulang stok, status akun, kuota, overdue, dan status buku.
- Permintaan `pending` yang melewati batas waktu `pending_expire_hours` (default 24 jam) sejak `requested_at` otomatis berubah menjadi status `expired` (`expired_at` tercatat) oleh scheduler (`app:expire-pending-loans`) maupun *guard* saat approval, tanpa mengubah stok buku dan langsung membebaskan kuota anggota.

### 5.5 Perubahan stok
`borrowed_count` dihitung dari transaksi `borrowed` yang belum dikembalikan.

Rumus:
`available_stock = total_stock - borrowed_count`

- `total_stock` baru tidak boleh lebih kecil dari `borrowed_count`.
- `available_stock` dihitung ulang server.
- Admin tidak dapat mengirim `available_stock` sebagai nilai otoritatif.
- Perubahan memakai database transaction dan locking.
- Stok tidak boleh negatif.

### 5.6 Penghapusan kategori
Kategori tidak dapat dihapus jika masih direferensikan buku. Gunakan foreign key `RESTRICT`/`restrictOnDelete()`. Admin harus memindahkan buku ke kategori lain terlebih dahulu.

### 5.7 Penghapusan buku
- Buku menggunakan soft delete.
- Buku tidak dapat di-soft-delete jika memiliki transaksi `pending` atau `borrowed`.
- Histori transaksi tetap disimpan.
- Buku soft-deleted tidak muncul di katalog dan tidak dapat menerima request baru.
- Penghapusan permanen bukan bagian UI MVP.

### 5.8 Akun dinonaktifkan saat masih meminjam
Jika akun Anggota menjadi `inactive`:
- Tidak dapat login.
- Request terproteksi berikutnya memeriksa status akun.
- Session aktif harus diakhiri dan akses ditolak.
- Histori transaksi tidak dihapus.
- Petugas tetap dapat melihat dan memproses pengembalian.
- Penonaktifan tidak mengubah/menghapus transaksi aktif.

### 5.9 Concurrency dan idempotensi
Pembuatan request, pemeriksaan kuota, approval, perubahan stok, dan pengembalian wajib dilindungi dari request bersamaan.

Gunakan `DB::transaction()` dan `lockForUpdate()` pada baris relevan. Tentukan urutan locking konsisten, periksa ulang status setelah lock, rollback seluruh perubahan jika gagal, dan gunakan retry deadlock yang aman bila diperlukan.

Pengembalian hanya dapat mengubah `borrowed` menjadi `returned` satu kali.

## 6. Status dan Transisi Transaksi

Status yang disimpan:
- `pending`
- `borrowed`
- `return_pending`
- `returned`
- `rejected`
- `cancelled`
- `expired`

`overdue` adalah kondisi turunan, bukan status tersimpan.

| Status awal | Aksi | Status akhir | Aktor |
|---|---|---|---|
| — | Ajukan | pending | Anggota |
| pending | Approve/serah buku | borrowed | Petugas/Admin |
| pending | Reject | rejected | Petugas/Admin |
| pending | Cancel | cancelled | Anggota pemilik |
| pending | Auto-expire (lewat batas ambil) | expired | Sistem (scheduler / guard approval) |
| borrowed | Ajukan kembali | return_pending | Anggota pemilik |
| borrowed / return_pending | Konfirmasi kembali | returned | Petugas/Admin |

Transisi lain harus ditolak. Status akhir tidak boleh diterima bebas dari input browser.

## 7. Arsitektur UI dan Navigasi

### 7.1 Layout
- Sidebar desktop; menjadi drawer pada layar kecil.
- Topbar berisi nama aplikasi, breadcrumb/judul, tombol toggle Mode Gelap/Terang (Dark/Light Mode), dan menu akun.
- Area konten memakai card, tabel, form, badge, dan modal konsisten.
- Mendukung Mode Terang (Light) dan Mode Gelap (Dark) dengan kontras aksesibel serta otomatis kembali ke mode terang saat mencetak (print view).
- Responsif desktop/tablet/ponsel.
- Sediakan empty, loading, validation, success, dan error state.
- Gunakan komponen Blade bersama.
- Seluruh kolom input password (Login, Register, Ubah Password Profil, Reset Password, dan Tambah Akun Admin) dilengkapi fitur toggle opsi mata (Show/Hide Password) untuk kenyamanan dan akurasi pengguna saat menginput passphrase.
- Pilih satu CSS framework: Tailwind atau Bootstrap.

### 7.2 Navigasi
**Guest:** Katalog Buku, Login, Register.

**Admin:** Dashboard, Manajemen Buku, Kategori, Pengguna, Peminjaman, Pengembalian, Laporan, Audit Log, Profil, Logout.

**Petugas:** Dashboard, Permintaan Peminjaman, Pengembalian, Pencarian Anggota/Transaksi, Profil, Logout.

**Anggota:** Dashboard, Katalog Buku, Buku Saya, Riwayat Peminjaman, Profil, Logout.

Dashboard anggota menampilkan ringkasan Pending/Borrowed/Overdue dan daftar buku aktif dengan cover, judul, pengarang, tanggal pinjam, jatuh tempo, serta detail transaksi. Hanya data anggota yang login yang boleh tampil.

## 8. Rancangan Database MVP

### 8.1 `roles`
- `id` BIGINT PK
- `name` VARCHAR unik (`admin`, `petugas`, `anggota`)
- timestamps

### 8.2 `users`
- `id` BIGINT PK
- `role_id` BIGINT FK roles
- `name` VARCHAR(150)
- `email` VARCHAR(150) unik
- `email_verified_at` TIMESTAMP nullable
- `password` VARCHAR(255) hash
- `status` (`active`, `inactive`, `invited`)
- `remember_token` sesuai Laravel
- timestamps

Gunakan struktur reset password bawaan Laravel (`password_reset_tokens`) sesuai versi yang dipilih sebagai broker token setelah verifikasi OTP berhasil.

### 8.3 `categories`
- `id` BIGINT PK
- `name` VARCHAR(100) unik
- timestamps

### 8.4 `books`
- `id` BIGINT PK
- `category_id` BIGINT FK categories, restrict delete
- `title` VARCHAR(255)
- `author` VARCHAR(150)
- `publisher` VARCHAR(150) nullable
- `isbn` VARCHAR(30) nullable, unik jika diisi
- `publication_year` YEAR/SMALLINT nullable
- `total_stock` INT UNSIGNED
- `available_stock` INT UNSIGNED
- `cover_path` VARCHAR(255) nullable
- `description` TEXT nullable
- `deleted_at` nullable (soft delete)
- timestamps

`available_stock` hanya dikelola server.

### 8.5 `loans`
Satu request hanya memiliki satu buku:
- `id` BIGINT PK
- `member_id` BIGINT FK users
- `book_id` BIGINT FK books
- `approved_by` BIGINT nullable FK users
- `rejected_by` BIGINT nullable FK users
- `returned_confirmed_by` BIGINT nullable FK users
- `requested_at` DATETIME
- `borrowed_at` DATETIME nullable
- `due_at` DATETIME nullable
- `returned_at` DATETIME nullable
- `rejected_at` DATETIME nullable
- `cancelled_at` DATETIME nullable
- `expired_at` DATETIME nullable
- `status`
- `rejection_reason` TEXT nullable
- timestamps

Index yang dipertimbangkan: `(member_id, status)`, `(book_id, status)`, `(due_at, status)`, `(status, requested_at)`, serta index foreign key. Index bukan pengganti authorization atau validasi aturan bisnis.

### 8.6 `activity_logs`
- `id` BIGINT PK
- `user_id` BIGINT nullable FK users
- `action` VARCHAR(100)
- `subject_type` VARCHAR(100) nullable
- `subject_id` BIGINT nullable
- `description` TEXT nullable
- `ip_address` VARCHAR(45) nullable
- `user_agent` VARCHAR(500) nullable
- `created_at`

Metadata harus dibatasi dan tidak berisi rahasia.

### 8.7 `one_time_codes`
- `id` BIGINT PK
- `user_id` BIGINT FK users, cascade delete
- `purpose` VARCHAR(50) (mis. `password_reset`)
- `sent_to_email` VARCHAR(150)
- `code_hash` VARCHAR(64) (`HMAC-SHA256`)
- `attempts` TINYINT UNSIGNED default 0
- `expires_at` TIMESTAMP indexed
- `last_sent_at` TIMESTAMP
- timestamps
- Unique index pada `(user_id, purpose)`.

### 8.8 `user_invitations`
- `id` BIGINT PK
- `user_id` BIGINT unik FK users, cascade delete
- `invited_by` BIGINT nullable FK users, null on delete
- `token_hash` VARCHAR(64) unik (`SHA-256`)
- `activation_code_hash` VARCHAR(64) nullable (`HMAC-SHA256`)
- `activation_attempts` TINYINT UNSIGNED default 0
- `expires_at` TIMESTAMP indexed
- `accepted_at` TIMESTAMP nullable
- timestamps

### 8.9 `email_change_requests`
- `id` BIGINT PK
- `user_id` BIGINT unik FK users, cascade delete
- `old_email` VARCHAR(150)
- `new_email` VARCHAR(150)
- `confirm_token_hash` VARCHAR(64) unik (`SHA-256`)
- `cancel_token_hash` VARCHAR(64) unik (`SHA-256`)
- `expires_at` TIMESTAMP indexed
- timestamps

### 8.10 Relasi
- roles 1:N users.
- users 1:N loans melalui member_id.
- users 1:N loans melalui approved_by.
- users 1:N loans melalui rejected_by.
- users 1:N loans melalui returned_confirmed_by.
- categories 1:N books.
- books 1:N loans.
- users 1:N activity_logs.
- users 1:N one_time_codes.
- users 1:0..1 user_invitations (sebagai penerima undangan) dan 1:N melalui `invited_by`.
- users 1:0..1 email_change_requests.

Tidak ada `loan_items` karena satu request hanya satu buku.

## 9. Persyaratan Keamanan

### Authentication
- Gunakan autentikasi Laravel sesuai versi proyek.
- Gunakan Laravel Hash dengan Argon2id atau Bcrypt yang kompatibel dan dikalibrasi.
- Jangan menggunakan SHA-256 biasa untuk password.
- Jangan menyimpan password plaintext.
- Rate limit login dan endpoint sensitif.
- Pesan login generik.
- Regenerate session setelah login; invalidate saat logout.
- Logout menggunakan POST.
- Periksa status akun.
- Reset password menggunakan mekanisme Laravel.

### Authorization
- Deny by default.
- Middleware untuk authentication dan role.
- Policy untuk resource.
- Ownership check untuk setiap transaksi anggota.
- Menyembunyikan menu bukan kontrol akses.
- ID sulit ditebak bukan pengganti authorization.
- Test akses lintas role dan lintas anggota.

### SQL Injection dan input
- Utamakan Eloquent/Query Builder.
- Raw SQL harus memakai parameter binding.
- Validasi semua input di server.
- Gunakan Form Request bila sesuai.
- Jangan menggabungkan input ke SQL.
- Escape output Blade secara default.
- Hindari HTML mentah dari input pengguna.

### CSRF, XSS, session
- Pertahankan CSRF protection.
- Jangan menonaktifkan middleware keamanan untuk mengatasi error.
- Hindari menyimpan token sensitif di browser storage tanpa kebutuhan.
- Terapkan security headers sesuai kebutuhan dan uji kompatibilitas.

### Upload cover
- Validasi MIME, ekstensi, ukuran, dan konten.
- Gunakan allowlist format gambar.
- Nama file acak.
- Jangan percaya nama file dari pengguna.
- Jangan izinkan SVG tanpa sanitasi dan alasan kuat.
- Simpan di lokasi yang tidak dapat mengeksekusi script.

### Database dan deployment
- Foreign key, unique constraint, dan index yang sesuai.
- Transaction dan row locking untuk operasi kritis.
- Database account dengan least privilege.
- Secret hanya di `.env`/secret manager; jangan commit `.env`.
- Matikan debug di production.
- HTTPS dan pembatasan akses database.
- Backup dan uji restore.

### Logging
- Jangan log password, kode aktivasi out-of-band, OTP, token undangan, token perubahan email, reset token, session ID, atau secret.
- Catat aktivitas minimum yang diperlukan.
- Batasi akses audit log.
- Jangan tampilkan stack trace/query internal ke pengguna.

### Arsitektur Tautan, Proxy, Cookie & Mailer (Mode Demo & Attack-Defense)
Untuk mendukung permainan attack-defense pada dua skenario akses (**Wi-Fi kampus lokal HTTP** dan **akses jarak jauh HTTPS via Cloudflare Tunnel**):
- **Trusted Proxies (`trustProxies`):** percayai hanya alamat IP proxy yang benar-benar digunakan `cloudflared` saat terhubung ke Laravel (misalnya `127.0.0.1,::1` atau dari env `TRUSTED_PROXIES`, dilarang memakai wildcard `*`), dan pastikan header IP klien (`X-Forwarded-For`) serta protokol (`X-Forwarded-Proto`) diteruskan dengan benar. Pada mode Wi-Fi langsung tanpa reverse proxy, `TRUSTED_PROXIES` wajib dikosongkan agar klien tidak dapat memalsukan header IP.
- **Cookie `Secure` & HSTS:** atur `SESSION_SECURE_COOKIE` sesuai mode akses (`true` untuk Cloudflare Tunnel HTTPS; `false` untuk Wi-Fi HTTP agar session cookie tetap berfungsi di browser). Middleware keamanan wajib hanya mengirim header `Strict-Transport-Security` (HSTS) ketika `$request->isSecure()` bernilai `true`.
- **Origin Kanonis Tautan & `signed:relative`:**
  - Gunakan `trustHosts()` untuk membatasi header `Host` yang diterima aplikasi (dari `APP_URL` dan `TRUSTED_HOSTS`).
  - Gunakan `URL::forceRootUrl(config('app.url'))` (serta `URL::forceScheme('https')` bila `APP_URL` menggunakan skema `https://`) untuk menentukan origin tautan email secara kanonis dari worker queue. **Dilarang** membuat tautan email dari nilai header `Host` request.
  - Gunakan `signed:relative` pada seluruh tautan bertanda tangan. **Catatan penting:** `signed:relative` memungkinkan signature berlaku lintas host, tetapi **tidak menentukan origin tautan** (dan tetap menandatangani path URL). Karena `APP_URL` hanya menyediakan satu origin, pilih URL kanonis secara eksplisit untuk setiap sesi permainan atau siapkan profil konfigurasi LAN dan Cloudflare Tunnel secara terpisah dengan root path yang seragam.
- **Mailer & Antrean:** gunakan Gmail SMTP dengan akun khusus permainan dan App Password (dicabut pasca-permainan), seluruh notifikasi wajib dikirim asinkron melalui queue worker, lindungi dengan batas kuota pengiriman global harian (`MAIL_DAILY_GLOBAL_LIMIT`, default `300`), serta sediakan fallback **Mailpit** lokal dengan UI web yang dibatasi (hanya panitia) apabila jaringan Wi-Fi memblokir port SMTP 587.
- **Halaman Sensitif:** seluruh halaman `GET` yang membawa token atau signature di URL (konfirmasi verifikasi email, form penerimaan undangan, konfirmasi/pembatalan perubahan email) wajib mengembalikan header `Cache-Control: no-store` dan `Referrer-Policy: no-referrer`.

## 10. Non-Functional Requirements

- Maintainability: PSR-12, konvensi Laravel, SOLID secara proporsional.
- Usability: alur mudah dipahami.
- Responsive: desktop, tablet, ponsel.
- Reliability: stok dan transaksi konsisten.
- Security: akses ditolak secara default.
- Performance: pagination, eager loading, index, query efisien.
- Accessibility: label, keyboard navigation, kontras, pesan error.
- Observability: log tanpa membocorkan rahasia.

## 11. Acceptance Criteria

### Authentication
- Register membuat Anggota `active` dengan `email_verified_at = NULL`, mengembalikan respons generik tanpa membocorkan status pendaftaran email, tidak membuat user duplikat pada email yang sudah terdaftar (tetap terlindungi unique index DB dan penanganan `UniqueConstraintViolationException`), serta mengirim notifikasi percobaan ke alamat lama secara diam-diam dengan cooldown.
- Manipulasi request tidak dapat membuat Admin/Petugas.
- Verifikasi email berjalan dua tahap (`GET` hanya halaman konfirmasi `no-store`/`no-referrer`; `POST` memvalidasi ulang `signed:relative`, masa berlaku, hash email, dan status `active`). Tombol `POST` "Saya tidak mendaftar" hanya menghapus akun yang belum terverifikasi.
- Undangan akun Admin/Petugas tidak menyimpan password dari Admin, memerlukan input email 2 kali, kode aktivasi out-of-band wajib untuk Admin (opsional untuk Petugas), token kedaluwarsa 48 jam dan sekali pakai, serta mengaktifkan dan memverifikasi akun secara atomik.
- Lupa password memakai OTP 6 digit (kedaluwarsa 10 menit, sekali pakai, maks. 5 salah, cooldown 60 detik, maks. 5/jam & 10/hari, `purpose` terpisah di HMAC), respons generik tanpa membocorkan status akun, token broker disimpan di session, dan reset berhasil otomatis menandai email terverifikasi jika cocok dengan `sent_to_email`.
- Perubahan email tertunda tidak mengubah `users.email` sebelum alamat baru dikonfirmasi dalam keadaan login + `current_password` pada `POST` final secara atomik (`lockForUpdate`), dan pembatalan dari alamat lama berjalan dua tahap dengan token kedaluwarsa & sekali pakai tanpa mengubah email/status akun.
- Notifikasi keamanan terkirim pada perubahan/reset password dan pengajuan/konfirmasi perubahan email tanpa memuat rahasia.
- Password disimpan sebagai hash.
- Login gagal menggunakan pesan generik.
- Rate limiting berfungsi.
- Akun `inactive` dan `invited` tidak dapat login.
- Session diregenerasi saat login dan diinvalidasi saat logout.

### Katalog
- Guest dapat membuka katalog/detail.
- Guest tidak dapat meminjam.
- Pencarian/filter berfungsi.
- Buku soft-deleted tidak terlihat dan tidak dapat dipinjam.

### Peminjaman
- Satu request satu buku.
- Kuota maksimal tiga Pending + Borrowed.
- Buku sama tidak dapat diminta jika masih Pending/Borrowed oleh anggota.
- Anggota overdue tidak dapat request.
- Pending tidak mengurangi stok.
- Anggota dapat membatalkan Pending miliknya.
- Approval mengubah Pending menjadi Borrowed.
- Approval mengurangi stok tepat satu.
- borrowed_at dan due_at tercatat saat approval.
- due_at tujuh hari setelah borrowed_at.
- Request bersamaan tidak melewati kuota atau membuat stok negatif.

### Pengembalian
- Hanya Borrowed dapat dikembalikan.
- Pengembalian mengubah status menjadi Returned.
- Stok bertambah tepat satu kali.
- Pengembalian ganda ditolak/ditangani secara idempotent.
- Petugas dapat memproses pengembalian anggota Inactive.

### Buku dan kategori
- Admin dapat mengelola buku/kategori.
- Total stok tidak boleh di bawah borrowed_count.
- Stok tersedia dihitung server.
- Kategori yang masih direferensikan tidak dapat dihapus.
- Buku dengan Pending/Borrowed tidak dapat di-soft-delete.
- Histori tetap terjaga.

### Dashboard, laporan, audit
- Dashboard sesuai role.
- Anggota hanya melihat transaksi sendiri.
- Overdue dihitung dari due_at dan status pengembalian.
- Admin dapat memfilter laporan.
- CSV aman dari formula injection.
- Audit log mencatat aktivitas kritis.

## 12. Strategi Pengujian

**Authentication:**
- Registrasi valid, respons generik identik bagi email terdaftar dan tidak terdaftar, tidak terciptanya user duplikat, penanganan `UniqueConstraintViolationException`, serta cooldown notifikasi percobaan yang berlaku pada kedua kondisi; manipulasi role/status dan password hashing.
- Verifikasi email dua tahap (`GET` tidak memverifikasi, `POST` memvalidasi ulang `signed:relative`/kedaluwarsa/hash, middleware `verified`, tombol `POST` "Saya tidak mendaftar" untuk akun belum terverifikasi dan ditolak untuk akun terverifikasi).
- Undangan Admin/Petugas (token 48 jam, sekali pakai, penolakan login/OTP akun `invited`, kode aktivasi out-of-band wajib untuk Admin dan opsional untuk Petugas, batas 5 salah, notifikasi ke Admin).
- OTP lupa password (respons generik identik, kedaluwarsa 10 menit, sekali pakai, maks. 5 salah, cooldown & kuota per email berlaku untuk email terdaftar dan tidak terdaftar, isolasi `purpose` HMAC, verifikasi email otomatis saat reset berhasil, token di session bukan URL, invalidasi seluruh session).
- Perubahan email tertunda (`current_password` di `POST` final, wajib login sebagai pemilik permintaan, atomisitas `lockForUpdate`, pembatalan dua tahap dari email lama tanpa mengubah email/status akun, notifikasi keamanan tanpa membocorkan token/password).
- Login valid/invalid, rate limit, akun `inactive`/`invited`, logout/session invalidation, serta konfigurasi `trustProxies`, cookie `Secure`, dan HSTS kondisional.

**Authorization:** Guest ke halaman privat, Anggota ke endpoint Admin/Petugas, Petugas ke fungsi Admin terlarang, Anggota A mengakses transaksi B, manipulasi ID, session aktif akun inactive.

**Business logic:** kuota tiga, request buku sama, request saat overdue, Pending tidak mengurangi stok, approval stok tersedia/habis, approval request yang telah diproses, dua approval bersamaan untuk stok terakhir, dua request bersamaan saat anggota punya dua transaksi aktif, perubahan total stok di bawah borrowed_count, pengembalian ganda, penghapusan kategori/buku dengan relasi aktif.

**Input dan file:** SQL injection diperlakukan sebagai data, XSS escaping, file tidak diizinkan/terlalu besar ditolak, path traversal dicegah, CSV formula injection dinetralisasi.

Test otomatis bukan bukti bahwa sistem bebas kerentanan.

## 13. Roadmap

1. **Milestone 1 — Foundation & Authentication:** setup Laravel, environment, database, roles/users, seeder, register/login/logout/reset, rate limit, status akun, middleware, Policy, test.
2. **Milestone 2 — UI Shell & Katalog:** design system, layout per role, CRUD buku/kategori, upload cover, katalog publik, pencarian/filter/detail.
3. **Milestone 3 — Peminjaman:** request satu buku, kuota, overdue check, approval/rejection, stok locking, pembatalan Pending, concurrency dan ownership test.
4. **Milestone 4 — Pengembalian & Dashboard:** konfirmasi pengembalian, pencegahan pengembalian ganda, dashboard role, buku aktif, riwayat.
5. **Milestone 5 — Laporan & Audit:** audit log, laporan filter, print view, CSV aman.
6. **Milestone 6 — Security Review:** regression test, route/middleware/policy review, mass assignment, upload, query, privilege DB, backup/restore, dokumentasi.
7. **Milestone 7 — Email Verification, Admin Invitation, Password OTP & Pending Email Change:** verifikasi email dua tahap (A2 + batal daftar), undangan admin out-of-band (2C), OTP lupa password 6 digit (3A), perubahan email tertunda & notifikasi keamanan (5A), anti-enumerasi endpoint publik, serta konfigurasi attack-defense (Gmail SMTP + Wi-Fi/Cloudflare Tunnel).
   - **Backlog Keamanan Ditunda dari Audit `run-5` (Point 6 — `login-unicode-ignorable-codepoints-bypass-rate-limit-and-lockout`):** Saat fitur email Milestone 7 diimplementasikan, wajib menyelaraskan kanonikalisasi email (menolak atau menormalisasi karakter Unicode non-spacing/ignorable `[\p{C}\p{Mn}]` seperti `U+034F` dan `U+FE00..U+FE0F` atau memakai validasi email ASCII ketat) di `LoginRequest::rules()`, `authenticate()`, `throttleKey()`, `globalEmailThrottleKey()`, dan `knownIpCacheKey()` agar pembagian bucket rate-limiter tidak terjadi di bawah kolasi MySQL `utf8mb4_unicode_ci`.
   - **Implementasi Mandiri Tanpa Pihak Ke-3 (Terealisasi):** Arsitektur identitas & akses tanpa SMTP eksternal telah diterapkan penuh mencakup: (a) verifikasi KTM anggota oleh Petugas dengan disk privat + *GD re-encoding* + penghapusan otomatis foto pasca-verifikasi & *auto-prune* 7 hari, (b) tautan undangan staf sekali pakai + kode aktivasi *out-of-band* + QR lokal & CLI `app:admin-invite`, (c) kontrol *Four-Eyes / Maker–Checker* otomatis saat Admin aktif $\ge 2$, (d) pemulihan sandi *out-of-band* oleh staf di loket/panel & CLI *break-glass* `app:admin-reset-access`, serta (e) perbaikan kanonikalisasi email anti-Unicode *ignorable* (`EmailNormalizer`). Alur pengiriman email SMTP tetap bersifat opsional apabila penyedia SMTP eksternal diaktifkan di produksi.

## 14. Di Luar MVP

- Notifikasi SMS/WhatsApp.
- Tombol penguncian akun otomatis ("Bukan saya, amankan akun") dari email peringatan keamanan (Opsi 5C).
- Multi-cabang.
- Manajemen rak kompleks.
- Aplikasi mobile native.

## 15. Keputusan Produk yang Dikunci

| Keputusan | Nilai MVP |
|---|---|
| Satu request | Satu buku |
| Status saat approval | Langsung `borrowed` |
| Kuota aktif | 3 transaksi (`pending` + `borrowed`) |
| Buku sama | Tidak boleh ada transaksi aktif ganda |
| Durasi pinjam | 7 hari sejak approval |
| Status akun saat register | `active` (`email_verified_at = NULL`, wajib verifikasi untuk fitur bisnis) |
| Role register publik | `anggota` |
| Anti-enumerasi endpoint publik | Respons generik pada register, resend verifikasi, dan forgot password; profil tetap tampilkan validasi duplikat |
| Metode verifikasi email | Tautan `signed:relative` dua tahap (`GET` konfirmasi → `POST` verifikasi / `POST` "Saya tidak mendaftar") |
| Pembuatan akun oleh Admin | Alur undangan (2C) tanpa password dari Admin; kode aktivasi out-of-band wajib untuk Admin, opsional untuk Petugas |
| Lupa password | OTP 6 digit (10 menit, sekali pakai, maks. 5 salah, cooldown 60d, 5/jam, 10/hari) + auto-verify email bila cocok |
| Perubahan email profil | Tertunda di `email_change_requests` hingga dikonfirmasi (wajib login + `current_password` di `POST` final); pembatalan dua tahap dari email lama |
| Notifikasi keamanan & mailer | Email peringatan keamanan pada perubahan/reset password & ganti email; Gmail SMTP via queue (fallback Mailpit) |
| Katalog Guest | Publik |
| Pending mengurangi stok | Tidak |
| Overdue | Dihitung otomatis |
| Blokir request karena overdue / denda belum lunas | Ya |
| Denda keterlambatan & pembayaran | Kumulatif (`total_amount` & `paid_amount`) via Midtrans Snap |
| Pelunasan tunai / waive staf | Tidak didukung (pembayaran denda full-online QRIS via Midtrans Snap) |
| Auto-expire `pending` | Aktif (`pending_expire_hours` default 24 jam → status `expired`) |
| Kategori delete | Restrict jika masih direferensikan |
| Buku delete | Soft delete; blokir jika Pending/Borrowed |
| Laporan | Filter, print view, CSV |

Konfigurasi kebijakan (kuota dan durasi) harus terpusat di `config/library.php`, bukan tersebar di controller/view.

## 16. Definition of Done

Fitur dianggap selesai jika:
1. Sesuai PRD.
2. Validasi server-side tersedia.
3. Authorization dan ownership check tersedia.
4. Error handling tidak membocorkan detail internal.
5. Test positif dan negatif ditambahkan.
6. Migration dan constraint sesuai.
7. UI responsif dengan state yang diperlukan.
8. Formatter/linter dan test dijalankan.
9. Tidak ada secret/debug code ikut di-commit.
10. Dokumentasi diperbarui.

**Prinsip produk: Secure by default, simple by design, data integrity first.**
