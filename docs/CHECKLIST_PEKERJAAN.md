# Checklist progres WeCare — 6 Desember 2026

## Sudah masuk ke `main` (bukan berarti semua test lolos)

- [x] Dashboard Admin & Mitra, Monitoring Admin (PR #266)
- [x] Chat Donatur ↔ Mitra (PR #267)
- [x] Notifikasi Approve/Reject Mitra & Campaign via Queue (PR #272)
- [x] Grace: Broadcast, preferensi notifikasi, reminder H-1, pengelolaan user (PR #274)
- [x] Edo: scheduling, event pembayaran terverifikasi, kandidat reminder (PR #273)
- [x] Anastasia: QR approval, preview, penyesuaian laporan PDF (commit `7175e79`)

## Paket coding ini — fitur baru, belum dipasang pada laptop

- [ ] Update `main` dan buat branch `feature/monitoring-admin-qa`
- [ ] Gabungkan folder dari ZIP ke root `MWF-Proyek`
- [ ] `php APPLY_WECARE_OPERATIONS.php --check` → `OK CHECK`
- [ ] `php APPLY_WECARE_OPERATIONS.php --apply` → `DONE`
- [ ] Dashboard Admin menampilkan 3 kartu tindak lanjut dengan link terfilter
- [ ] Filter tanggal awal/akhir di Monitoring Donasi
- [ ] Detail metadata transaksi uang dan status webhook terbuka
- [ ] Ekspor CSV mengikuti filter jenis/status/cari/tanggal
- [ ] Data nama donatur hanya terlihat oleh Admin; 403 untuk role lain
- [ ] Ekspor tidak memuat Snap token, key, atau payload rahasia
- [ ] Hapus script installer dari working tree sebelum commit

## Quality assurance pengembang Dashboard/Monitoring/Chat

- [ ] Buat database terpisah `wecare_testing` beserta skema lengkap
- [ ] Lolos `MonitoringOperationsTest.php`
- [ ] Lolos `DashboardMetricsRegressionTest.php`
- [ ] Lolos `ChatUnreadAccessRegressionTest.php`
- [ ] Jalankan ulang test Chat & Approval yang telah tersedia
- [ ] Uji Dashboard hanya menghitung uang terverifikasi, 12 bulan, 0 pada bulan kosong
- [ ] Uji Mitra A tak bisa membaca statistik / chat Mitra B
- [ ] Uji unread badge menghilang setelah membaca pesan
- [ ] Uji donasi pending/gagal tidak dihitung sebagai donasi sukses
- [ ] Uji notifikasi Approval terhadap perubahan terbaru di `main`
- [ ] Uji Mailtrap/SMTP bila diminta untuk bukti kirim email sungguhan
- [ ] Catat screenshot, langkah, waktu, hasil, dan bug

## Pekerjaan tim / bukan otomatis tugas modul ini

- [ ] Midtrans webhook & subscription E2E bersama Edo
- [ ] Report penggunaan / eksport PDF dan QR bersama Anastasia
- [ ] Broadcast, Reminder H-1, dan preferensi email bersama Grace
- [ ] Sinkronkan migration/factory/seeder dan bug database antar anggota
- [ ] Demo seluruh role + laporan akhir + slide UAS
- [ ] Tutup Issue terkait setelah review, bukti test, dan PR diterima

**Catatan:** beberapa GitHub Issues masih Open walaupun PR telah di-merge. Jangan menyamakan Open dengan tidak ada kode.
