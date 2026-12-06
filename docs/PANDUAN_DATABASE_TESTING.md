# Menyiapkan `wecare_testing` dengan aman (Windows + SQLyog)

Ini **database pengujian terpisah**, bukan bagian dari database website yang dipakai untuk login dan percobaan manual.

## 1. Sebelum mulai

- Laragon: MySQL harus berjalan.
- Buka SQLyog dan periksa bahwa database `wecare` (utama) masih ada.
- Jangan pernah menjalankan `migrate:fresh`, `db:wipe` atau menghapus tabel pada `wecare` utama.
- Jangan commit `.env` atau data transaksi yang berisi identitas nyata.

## 2. Buat database kosong

Di SQLyog, buka tab query dan jalankan isi `sql/CREATE_TEST_DATABASE.sql`.

```sql
CREATE DATABASE IF NOT EXISTS `wecare_testing`
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Refresh database list. Pastikan muncul **wecare_testing** dan database `wecare` tetap ada.

## 3. Import struktur awal ke database testing

1. Klik database **wecare_testing** di panel sebelah kiri.
2. Di menu SQLyog, pilih import/execute SQL script dan pilih `MWF-Proyek/database/wecare.sql` dari branch terbaru.
3. Pastikan koneksi dan database tujuan yang dipilih adalah **wecare_testing**.
4. Jalankan script sekali pada database testing yang masih kosong.
5. Refresh; tabel `users`, `campaigns`, `donations`, `conversations`, `messages`, dan tabel pendukung harus terlihat.

**Jika ada error `table already exists`, berhenti dan periksa sumbernya**; mungkin database testing sudah pernah diisi. Jangan langsung menghapus struktur tanpa mengetahui apa yang ada di dalamnya.

## 4. Migration tambahan: konfirmasi target database

`wecare.sql` merupakan skema dasar; sebagian fitur baru memakai migration. Semua migrasi hanya boleh diarahkan ke `wecare_testing` pada sesi ini.

Contoh PowerShell di root project:

```powershell
$env:DB_DATABASE = 'wecare_testing'
php artisan config:clear
php artisan db:show --database=mysql
```

Baca output `db:show` dan pastikan yang dituju adalah **wecare_testing**, bukan `wecare`. Bila masih salah, **jangan lanjut**.

Jika benar, jalankan:

```powershell
php artisan migrate:status --database=mysql
php artisan migrate --database=mysql
```

Jika terjadi `Duplicate column` (pernah muncul pada migration laporan), hentikan proses dan koordinasikan migrasi dengan owner database. Jangan mengubah migration bersama atau menghapus kolom sembarangan hanya agar test lewat.

Setelah selesai, hapus override terminal:

```powershell
Remove-Item Env:\DB_DATABASE
php artisan config:clear
```

## 5. Jalankan test

`phpunit.xml` memaksa `DB_DATABASE=wecare_testing`. File test baru juga berhenti jika DB bukan mysql/wecare_testing.

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\RUN_QA_TESTS.ps1
```

Alternatif manual:

```powershell
php artisan test tests/Feature/MonitoringOperationsTest.php
php artisan test tests/Feature/DashboardMetricsRegressionTest.php
php artisan test tests/Feature/ChatUnreadAccessRegressionTest.php
```

Kalau muncul FAILED, kumpulkan pesan error; beberapa kegagalan mungkin berasal dari skema/migration yang belum tersinkronkan, bukan otomatis bug fitur baru.

## 6. Saat kembali menggunakan website

- Jalankan `php artisan config:clear` setelah override env dimatikan.
- Pastikan website terhubung lagi ke database utama `wecare` sebelum mencoba login.
- Jangan menyalin data dari `wecare_testing` ke `wecare`.
