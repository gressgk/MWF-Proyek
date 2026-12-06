<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\MonitoringDonationQuery;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Exports only filtered data already available in the admin monitor.
 * No provider credentials, token, secret, or raw webhook payloads are included.
 */
class MonitoringExportController extends Controller
{
    public function export(Request $request): StreamedResponse
    {
        abort_unless(getAuthUser() && getAuthUser()->role === 'admin', 403);
        $filters = MonitoringDonationQuery::validatedFilters($request);

        $filename = 'wecare-monitoring-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($filters): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                throw new \RuntimeException('Unable to start CSV export.');
            }

            // UTF-8 BOM helps Excel display Indonesian text correctly.
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, [
                'ID Donasi', 'Tanggal', 'Campaign', 'Donatur (internal)',
                'Anonim', 'Jenis', 'Nominal (IDR)', 'Jumlah Barang', 'Nama Barang',
                'Status WeCare', 'Order ID', 'Status Pembayaran',
                'Status Webhook', 'Fraud Status', 'Terakhir Diproses',
            ], ',', '"', '');

            MonitoringDonationQuery::query($filters)
                ->orderBy('id')
                ->chunkById(300, function ($items) use ($stream): void {
                    foreach ($items as $item) {
                        fputcsv($stream, [
                            (int) $item->id,
                            $item->created_at?->format('Y-m-d H:i:s') ?? '',
                            self::safeText($item->Campaign?->judul),
                            self::safeText($item->Donatur?->name),
                            $item->is_anonim ? 'Ya' : 'Tidak',
                            $item->jenis,
                            $item->jenis === 'uang' ? number_format((float) $item->nominal, 2, '.', '') : '',
                            $item->jenis === 'barang' ? (int) $item->jumlah_barang : '',
                            self::safeText($item->nama_barang),
                            self::safeText($item->status),
                            self::safeText($item->order_id),
                            self::safeText($item->payment_status_detail),
                            self::safeText($item->webhook_transaction_status),
                            self::safeText($item->webhook_fraud_status),
                            $item->webhook_processed_at ? (string) $item->webhook_processed_at : '',
                        ], ',', '"', '');
                    }
                });

            fclose($stream);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Neutralize spreadsheet formula injection from user-controlled fields. */
    private static function safeText(?string $value): string
    {
        $value = str_replace(["\r", "\n", "\t"], ' ', $value ?? '');
        if (preg_match('/^\s*[=+\-@]/u', $value)) {
            return "'" . $value;
        }

        return $value;
    }
}
