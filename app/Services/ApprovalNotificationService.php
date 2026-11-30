<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\User;
use App\Notifications\ApprovalDecisionNotification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Memasukkan email notifikasi hasil keputusan Admin ke Queue.
 * Tidak mengubah status Mitra/Campaign: status tetap di-controller owner.
 */
class ApprovalNotificationService
{
    public function sendMitra(User $mitra, bool $disetujui, ?string $alasan = null): bool
    {
        if ($mitra->role !== 'penerima') {
            return false;
        }

        return $this->notify(
            $mitra,
            new ApprovalDecisionNotification('mitra', $disetujui, null, $alasan),
        );
    }

    public function sendCampaign(Campaign $campaign, bool $disetujui, ?string $alasan = null): bool
    {
        // Campaign.Penerima pada kode WeCare adalah relasi ke User pemilik Campaign.
        $pemilik = $campaign->Penerima;

        return $this->notify(
            $pemilik,
            new ApprovalDecisionNotification('campaign', $disetujui, $campaign->judul, $alasan),
        );
    }

    private function notify(?User $penerima, ApprovalDecisionNotification $notification): bool
    {
        if (!$penerima || !filter_var($penerima->email, FILTER_VALIDATE_EMAIL)) {
            Log::warning('WeCare approval email skipped: recipient unavailable or invalid.');
            return false;
        }

        try {
            // Notification implements ShouldQueue. Pada koneksi database,
            // job masuk tabel jobs dan dikirim oleh php artisan queue:work.
            $penerima->notify($notification);
            return true;
        } catch (Throwable $e) {
            // Keputusan approval sudah tersimpan. Jangan memberikan kesan
            // bahwa status gagal hanya karena layanan email sedang error.
            report($e);
            return false;
        }
    }
}
