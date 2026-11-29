<?php

namespace App\Services;

use App\Models\Donation;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Collection;

class SubscriptionLifecycleService
{
    protected const MAX_STATUS_API_LINKAGE_LOOKUPS = 3;

    public function __construct(
        protected MidtransPaymentService $midtrans,
        protected SubscriptionScheduleService $scheduleService
    ) {}

    /**
     * Memvalidasi integer non-negatif secara ketat tanpa menganggap null, bool, float, atau string tidak baku sebagai angka.
     */
    public function parseStrictNonNegativeInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Memeriksa konsistensi payment_type antara subscription lokal dan respons provider.
     */
    public function isProviderPaymentTypeConsistent(Subscription $subscription, array $remote): bool
    {
        $localPaymentType = strtolower(trim((string) $subscription->payment_type));
        if ($localPaymentType === '') {
            return false;
        }

        $remotePaymentType = $remote['payment_type'] ?? null;
        if (!is_string($remotePaymentType) || trim($remotePaymentType) === '') {
            return false;
        }

        return strtolower(trim($remotePaymentType)) === $localPaymentType;
    }

    /**
     * Mengevaluasi apakah respons Get Subscription provider membuktikan penyelesaian alami kontrak finite E5.6
     * (status=inactive, schedule.max_interval=0, schedule.current_interval=1, retry_schedule.max_interval=0).
     *
     * @return array{
     *     eligible: bool,
     *     reason: string,
     *     current_interval?: int,
     *     max_interval?: int,
     *     retry_max_interval?: int
     * }
     */
    public function evaluateFiniteCompletionContract(
        Subscription $subscription,
        array $remote,
        string $normalizedProviderStatus
    ): array {
        if ($normalizedProviderStatus !== 'inactive') {
            return ['eligible' => false, 'reason' => 'provider_status_not_inactive'];
        }

        if ($subscription->user_id === null || $subscription->campaign_id === null) {
            return ['eligible' => false, 'reason' => 'missing_local_donor_or_campaign'];
        }

        if (!$this->isProviderPaymentTypeConsistent($subscription, $remote)) {
            return ['eligible' => false, 'reason' => 'payment_type_mismatch'];
        }

        $schedule = $remote['schedule'] ?? null;
        if (!is_array($schedule)) {
            return ['eligible' => false, 'reason' => 'missing_schedule'];
        }

        if (!array_key_exists('max_interval', $schedule)) {
            return ['eligible' => false, 'reason' => 'missing_schedule_max_interval'];
        }

        $maxInterval = $this->parseStrictNonNegativeInt($schedule['max_interval']);
        if ($maxInterval === null) {
            return ['eligible' => false, 'reason' => 'invalid_schedule_max_interval'];
        }

        if ($maxInterval !== 0) {
            return ['eligible' => false, 'reason' => 'unsupported_non_zero_max_interval'];
        }

        if (!array_key_exists('current_interval', $schedule)) {
            return ['eligible' => false, 'reason' => 'missing_current_interval'];
        }

        $currentInterval = $this->parseStrictNonNegativeInt($schedule['current_interval']);
        if ($currentInterval === null) {
            return ['eligible' => false, 'reason' => 'invalid_current_interval'];
        }

        if ($currentInterval !== 1) {
            return ['eligible' => false, 'reason' => 'unsupported_current_interval'];
        }

        $retrySchedule = $remote['retry_schedule'] ?? null;
        if (!is_array($retrySchedule) || !array_key_exists('max_interval', $retrySchedule)) {
            return ['eligible' => false, 'reason' => 'missing_retry_schedule_max_interval'];
        }

        $retryMaxInterval = $this->parseStrictNonNegativeInt($retrySchedule['max_interval']);
        if ($retryMaxInterval === null) {
            return ['eligible' => false, 'reason' => 'invalid_retry_schedule_max_interval'];
        }

        if ($retryMaxInterval !== 0) {
            return ['eligible' => false, 'reason' => 'unsupported_non_zero_retry_max_interval'];
        }

        return [
            'eligible' => true,
            'reason' => 'verified_finite_schedule_completed',
            'current_interval' => $currentInterval,
            'max_interval' => $maxInterval,
            'retry_max_interval' => $retryMaxInterval,
        ];
    }

    /**
     * Mengambil donasi recurring terverifikasi milik subscription ini dengan kecocokan donor, campaign, dan nominal eksak.
     *
     * @return Collection<int, Donation>
     */
    public function findVerifiedLocalRecurringDonations(Subscription $subscription): Collection
    {
        if (
            !is_string($subscription->subscription_id)
            || trim($subscription->subscription_id) === ''
            || $subscription->user_id === null
            || $subscription->campaign_id === null
        ) {
            return new Collection();
        }

        $candidates = Donation::where('subscription_id', $subscription->subscription_id)
            ->where('user_id', $subscription->user_id)
            ->where('campaign_id', $subscription->campaign_id)
            ->where('is_recurring', true)
            ->where('status', 'terverifikasi')
            ->orderByDesc('id')
            ->get();

        return $candidates->filter(
            fn (Donation $donation): bool => $this->midtrans->isExactAmountMatch($donation->nominal, $subscription->nominal)
        )->values();
    }

    /**
     * Mengekstrak identitas transaksi terlinked secara ketat dari payload Get Subscription.
     *
     * @return array{
     *     ids: list<string>,
     *     structured: list<array{generic_id: ?string, transaction_id: ?string, order_id: ?string}>
     * }
     */
    public function extractLinkedTransactionIdentifiers(array $remote): array
    {
        $ids = [];
        $structured = [];

        if (isset($remote['transaction_ids']) && is_array($remote['transaction_ids'])) {
            foreach ($remote['transaction_ids'] as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    $ids[] = trim($entry);
                }
            }
        }

        if (isset($remote['transactions']) && is_array($remote['transactions'])) {
            foreach ($remote['transactions'] as $tx) {
                if (is_string($tx) && trim($tx) !== '') {
                    $ids[] = trim($tx);
                    continue;
                }

                if (!is_array($tx)) {
                    continue;
                }

                $orderId = is_string($tx['order_id'] ?? null) && trim($tx['order_id']) !== ''
                    ? trim($tx['order_id'])
                    : null;
                $txId = is_string($tx['transaction_id'] ?? null) && trim($tx['transaction_id']) !== ''
                    ? trim($tx['transaction_id'])
                    : null;
                $genericId = is_string($tx['id'] ?? null) && trim($tx['id']) !== ''
                    ? trim($tx['id'])
                    : null;

                foreach ([$genericId, $txId, $orderId] as $candidate) {
                    if ($candidate !== null) {
                        $ids[] = $candidate;
                    }
                }

                if ($orderId !== null || $txId !== null || $genericId !== null) {
                    $structured[] = [
                        'generic_id' => $genericId,
                        'transaction_id' => $txId,
                        'order_id' => $orderId,
                    ];
                }
            }
        }

        return [
            'ids' => array_values(array_unique($ids)),
            'structured' => $structured,
        ];
    }

    /**
     * Memverifikasi keterkaitan bukti transaksi provider ke donasi recurring lokal yang sudah terverifikasi.
     *
     * @return array{
     *     linked: bool,
     *     reason?: string,
     *     donation_id?: int,
     *     order_id?: string,
     *     transaction_id?: ?string,
     *     verified_via?: string,
     *     performed_status_api_lookup?: bool
     * }
     */
    public function verifyCompletedTransactionLinkage(
        Subscription $subscription,
        array $remote,
        ?string $verifiedOrderId = null,
        ?string $verifiedTxId = null,
        ?int $verifiedDonationId = null,
        bool $allowStatusApiLookup = false
    ): array {
        $verifiedDonations = $this->findVerifiedLocalRecurringDonations($subscription);
        if ($verifiedDonations->isEmpty()) {
            return [
                'linked' => false,
                'reason' => 'missing_verified_recurring_donation',
                'performed_status_api_lookup' => false,
            ];
        }

        $extracted = $this->extractLinkedTransactionIdentifiers($remote);
        if (empty($extracted['ids'])) {
            return [
                'linked' => false,
                'reason' => 'missing_provider_transaction_linkage',
                'performed_status_api_lookup' => false,
            ];
        }

        $trimmedOrderId = is_string($verifiedOrderId) && trim($verifiedOrderId) !== ''
            ? trim($verifiedOrderId)
            : null;
        $trimmedTxId = is_string($verifiedTxId) && trim($verifiedTxId) !== ''
            ? trim($verifiedTxId)
            : null;

        if ($trimmedOrderId !== null) {
            $matchedDonation = $verifiedDonations->first(function (Donation $donation) use ($trimmedOrderId, $verifiedDonationId): bool {
                if ($verifiedDonationId !== null && (int) $donation->id !== $verifiedDonationId) {
                    return false;
                }

                return $donation->order_id === $trimmedOrderId;
            });

            if ($matchedDonation !== null) {
                $contextIds = array_values(array_filter([$trimmedOrderId, $trimmedTxId], static fn ($v) => $v !== null));
                foreach ($contextIds as $cid) {
                    if (in_array($cid, $extracted['ids'], true)) {
                        return [
                            'linked' => true,
                            'donation_id' => (int) $matchedDonation->id,
                            'order_id' => $matchedDonation->order_id,
                            'transaction_id' => $trimmedTxId,
                            'verified_via' => 'verified_recurring_webhook_context',
                            'performed_status_api_lookup' => false,
                        ];
                    }
                }
            }
        }

        foreach ($verifiedDonations as $donation) {
            if (in_array($donation->order_id, $extracted['ids'], true)) {
                $matchedTxId = null;
                foreach ($extracted['structured'] as $entry) {
                    if ($entry['order_id'] === $donation->order_id) {
                        $matchedTxId = $entry['transaction_id'] ?? $entry['generic_id'];
                        break;
                    }
                }

                return [
                    'linked' => true,
                    'donation_id' => (int) $donation->id,
                    'order_id' => $donation->order_id,
                    'transaction_id' => $matchedTxId,
                    'verified_via' => 'direct_subscription_linkage',
                    'performed_status_api_lookup' => false,
                ];
            }
        }

        if (!$allowStatusApiLookup) {
            return [
                'linked' => false,
                'reason' => 'transaction_linkage_not_matched',
                'performed_status_api_lookup' => false,
            ];
        }

        $donationsByOrderId = $verifiedDonations->keyBy('order_id');
        $candidates = array_slice($extracted['ids'], 0, self::MAX_STATUS_API_LINKAGE_LOOKUPS);
        $lookupPerformed = false;

        foreach ($candidates as $candidateId) {
            $lookupPerformed = true;
            try {
                $remoteStatus = $this->midtrans->checkTransactionStatus($candidateId);
            } catch (\Throwable) {
                continue;
            }

            if (!$this->isVerifiedSettlementStatusResponse($remoteStatus, $subscription)) {
                continue;
            }

            $remoteOrderId = is_string($remoteStatus['order_id'] ?? null) ? trim($remoteStatus['order_id']) : '';
            $remoteTxId = is_string($remoteStatus['transaction_id'] ?? null) ? trim($remoteStatus['transaction_id']) : '';

            $candidateBound = ($remoteTxId !== '' && $remoteTxId === $candidateId)
                || ($remoteOrderId !== '' && $remoteOrderId === $candidateId);

            if (!$candidateBound || $remoteOrderId === '') {
                continue;
            }

            /** @var Donation|null $matchedDonation */
            $matchedDonation = $donationsByOrderId->get($remoteOrderId);
            if ($matchedDonation !== null) {
                return [
                    'linked' => true,
                    'donation_id' => (int) $matchedDonation->id,
                    'order_id' => $matchedDonation->order_id,
                    'transaction_id' => $remoteTxId !== '' ? $remoteTxId : $candidateId,
                    'verified_via' => 'midtrans_transaction_status_api',
                    'performed_status_api_lookup' => $lookupPerformed,
                ];
            }
        }

        return [
            'linked' => false,
            'reason' => 'transaction_status_linkage_unverified',
            'performed_status_api_lookup' => $lookupPerformed,
        ];
    }

    /**
     * Memvalidasi respons Transaction Status API untuk bukti pembayaran siklus recurring yang terverifikasi.
     */
    protected function isVerifiedSettlementStatusResponse(array $remoteStatus, Subscription $subscription): bool
    {
        $statusCode = (string) ($remoteStatus['status_code'] ?? '');
        if ($statusCode !== '200') {
            return false;
        }

        $txStatus = is_string($remoteStatus['transaction_status'] ?? null)
            ? strtolower(trim($remoteStatus['transaction_status']))
            : '';
        $fraudStatus = array_key_exists('fraud_status', $remoteStatus) && $remoteStatus['fraud_status'] !== null
            ? (is_string($remoteStatus['fraud_status']) ? strtolower(trim($remoteStatus['fraud_status'])) : '__invalid__')
            : null;

        $isSettled = ($txStatus === 'settlement')
            || ($txStatus === 'capture' && $fraudStatus === 'accept');
        if (!$isSettled) {
            return false;
        }

        if (!$this->midtrans->isOptionalIdrCurrencyValid($remoteStatus)) {
            return false;
        }

        return $this->midtrans->isExactAmountMatch($remoteStatus['gross_amount'] ?? null, $subscription->nominal);
    }

    /**
     * Membangun metadata lifecycle penyelesaian alami terverifikasi tanpa menimpa namespace historis E5.6/schedule.
     *
     * @param array<string, mixed> $existingMetadata
     * @param array<string, mixed> $remote
     * @param array<string, mixed> $linkage
     * @return array<string, mixed>
     */
    public function buildCompletedLifecycleMetadata(
        array $existingMetadata,
        array $remote,
        array $contract,
        array $linkage
    ): array {
        $metadata = $existingMetadata;
        unset($metadata['management_reconciliation'], $metadata['last_management_operation']);

        $remoteSchedule = is_array($remote['schedule'] ?? null) ? $remote['schedule'] : [];
        $prevParsed = $this->scheduleService->parseMidtransSubscriptionScheduleTimestamp(
            $remoteSchedule['previous_execution_at'] ?? null,
            SubscriptionScheduleService::SOURCE_MIDTRANS_SUBSCRIPTION_GET
        );
        $nextParsed = $this->scheduleService->parseMidtransSubscriptionScheduleTimestamp(
            $remoteSchedule['next_execution_at'] ?? null,
            SubscriptionScheduleService::SOURCE_MIDTRANS_SUBSCRIPTION_GET
        );

        $metadata['lifecycle'] = [
            'classification' => 'completed',
            'reason' => 'verified_finite_schedule_completed',
            'provider_status' => 'inactive',
            'source_context' => SubscriptionScheduleService::SOURCE_MIDTRANS_SUBSCRIPTION_GET,
            'current_interval' => $contract['current_interval'] ?? 1,
            'max_interval' => $contract['max_interval'] ?? 0,
            'retry_max_interval' => $contract['retry_max_interval'] ?? 0,
            'linked_donation_id' => $linkage['donation_id'] ?? null,
            'linked_order_id' => $linkage['order_id'] ?? null,
            'linked_transaction_id' => $linkage['transaction_id'] ?? null,
            'transaction_linkage_verified_via' => $linkage['verified_via'] ?? null,
            'provider_previous_execution_utc' => $prevParsed['valid'] && $prevParsed['utc'] !== null
                ? $prevParsed['utc']->copy()->utc()->toIso8601ZuluString()
                : null,
            'provider_reported_next_execution_utc' => $nextParsed['valid'] && $nextParsed['utc'] !== null
                ? $nextParsed['utc']->copy()->utc()->toIso8601ZuluString()
                : null,
            'verified_at_utc' => now()->utc()->toIso8601ZuluString(),
        ];

        return $metadata;
    }
}
