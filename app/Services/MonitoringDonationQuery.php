<?php

namespace App\Services;

use App\Models\Donation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Validated, read-only filters shared by Admin Monitoring and CSV export.
 * This service never updates payment, webhook or donation state.
 */
final class MonitoringDonationQuery
{
    public static function validatedFilters(Request $request): array
    {
        $endDateRules = ['nullable', 'date_format:Y-m-d'];
        if ($request->filled('tanggal_dari')) {
            $endDateRules[] = 'after_or_equal:tanggal_dari';
        }

        return $request->validate([
            'jenis' => ['nullable', 'in:uang,barang'],
            'status' => ['nullable', 'in:menunggu_pembayaran,menunggu_konfirmasi,terverifikasi,diterima,gagal'],
            'cari' => ['nullable', 'string', 'max:100'],
            'tanggal_dari' => ['nullable', 'date_format:Y-m-d'],
            'tanggal_sampai' => $endDateRules,
        ]);
    }

    /** @return Builder<Donation> */
    public static function query(array $filters): Builder
    {
        return Donation::query()
            ->with(['Campaign', 'Donatur', 'Shipment'])
            ->when($filters['jenis'] ?? null, fn (Builder $query, $jenis) => $query->where('jenis', $jenis))
            ->when($filters['status'] ?? null, fn (Builder $query, $status) => $query->where('status', $status))
            ->when($filters['tanggal_dari'] ?? null, fn (Builder $query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['tanggal_sampai'] ?? null, fn (Builder $query, $date) => $query->whereDate('created_at', '<=', $date))
            ->when($filters['cari'] ?? null, function (Builder $query, $search) {
                $query->where(function (Builder $subQuery) use ($search) {
                    $subQuery->whereHas('Campaign', fn (Builder $campaign) => $campaign->where('judul', 'like', "%{$search}%"))
                        ->orWhereHas('Donatur', fn (Builder $donatur) => $donatur->where('name', 'like', "%{$search}%"))
                        ->orWhere('order_id', 'like', "%{$search}%");
                });
            });
    }
}
