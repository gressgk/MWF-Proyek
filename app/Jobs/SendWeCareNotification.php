<?php

namespace App\Jobs;

use App\Mail\WeCareNotificationMail;
use App\Models\Campaign;
use App\Models\User;
use App\Services\RecurringReminderEligibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendWeCareNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(
        public string $identity
    ) {}

    public function handle(
        RecurringReminderEligibilityService $reminderService
    ): void {
        $notification = DB::table('notification_dispatches')->where('identity', $this->identity)->first();

        if (!$notification || $notification->status !== 'pending') {
            return;
        }

        $payload = json_decode(
            $notification->payload,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        // Periksa penerima
        $user = User::find($notification->user_id);

        if (!$user || !filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            $this->skip('Penerima tidak tersedia.');
            return;
        }

        $nama = $user->name;
        $campaignId = $payload['campaign_id'];

        $campaign = Campaign::find($campaignId);
        $judulCampaign = $campaign?->judul ?? 'Campaign WeCare';

        $nominal = 'Rp' . number_format(
            (int) $payload['amount_idr'],
            0,
            ',',
            '.'
        );

        // Siapkan email
        if ($notification->type === 'recurring_reminder') {
            $preferensi = DB::table('notification_preferences')
                ->where('user_id', $user->id)
                ->first();

            if ($preferensi && !$preferensi->email_reminder_rutin) {
                $this->skip('Pengingat email dinonaktifkan.');
                return;
            }

            // Cek ulang jadwal dari service Edo
            $hasil = $reminderService->revalidateTarget(
                (int) $payload['local_subscription_id'],
                $payload['target_execution_utc'],
                now()->utc()
            );

            if (!$hasil['eligible']) {
                $this->skip('Jadwal reminder sudah tidak valid.');
                return;
            }

            $subject = 'Pengingat Donasi Rutin Besok - WeCare';

            $judul = 'Pengingat Donasi Rutin';

            $pesan = [
                'Halo, ' . $nama . '!',
                'Ini pengingat bahwa donasi rutin Anda dijadwalkan besok.',
                'Campaign: ' . $judulCampaign,
                'Nominal: ' . $nominal,
                'Frekuensi: ' . ucfirst($payload['frequency']),
                'Jadwal: ' . $hasil['display_wib'],
                'Pastikan metode pembayaran Anda siap digunakan.',
            ];
        } elseif ($notification->type === 'payment_confirmation') {
            $jenis = match ($payload['payment_kind']) {
                'one_time' => 'Donasi Sekali',
                'recurring_initial' => 'Pembayaran Awal Donasi Rutin',
                'recurring_cycle' => 'Pembayaran Donasi Rutin',
            };

            $waktu = CarbonImmutable::parse(
                $payload['verified_at_utc'],
                'UTC'
            )->setTimezone('Asia/Jakarta')
                ->format('d M Y H:i') . ' WIB';

            $subject = 'Konfirmasi Pembayaran Donasi - WeCare';

            $judul = 'Pembayaran Donasi Berhasil';

            $pesan = [
                'Halo, ' . $nama . '!',
                'Pembayaran donasi Anda telah berhasil diverifikasi.',
                'Jenis: ' . $jenis,
                'Campaign: ' . $judulCampaign,
                'Nominal: ' . $nominal,
                'Waktu Pembayaran: ' . $waktu,
                'ID Donasi: ' . $payload['donation_id'],
                'Terima kasih atas kepedulian Anda.',
            ];
        } else {
            $this->skip('Jenis notifikasi tidak dikenal.');
            return;
        }

        // Ambil hak proses satu kali
        $claimed = DB::table('notification_dispatches')
            ->where('identity', $this->identity)
            ->where('status', 'pending')
            ->update([
                'status' => 'processing',
                'processing_at' => now(),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return;
        }

        // Kirim email
        try {
            Mail::to($user->email)->send(
                new WeCareNotificationMail($subject, $judul, $pesan)
            );

            DB::table('notification_dispatches')
                ->where('identity', $this->identity)
                ->where('status', 'processing')
                ->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                    'error' => null,
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $e) {
            report($e);

            DB::table('notification_dispatches')
                ->where('identity', $this->identity)
                ->where('status', 'processing')
                ->update([
                    'status' => 'ambiguous',
                    'error' => 'Pengiriman perlu diperiksa.',
                    'updated_at' => now(),
                ]);
        }
    }

    // Tandai notifikasi dilewati
    private function skip(string $reason): void
    {
        DB::table('notification_dispatches')
            ->where('identity', $this->identity)
            ->where('status', 'pending')
            ->update([
                'status' => 'skipped',
                'error' => $reason,
                'updated_at' => now(),
            ]);
    }
}
