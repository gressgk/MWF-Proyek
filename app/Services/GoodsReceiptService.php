<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Coordinates atomic, idempotent physical goods receipt confirmation by the
 * authorized campaign recipient.
 *
 * Lock order: Donation (withTrashed) -> Campaign (withTrashed).
 * Never acquires a Shipment lock and never mutates shipment, payment, or
 * notification records.
 */
class GoodsReceiptService
{
    public const STATUS_PENDING = 'menunggu_konfirmasi';

    public const STATUS_CONFIRMED = 'diterima';

    public const LEGACY_CONFIRMED_STATUS = 'terverifikasi';

    public const MAX_UNSIGNED_INT = 4294967295;

    /**
     * Confirm physical receipt of a goods donation atomically and idempotently.
     *
     * @return array{
     *   outcome: 'confirmed'|'already_confirmed',
     *   donation_id: int,
     *   campaign_id: int,
     *   status: string,
     *   tanggal_diterima: ?string,
     *   credited_quantity: int
     * }
     */
    public function confirmPhysicalReceipt(int $donationId, User $actor): array
    {
        return DB::transaction(function () use ($donationId, $actor): array {
            /** @var Donation|null $lockedDonation */
            $lockedDonation = Donation::withTrashed()
                ->whereKey($donationId)
                ->lockForUpdate()
                ->first();

            if ($lockedDonation === null || $lockedDonation->trashed()) {
                abort(404);
            }

            /** @var Campaign|null $lockedCampaign */
            $lockedCampaign = Campaign::withTrashed()
                ->whereKey($lockedDonation->campaign_id)
                ->lockForUpdate()
                ->first();

            if ($lockedCampaign === null || $lockedCampaign->trashed()) {
                abort(404);
            }

            // Revalidate ownership and policy against fresh locked state, never stale route models.
            $lockedDonation->setRelation('Campaign', $lockedCampaign);
            $authorized = $actor->isPenerima()
                && (int) $lockedCampaign->user_id === (int) $actor->id
                && $lockedDonation->jenis === 'barang'
                && (int) $lockedDonation->campaign_id === (int) $lockedCampaign->id
                && Gate::forUser($actor)->allows('konfirmasiDiterima', $lockedDonation);

            if (!$authorized) {
                abort(403);
            }

            $currentStatus = (string) $lockedDonation->status;
            if (in_array($currentStatus, [self::STATUS_CONFIRMED, self::LEGACY_CONFIRMED_STATUS], true)) {
                $existingReceivedAt = $lockedDonation->getRawOriginal('tanggal_diterima');

                return [
                    'outcome' => 'already_confirmed',
                    'donation_id' => (int) $lockedDonation->id,
                    'campaign_id' => (int) $lockedCampaign->id,
                    'status' => $currentStatus,
                    'tanggal_diterima' => is_string($existingReceivedAt) ? $existingReceivedAt : null,
                    'credited_quantity' => 0,
                ];
            }

            if ($currentStatus !== self::STATUS_PENDING) {
                abort(422, 'Status donasi barang tidak dapat dikonfirmasi.');
            }

            if ($lockedDonation->getRawOriginal('tanggal_diterima') !== null) {
                abort(422, 'Donasi barang memiliki tanggal penerimaan yang tidak konsisten.');
            }

            $quantity = $this->parseStrictPositiveUnsignedInt($lockedDonation->getRawOriginal('jumlah_barang'));
            if ($quantity === null) {
                abort(422, 'Jumlah barang donasi tidak valid.');
            }

            $currentCollected = $this->parseStrictNonNegativeUnsignedInt($lockedCampaign->getRawOriginal('terkumpul_barang'));
            if ($currentCollected === null || $quantity > (self::MAX_UNSIGNED_INT - $currentCollected)) {
                abort(422, 'Akumulasi jumlah barang campaign melebihi batas yang didukung.');
            }

            $confirmedAtUtc = now('UTC')->format('Y-m-d H:i:s');

            $updatedDonations = DB::table('donations')
                ->where('id', $lockedDonation->id)
                ->where('campaign_id', $lockedCampaign->id)
                ->where('jenis', 'barang')
                ->where('status', self::STATUS_PENDING)
                ->whereNull('tanggal_diterima')
                ->whereNull('deleted_at')
                ->update([
                    'status' => self::STATUS_CONFIRMED,
                    'tanggal_diterima' => $confirmedAtUtc,
                    'updated_at' => $confirmedAtUtc,
                ]);

            if ($updatedDonations !== 1) {
                throw new \RuntimeException('Atomic goods donation receipt transition affected unexpected row count.');
            }

            $updatedCampaigns = DB::table('campaigns')
                ->where('id', $lockedCampaign->id)
                ->whereNull('deleted_at')
                ->where('terkumpul_barang', '<=', self::MAX_UNSIGNED_INT - $quantity)
                ->increment('terkumpul_barang', $quantity, [
                    'updated_at' => $confirmedAtUtc,
                ]);

            if ($updatedCampaigns !== 1) {
                throw new \RuntimeException('Atomic campaign goods increment affected unexpected row count.');
            }

            return [
                'outcome' => 'confirmed',
                'donation_id' => (int) $lockedDonation->id,
                'campaign_id' => (int) $lockedCampaign->id,
                'status' => self::STATUS_CONFIRMED,
                'tanggal_diterima' => $confirmedAtUtc,
                'credited_quantity' => $quantity,
            ];
        });
    }

    private function parseStrictPositiveUnsignedInt(mixed $value): ?int
    {
        $parsed = $this->parseStrictNonNegativeUnsignedInt($value);
        if ($parsed === null || $parsed < 1) {
            return null;
        }

        return $parsed;
    }

    private function parseStrictNonNegativeUnsignedInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return ($value >= 0 && $value <= self::MAX_UNSIGNED_INT) ? $value : null;
        }

        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) !== 1) {
            return null;
        }

        if (strlen($value) > 10 || (strlen($value) === 10 && strcmp($value, (string) self::MAX_UNSIGNED_INT) > 0)) {
            return null;
        }

        return (int) $value;
    }
}
