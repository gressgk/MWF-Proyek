# Format bukti QA untuk laporan dan Pull Request

Untuk setiap skenario penting, isi:

- **Tanggal / jam:**
- **Commit / branch yang diuji:**
- **Role & data uji:**
- **Langkah yang dilakukan:**
- **Expected:**
- **Actual:**
- **Hasil:** PASS / FAIL / BLOCKED / NOT TESTED
- **Screenshot / log yang dilampirkan:**
- **Nomor issue jika bug:**

## Screenshot minimum

1. Halaman Monitoring Admin dengan filter tanggal/jenis/status.
2. Modal detail Midtrans (sensor nama/order ID jika akan dipublikasikan).
3. File CSV dibuka dan menunjukkan kolom yang sesuai (sensor identitas donatur).
4. Bukti 403 saat role Donatur/Mitra membuka URL ekspor.
5. Ringkasan hasil `php artisan test` pada database `wecare_testing`.
6. Screenshot Dashboard Admin dan Dashboard Mitra menggunakan transaksi uji.
7. Screenshot Chat dua arah dan badge unread/read state.
8. Screenshot bukti Queue notifikasi yang sudah diuji (tanpa key SMTP).

Jangan unggah `.env`, token Midtrans, identitas asli, isi pesan pribadi, atau `laravel.log` mentah ke PR publik.
