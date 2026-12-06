# Review GitHub MWF-Proyek — 6 Desember 2026

Acuan: `gressgk/MWF-Proyek`, branch `main`, commit `7175e79dec5b42c7d4f1b91cea9aec7b186c110f`, tanggal commit 5 Desember 2026. Repo dapat berubah setelah paket dibuat.

## Kontribusi yang sudah masuk

| Peran | Perubahan yang teramati | Status GitHub |
|---|---|---|
| Dashboard / Monitoring / Chat / Approval | Dashboard, Chat, notifikasi approval | PR #266, #267, #272 merged |
| Grace | Broadcast, pengelolaan user, reminder H-1, preferensi notifikasi | PR #274 merged |
| Edo | Sinkronisasi recurring, kelayakan reminder, event pembayaran terverifikasi | PR #273 merged |
| Anastasia | QR setelah campaign di-approve, preview admin, detail dan PDF | Commit `7175e79` di main |

## Status pekerjaan yang masih butuh bukti

- Issue #184: detail transaksi Midtrans di Monitoring Admin — paket ini menambahkan rincian status tersimpan, **bukan API call status Midtrans live**.
- Issue #237: uji Chat per campaign, unread, akses partisipan, cross-role — tes tambahan disertakan.
- Issue #238: uji Dashboard Admin/Mitra, Monitoring, kategori, user, broadcast — paket hanya mencakup modul Dashboard dan Monitoring.
- Issue #239: catat bug dan uji ulang.
- Issue #255–#258: sinkronisasi migration, factory, seeder; perlu koordinasi tim.
- Issue #259–#262: demo, laporan, slide kelompok.

**Perlu diperhatikan:** banyak Issue masih berstatus Open meskipun kode ada di `main`. Status implementasi, hasil test, dan status Issue adalah tiga informasi terpisah. Jangan menutup Issue tanpa bukti dan review owner.
