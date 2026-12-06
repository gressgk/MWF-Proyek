# feat: monitoring donasi export CSV dan regression QA

## Ringkasan
Menyempurnakan Dashboard Admin (indikator transaksi pending/gagal/barang) dan Monitoring Donasi dengan filter tanggal, detail transaksi tersimpan, dan ekspor CSV yang mengikuti filter. Menambahkan regression tests Dashboard, Monitoring, dan Chat.

## Perubahan
- Kartu ringkasan tindak lanjut Dashboard Admin (pending/gagal/barang) dengan tautan filter.
- Shared query service untuk validasi/filter Monitoring dan export.
- Route export CSV khusus Admin, dengan perlindungan dari formula spreadsheet dan tanpa data token rahasia.
- Filter tanggal dan tombol export pada monitoring.
- Modal metadata pembayaran uang, dengan kompatibilitas jika modal sebelumnya sudah ada.
- Test monitoring, dashboard, unread chat, dan cross-role access.
- Tidak mengubah webhook, logika Midtrans, migrasi, subscription, atau modul anggota lain.

## Pengujian
- [ ] PHP lint semua file baru
- [ ] Installer `--check` dan `--apply`
- [ ] `route:list --path=monitoring-donasi`
- [ ] Manual: filter + detail + export CSV
- [ ] Manual: 403 role non-Admin
- [ ] Automated test pada database `wecare_testing`
- [ ] Re-run test Chat/Approval yang sudah tersedia

## Keterbatasan
Test yang belum dijalankan harus ditulis **belum diuji**, bukan PASS. Export hanya memuat status tersimpan dalam aplikasi, bukan memanggil Midtrans API secara langsung.

## Reviewer
Mohon review terhadap filter, permissions export, dan konsistensi UI dengan layout Admin.
