<?php

namespace App\Services;

use App\Jobs\SendWeCareNotification;
use Illuminate\Support\Facades\DB;

class NotificationDispatchService
{
    private int $maxQueueAttempts = 5;

    // Catat notifikasi
    public function enqueue(
        string $identity,
        string $type,
        int $userId,
        array $payload
    ): void {
        DB::table('notification_dispatches')->insertOrIgnore([
            'identity' => $identity,
            'type' => $type,
            'user_id' => $userId,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'queue_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->dispatchPending($identity);
    }

    // Masukkan job ke Queue
    public function dispatchPending(string $identity): void
    {
        $now = now();

        $updated = DB::table('notification_dispatches')
            ->where('identity', $identity)
            ->where('status', 'pending')
            ->where('queue_attempts', '<', $this->maxQueueAttempts)
            ->where(function ($query) use ($now) {
                $query->whereNull('last_queued_at')
                    ->orWhere(
                        'last_queued_at',
                        '<=',
                        $now->copy()->subMinutes(5)
                    );
            })
            ->update([
                'queue_attempts' => DB::raw('queue_attempts + 1'),
                'last_queued_at' => $now,
                'updated_at' => $now,
            ]);

        if ($updated !== 1) {
            return;
        }

        SendWeCareNotification::dispatch($identity)
            ->onQueue('notifications');
    }

    // Pulihkan notifikasi pending
    public function recoverPending(): void
    {
        DB::table('notification_dispatches')
            ->where('status', 'pending')
            ->where('created_at', '<=', now()->subMinute())
            ->orderBy('id')
            ->chunkById(100, function ($rows) {
                foreach ($rows as $row) {
                    try {
                        $this->dispatchPending($row->identity);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });
    }

    // Tandai proses yang terlalu lama
    public function markStaleProcessing(): void
    {
        DB::table('notification_dispatches')
            ->where('status', 'processing')
            ->where('processing_at', '<=', now()->subMinutes(10))
            ->update([
                'status' => 'ambiguous',
                'error' => 'Proses terhenti atau terlalu lama. Perlu diperiksa.',
                'updated_at' => now(),
            ]);
    }
}
