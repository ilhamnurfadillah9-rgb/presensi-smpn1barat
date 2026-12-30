# Sistem Informasi Presensi Siswa SMPN 1 Barat

Aplikasi web pengelolaan presensi siswa berbasis PHP dan MySQL/MariaDB untuk **SMPN 1 Barat** dengan dukungan multi-role (RBAC), pemindaian QR Code, presensi kedatangan/kepulangan/kelas, pengajuan izin dan sakit, koreksi presensi ber-audit log permanen, serta rekapitulasi dan laporan cetak/Excel/PDF.

## Fitur Utama

- **Autentikasi & RBAC (8 Role)**
  - `operator` (Operator/TU), `guru_mapel`, `guru_piket`, `wali_kelas`, `guru_bk`, `waka_kesiswaan`, `kepala_sekolah`, dan `siswa`.
  - Session aman (`HttpOnly`, `SameSite=Lax`, strict mode), proteksi CSRF, password hash (`password_hash`/`password_verify`), dan opsi "Ingat saya" hingga 30 hari.
- **Dashboard Berbasis Peran**
  - Ringkasan statistik, grafik tren kedatangan, dan aktivitas terbaru sesuai cakupan kewenangan tiap akun.
- **Manajemen Data Master (Operator/TU)**
  - Manajemen pengguna, kelas, tahun ajaran, riwayat penempatan kelas siswa, mata pelajaran, jadwal pelajaran, serta jam kepulangan resmi.
- **QR Code Siswa**
  - Token acak kriptografis tanpa data pribadi, tampilan QR pada dashboard siswa, serta halaman cetak kartu QR (`qrcode-generator` lokal).
- **Presensi Kedatangan & Kepulangan (Gerbang)**
  - Pencatatan via kamera QR, input manual, dan pemulihan catatan offline (`Manual_Recovery`).
  - Zona waktu `Asia/Jakarta` (WIB) dengan batas Hadir pukul `07.00 WIB` dan perhitungan menit keterlambatan otomatis.
  - Alur **pengajuan dan persetujuan kepulangan awal** terpisah dari pencatatan jam pulang aktual.
- **Presensi Siswa di Kelas**
  - Guru Mata Pelajaran mengisi dan memperbarui presensi (`Hadir`, `Izin`, `Sakit`, `Alpa`) sesuai jadwal tahun ajaran aktif miliknya.
- **Pengajuan & Verifikasi Izin/Sakit**
  - Siswa mengunggah bukti PDF/JPG/PNG (maks. 5 MB) yang disimpan di direktori privat di luar document root.
  - Verifikasi satu kali oleh Operator/TU, Guru BK, atau Wali Kelas sesuai cakupan kelas/riwayat kelas siswa.
- **Riwayat Presensi**
  - Gabungan kedatangan, kepulangan, dan presensi kelas dengan filter periode, jenis, status, mata pelajaran, serta pencarian siswa.
- **Koreksi Presensi & Audit Log Permanen**
  - Operator/TU mengoreksi presensi kedatangan, kepulangan, dan presensi kelas dengan alasan wajib.
  - Setiap perubahan dan snapshot JSON `data_sebelum`/`data_sesudah` (sesuai struktur kolom aktual) disimpan ke `log_koreksi_presensi` dalam satu transaksi atomik.
  - Halaman **Riwayat Perubahan Data** bersifat hanya-baca dengan perbandingan kolom sebelum/sesudah dan pembatasan RBAC.
- **Rekapitulasi & Laporan Presensi**
  - Rekap **harian**, **mingguan**, **bulanan**, dan **rentang tanggal/semester** berdasarkan tahun ajaran, kelas, siswa, jenis, dan status.
  - Perhitungan presensi gerbang dan presensi kelas dipisahkan agar tidak terjadi penghitungan ganda; hari libur/tanpa jadwal/data belum tercatat tidak dianggap Alpa.
  - Visualisasi data aktual (grafik tren periode, distribusi status, perbandingan antar kelas).
  - Fitur **Cetak Laporan A4** (siap print), ekspor **Excel (`.xlsx`)** multi-sheet via `ZipArchive`, dan ekspor **PDF (`.pdf`)** native tanpa dependensi eksternal.

## Teknologi yang Digunakan

- **Backend**: PHP 8.x (native, PDO, prepared statements, transaksi database, strict types)
- **Database**: MySQL / MariaDB (`utf8mb4`)
- **Frontend**: HTML5, CSS3, Vanilla JavaScript
- **Pustaka Lokal**: [`qrcode-generator`](https://www.npmjs.com/package/qrcode-generator) `1.4.4` (sudah dibundel pada `assets/js/qrcode-generator.js`)
- **Ekstensi PHP yang Diperlukan**: `pdo_mysql`, `mbstring`, `json`, `fileinfo` (validasi unggahan izin/sakit), `zip` (ekspor Excel `.xlsx`)

## Struktur Direktori

```text
app/                  Logika bisnis, autentikasi, database, koreksi, laporan, dan ekspor
assets/
  css/                Stylesheet aplikasi (termasuk responsif & mode cetak)
  images/             Logo dan ilustrasi lokal
  js/                 Script frontend (dashboard, scanner QR, koreksi, cetak)
config/
  database.php        Loader konfigurasi (env variable & database.local.php)
  database.example.php        Contoh konfigurasi database (tanpa kredensial)
  database.local.php.example  Contoh alternatif konfigurasi lokal
database/
  migrations/         Migrasi SQL aditif
pages/                Halaman antarmuka aplikasi sesuai role
.env.example          Referensi environment variable untuk hosting
.htaccess             Aturan keamanan dasar untuk Apache
index.php             Landing page
login.php             Halaman autentikasi
logout.php            Endpoint keluar akun
```

## Instalasi Lokal (Laragon)

1. Pastikan **Laragon** sudah terpasang dengan layanan **Apache/Nginx** dan **MySQL** aktif.
2. Clone repository ke folder `www` Laragon:
   ```bash
   git clone https://github.com/ilhamnurfadillah9-rgb/presensi-smpn1barat.git
   ```
3. Siapkan database MySQL `db_presensi_smpn1barat` dengan skema utama proyek yang sudah tersedia (tabel autentikasi, `roles`, `users`, `pegawai`, `siswa`, `tahun_ajaran`, `kelas`, `mata_pelajaran`, `jadwal_pelajaran`, `qr_tokens`, `presensi_kedatangan`, `presensi_kepulangan`, `presensi_kelas`, `pengajuan_izin`, `verifikasi_izin`, `kepulangan_awal`, `log_koreksi_presensi`).
4. Jalankan migrasi aditif secara berurutan pada `database/migrations/`:
   - `20261229_student_class_history.sql`
   - `20261229_departure_schedule.sql`
   - `20261229_early_departure_request_details.sql`
5. Salin file contoh konfigurasi menjadi konfigurasi lokal:
   ```bash
   cp config/database.example.php config/database.local.php
   ```
   Sesuaikan `host`, `port`, `database`, `username`, dan `password` pada `config/database.local.php` (file ini diabaikan oleh `.gitignore`).
6. Akses aplikasi di browser:
   - Subfolder: `http://localhost/presensi-smpn1barat/`
   - Virtual host Laragon: `http://presensi-smpn1barat.test/`

> **Catatan Dependensi JS**: Berkas `assets/js/qrcode-generator.js` sudah tersedia langsung di repository sehingga aplikasi dapat berjalan tanpa perlu `npm install`.

## Informasi Akun

Repository ini **tidak** menyertakan username/password asli maupun akun demo statis demi keamanan. Gunakan akun yang sudah terdaftar pada tabel `users` di database Anda masing-masing sesuai role (`operator`, `guru_mapel`, `guru_piket`, `wali_kelas`, `guru_bk`, `waka_kesiswaan`, `kepala_sekolah`, `siswa`).

## Deployment ke Hosting (PHP & MySQL)

1. **Unggah Kode** ke direktori web server:
   - Untuk **domain utama**: letakkan isi proyek di `public_html/`.
   - Untuk **subfolder**: letakkan isi proyek di `public_html/presensi-smpn1barat/`.
   - Path URL dan cookie session terdeteksi otomatis baik pada domain utama maupun subfolder.
2. **Konfigurasi Database**:
   - **Opsi A — EthioDeploy / PaaS (`DATABASE_URL`, direkomendasikan)**: atur environment variable `DATABASE_URL` pada dashboard hosting (contoh format: `mysql://USER:PASSWORD@HOST:PORT/DATABASE`). Aplikasi otomatis mem-parse host, port, nama database, username, password (termasuk karakter URL-encoded), serta parameter opsional `ssl-mode`/`charset`.
   - **Opsi B — Environment variable terpisah**:
     - `PRESENSI_DB_HOST`
     - `PRESENSI_DB_PORT`
     - `PRESENSI_DB_NAME`
     - `PRESENSI_DB_USER`
     - `PRESENSI_DB_PASSWORD`
     - Opsional SSL: `PRESENSI_DB_SSL_MODE` (`REQUIRED`, `VERIFY_CA`, `VERIFY_IDENTITY`, `DISABLED`) dan `PRESENSI_DB_SSL_CA`.
   - **Opsi C — Lokal (Laragon)**: salin `config/database.example.php` menjadi `config/database.local.php`. Jika `DATABASE_URL` tidak diset, konfigurasi lokal tetap dipakai otomatis.
3. **Kompatibilitas Nginx (EthioDeploy)**:
   - EthioDeploy menggunakan Nginx sehingga file `.htaccess` tidak dibaca.
   - Seluruh halaman aplikasi menggunakan path `.php` eksplisit (`/index.php`, `/login.php`, `/logout.php`, `/pages/*.php`) sehingga berjalan tanpa aturan rewrite SPA.
   - Gunakan [nginx.conf.example](nginx.conf.example) sebagai acuan untuk memblokir akses langsung ke `/app/`, `/config/`, `/database/`, dotfiles (`.env`, `.git`), serta file `.sql`/`.example`/`.log`.
   - Deteksi HTTPS sudah mendukung header reverse proxy (`X-Forwarded-Proto`, `X-Forwarded-Ssl`, `Front-End-Https`) sehingga cookie session `Secure` aktif otomatis di balik proxy TLS.
4. **Penyimpanan Lampiran pada Filesystem Sementara (Ephemeral)**:
   - Saat berjalan dengan `DATABASE_URL` tanpa `PRESENSI_UPLOAD_DIR`, aplikasi otomatis mendeteksi mode filesystem sementara dan menonaktifkan unggahan lampiran baru agar berkas tidak hilang diam-diam saat restart/redeploy. Pengajuan izin/sakit **tanpa lampiran** tetap dapat dikirim normal.
   - Untuk lampiran lama yang tercatat di database namun berkas fisiknya tidak ada di server, antarmuka otomatis menampilkan label `Berkas tidak tersedia di server` alih-alih tautan unduh rusak.
   - Jika hosting menyediakan volume persisten di luar document root, atur `PRESENSI_UPLOAD_DIR` ke path absolut volume tersebut.
5. **Kompatibilitas PHP 8.4 & MySQL 8.4**:
   - Aplikasi memakai `PDO` (`pdo_mysql`) dengan prepared statements, `STRICT_TYPES`, tanpa fungsi deprecated PHP 8.4, serta query `GROUP BY` yang kompatibel dengan mode ketat `ONLY_FULL_GROUP_BY` pada MySQL 8.4.
6. **Database & Migrasi**:
   - Impor skema database utama melalui phpMyAdmin atau CLI MySQL.
   - Jalankan ketiga file SQL pada `database/migrations/`.
7. **Keamanan & HTTPS**:
   - Aktifkan SSL/HTTPS di hosting (cookie session otomatis memakai flag `Secure` saat HTTPS aktif).
   - Pada Apache, file `.htaccess` melindungi direktori internal; pada Nginx, gunakan aturan di `nginx.conf.example`.
