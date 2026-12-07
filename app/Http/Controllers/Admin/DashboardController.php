<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\User;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        $totalDonatur = User::where('role', 'donatur')->count();
        $totalPenerima = User::where('role', 'penerima')->count();

        // Pending/failed transactions are not verified funds.
        $totalDana = Donation::query()
            ->where('jenis', 'uang')
            ->where('status', 'terverifikasi')
            ->sum('nominal');

        $totalCampaignAktif = Campaign::where('status', 'aktif')->count();
        $totalCampaignPending = Campaign::where('status', 'pending_approval')->count();

        // Only verified money, grouped by year and month.
        $dataBulanan = Donation::query()
            ->selectRaw('YEAR(created_at) AS tahun, MONTH(created_at) AS bulan, SUM(nominal) AS total')
            ->where('jenis', 'uang')
            ->where('status', 'terverifikasi')
            ->where('created_at', '>=', now()->startOfMonth()->subMonths(11))
            ->groupByRaw('YEAR(created_at), MONTH(created_at)')
            ->orderByRaw('YEAR(created_at), MONTH(created_at)')
            ->get()
            ->keyBy(fn ($item) => sprintf('%04d-%02d', $item->tahun, $item->bulan));

        $donasiPerBulan = collect(range(11, 0))->map(function (int $bulanLalu) use ($dataBulanan) {
            $tanggal = now()->startOfMonth()->subMonths($bulanLalu);
            $key = $tanggal->format('Y-m');

            return (object) [
                'label' => $tanggal->format('m/Y'),
                'total' => (float) ($dataBulanan->get($key)?->total ?? 0),
            ];
        });

        $jumlahDonasiUangPending = Donation::where('jenis', 'uang')
            ->where('status', 'menunggu_pembayaran')->count();
        $jumlahDonasiUangGagal = Donation::where('jenis', 'uang')
            ->where('status', 'gagal')->count();
        $jumlahDonasiBarangMenunggu = Donation::where('jenis', 'barang')
            ->where('status', 'menunggu_konfirmasi')->count();

        // Count verified goods donation records, not total item units.
        // Different campaigns can use pcs, paket, dus, etc.
        $jumlahDonasiBarangTerverifikasi = Donation::query()
            ->where('jenis', 'barang')
            ->whereIn('status', ['terverifikasi', 'diterima'])
            ->count();

        // Grafik barang: transaksi terverifikasi berdasarkan bulan konfirmasi.
        // COALESCE menangani transaksi lama tanpa tanggal_diterima.
        // Jangan jumlahkan paket/pcs dari campaign dengan satuan berbeda.
        $barangBulanan = Donation::query()
            ->selectRaw('YEAR(COALESCE(tanggal_diterima, created_at)) AS tahun, MONTH(COALESCE(tanggal_diterima, created_at)) AS bulan, COUNT(*) AS total')
            ->where('jenis', 'barang')
            ->whereIn('status', ['terverifikasi', 'diterima'])
            ->whereRaw('COALESCE(tanggal_diterima, created_at) >= ?', [now()->startOfMonth()->subMonths(11)])
            ->groupByRaw('YEAR(COALESCE(tanggal_diterima, created_at)), MONTH(COALESCE(tanggal_diterima, created_at))')
            ->orderByRaw('YEAR(COALESCE(tanggal_diterima, created_at)), MONTH(COALESCE(tanggal_diterima, created_at))')
            ->get()
            ->keyBy(fn ($item) => sprintf('%04d-%02d', $item->tahun, $item->bulan));

        $donasiBarangPerBulan = collect(range(11, 0))->map(function (int $bulanLalu) use ($barangBulanan) {
            $tanggal = now()->startOfMonth()->subMonths($bulanLalu);

            return (object) [
                'label' => $tanggal->format('m/Y'),
                'total' => (int) ($barangBulanan->get($tanggal->format('Y-m'))?->total ?? 0),
            ];
        });
        $maksGrafikBarang = max(1, (int) $donasiBarangPerBulan->max('total'));
        $maksGrafik = max(1, (float) $donasiPerBulan->max('total'));

        return view('admin.dashboard', compact(
            'totalDonatur',
            'totalPenerima',
            'totalDana',
            'totalCampaignAktif',
            'totalCampaignPending',
            'donasiPerBulan',
            'maksGrafik',
            'jumlahDonasiUangPending',
            'jumlahDonasiUangGagal',
            'jumlahDonasiBarangMenunggu',
            'jumlahDonasiBarangTerverifikasi',
            'donasiBarangPerBulan',
            'maksGrafikBarang',
        ));
    }
}
