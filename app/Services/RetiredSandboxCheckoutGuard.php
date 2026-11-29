<?php

namespace App\Services;

use App\Models\Donation;
use Illuminate\Http\Request;

/**
 * RetiredSandboxCheckoutGuard — Penjaga permanen tanpa status konfigurasi untuk menolak
 * permintaan atau aktivasi tertunda yang menggunakan identitas pengujian E5.6 yang telah dipensiunkan.
 */
class RetiredSandboxCheckoutGuard
{
    public const RESERVED_KEY_PREFIX = 'e56sbx-';

    public const LEGACY_QUERY_FLAG = 'e56_sandbox_test';

    public const LEGACY_CONSENT_FIELD = 'e56_sandbox_consent';

    public const BLOCKED_PAYMENT_STATUS_DETAIL = 'e56_sandbox_override_authorization_blocked';

    public const RETIRED_REASON = 'e56_sandbox_override_retired';

    public function normalizeBaseCheckoutKey(mixed $rawKey): ?string
    {
        if (!is_string($rawKey)) {
            return null;
        }

        $trimmed = trim($rawKey);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with(strtolower($trimmed), 'init_')) {
            $trimmed = substr($trimmed, 5);
        }

        $trimmed = trim($trimmed);

        return $trimmed !== '' ? $trimmed : null;
    }

    public function isRetiredKey(mixed $rawKey): bool
    {
        $baseKey = $this->normalizeBaseCheckoutKey($rawKey);
        if ($baseKey === null) {
            return false;
        }

        return str_starts_with(strtolower($baseKey), self::RESERVED_KEY_PREFIX);
    }

    public function hasRetiredQueryIntent(Request $request): bool
    {
        return $request->query->has(self::LEGACY_QUERY_FLAG)
            || $request->exists(self::LEGACY_QUERY_FLAG);
    }

    public function hasRetiredCheckoutSubmission(Request $request): bool
    {
        if ($this->hasRetiredQueryIntent($request)) {
            return true;
        }

        if ($this->isRetiredKey($request->input('idempotency_key'))) {
            return true;
        }

        return $request->exists(self::LEGACY_CONSENT_FIELD);
    }

    public function isRetiredDonation(Donation $donation): bool
    {
        if ($donation->payment_status_detail === self::BLOCKED_PAYMENT_STATUS_DETAIL) {
            return true;
        }

        return $this->isRetiredKey($donation->idempotency_key ?? null);
    }

    public function blockedViewMessage(): string
    {
        return 'Mode pengujian jadwal Sandbox E5.6 telah dipensiunkan permanen dan tidak lagi tersedia. Gunakan halaman donasi reguler secara eksplisit.';
    }

    public function blockedPostMessage(): string
    {
        return 'Kunci atau persetujuan pengujian Sandbox E5.6 telah dipensiunkan permanen dan tidak dapat diproses maupun dialihkan ke checkout reguler.';
    }

    public function blockedActivationMessage(): string
    {
        return 'Aktivasi langganan untuk identitas pengujian Sandbox E5.6 yang telah dipensiunkan diblokir permanen tanpa pengalihan ke langganan reguler; pembayaran awal yang sudah terverifikasi tetap aman.';
    }
}
