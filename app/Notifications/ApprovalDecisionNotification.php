<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use InvalidArgumentException;

/**
 * Notifikasi email untuk keputusan Admin tentang Mitra/Campaign.
 * Hanya memakai kanal mail; tidak membuat notifikasi database/bell baru.
 */
class ApprovalDecisionNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $jenis,
        public bool $disetujui,
        public ?string $judulCampaign = null,
        public ?string $alasanPenolakan = null,
    ) {
        if (!in_array($jenis, ['mitra', 'campaign'], true)) {
            throw new InvalidArgumentException('Jenis notifikasi approval tidak dikenal.');
        }

        // Job notifikasi tidak diproses sebelum transaksi DB pemanggil di-commit.
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $nama = trim((string) ($notifiable->name ?? 'Pengguna'));
        $nama = $nama !== '' ? $nama : 'Pengguna';

        if ($this->jenis === 'mitra') {
            $subject = $this->disetujui
                ? 'Verifikasi Mitra Disetujui - WeCare'
                : 'Verifikasi Mitra Ditolak - WeCare';
            $pesan = $this->disetujui
                ? 'Pendaftaran Mitra Anda sudah disetujui. Anda dapat melanjutkan pengelolaan campaign sesuai ketentuan WeCare.'
                : 'Pendaftaran Mitra Anda belum dapat disetujui.';
        } else {
            $subject = $this->disetujui
                ? 'Campaign Disetujui - WeCare'
                : 'Campaign Ditolak - WeCare';
            $pesan = $this->disetujui
                ? 'Campaign Anda telah disetujui dan berstatus aktif.'
                : 'Campaign Anda belum dapat disetujui.';
        }

        $mail = (new MailMessage())
            ->subject($subject)
            ->greeting('Halo, ' . $nama . '!');

        if ($this->jenis === 'campaign' && $this->judulCampaign !== null) {
            // Alur email bersifat teks; menghindari menyisipkan markup HTML mentah.
            $mail->line('Campaign: ' . trim(strip_tags($this->judulCampaign)));
        }

        $mail->line($pesan);

        if (!$this->disetujui && $this->alasanPenolakan !== null) {
            $alasan = trim(strip_tags($this->alasanPenolakan));
            if ($alasan !== '') {
                $mail->line('Alasan penolakan: ' . $alasan);
            }
        }

        return $mail
            ->line('Silakan masuk ke WeCare untuk melihat informasi terbaru pada akun Anda.')
            ->salutation('Tim WeCare');
    }
}
