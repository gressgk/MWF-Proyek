# Matriks uji gabungan: fitur Monitoring + Dashboard + Chat + Approval

Gunakan data simulasi. Bila ada bug, catat **langkah reproduksi + expected vs actual**.

| No | Area | Skenario | Hasil yang diharapkan |
|---:|---|---|---|
| 01 | Monitoring | Admin akses halaman | 200, tabel/pagination muncul |
| 02 | Monitoring | Donatur/Mitra akses halaman | 403 |
| 03 | Monitoring | Admin filter uang | Hanya transaksi uang |
| 04 | Monitoring | Filter status `terverifikasi` | Pending/gagal tersaring |
| 05 | Monitoring | Cari Order ID valid | Hanya transaksi yang cocok |
| 06 | Monitoring | Tanggal dari–sampai | Data sesuai rentang |
| 07 | Monitoring | Tanggal akhir sebelum awal | Validasi gagal |
| 08 | Monitoring | Detail transaksi uang | Status pembayaran dan webhook sesuai DB |
| 09 | Monitoring | Transaksi tanpa webhook | Tampilan '-' tanpa crash |
| 10 | Monitoring | Export CSV sesuai filter | Kolom dan jumlah baris sesuai |
| 11 | Monitoring | Role non-admin unduh CSV | 403 |
| 12 | Monitoring | Teks nama berawalan `=HYPERLINK` | CSV aman dari formula injection |
| 13 | Monitoring | Token Snap/server key | Tidak muncul di HTML/CSV |
| 14 | Dashboard | User count menurut role | Cocok dengan DB |
| 15 | Dashboard | Donasi pending/gagal | Tidak menambah dana terverifikasi |
| 16 | Dashboard | Grafik donasi 12 bulan | 12 titik, bulan kosong nol |
| 17 | Dashboard | Mitra A dan B punya Campaign | Data tidak tercampur |
| 17a | Dashboard | Uang pending/gagal dan barang menunggu | Tiga angka terpisah, link Monitoring tepat |
| 18 | Chat | Donatur mengirim, Mitra membalas | Pesan dua arah tersimpan |
| 19 | Chat | Pesan belum dibaca | Badge count muncul |
| 20 | Chat | Penerima membaca pesan | `read_at` pengirim lawan terisi |
| 21 | Chat | Donatur A akses percakapan Donatur B | 403 |
| 22 | Chat | Mitra A akses percakapan Mitra B | 403 |
| 23 | Chat | Polling pesan | `last_id` berubah, isi aman di-escape |
| 24 | Approval | Approve Mitra | Status approved, notification Queue DONE |
| 25 | Approval | Reject Mitra | Status rejected, alasan masuk notifikasi |
| 26 | Approval | Approve Campaign | Status aktif, notifikasi owner |
| 27 | Approval | Reject Campaign | Status ditolak, notifikasi berisi alasan |
| 28 | Approval | Kirim email via SMTP test | Inbox Mailtrap berisi email sebenarnya |

**Status awal seluruh skenario di paket ini:** belum dijalankan pada mesin lokal terbaru. Pengujian manual Approval sebelumnya pernah berhasil memakai Mail Log, tetapi regresi terhadap `main` terbaru belum dijalankan.
