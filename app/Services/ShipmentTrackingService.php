<?php

namespace App\Services;

use App\Models\Donation;
use App\Models\Shipment;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coordinates local eligibility, bounded attempt claiming, HTTP/transaction
 * separation, fresh locked-state synchronization, monotonic status transitions,
 * and cooldown/backoff metadata for RajaOngkir AWB tracking.
 *
 * Strictly updates shipments tracking columns ONLY; never mutates donations,
 * campaigns, subscriptions, events, or notifications.
 */
class ShipmentTrackingService
{
    public const STATUS_DIKIRIM = 'dikirim';

    public const STATUS_DALAM_PERJALANAN = 'dalam_perjalanan';

    public const STATUS_DITERIMA = 'diterima';

    public const ATTEMPT_PROCESSING_SAFETY_MARGIN_SECONDS = 10;

    public const SCHEDULER_OVERLAP_EXPIRY_MINUTES = 15;

    public const MAX_OVERLAP_LOCK_SECONDS = 900;

    public const LOCAL_DEFERRAL_MINUTES = 15;

    private const STATUS_RANKS = [
        self::STATUS_DIKIRIM => 1,
        self::STATUS_DALAM_PERJALANAN => 2,
        self::STATUS_DITERIMA => 3,
    ];

    private const BUDGET_DENIAL_ERROR_CODES = [
        RajaOngkirShippingClient::ERROR_BUDGET_EXHAUSTED,
        RajaOngkirShippingClient::ERROR_TRACKING_BUDGET_BLOCKED,
        RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE,
    ];

    private const DISPATCHED_PROVIDER_ERROR_CODES = [
        RajaOngkirShippingClient::ERROR_CONNECTION_FAILURE,
        RajaOngkirShippingClient::ERROR_AUTHENTICATION_FAILED,
        RajaOngkirShippingClient::ERROR_RATE_LIMITED,
        RajaOngkirShippingClient::ERROR_PROVIDER_UNAVAILABLE,
        RajaOngkirShippingClient::ERROR_PROVIDER_REJECTED,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        RajaOngkirShippingClient::ERROR_IDENTITY_MISMATCH,
        RajaOngkirShippingClient::ERROR_INCONSISTENT_TRACKING,
    ];

    private const REQUIRED_TRACKING_COLUMNS = [
        'recipient_phone_last5',
        'last_tracking_attempt_at',
        'tracking_attempt_token',
        'tracking_failure_count',
        'next_tracking_attempt_at',
    ];

    public function __construct(
        private RajaOngkirShippingClient $client,
        private CourierMapper $courierMapper
    ) {}

    public function isTrackingEnabled(): bool
    {
        return config('services.rajaongkir.enabled') === true
            && config('services.rajaongkir.tracking.enabled') === true;
    }

    public function hasTrackingSchema(): bool
    {
        return Schema::hasColumns('shipments', self::REQUIRED_TRACKING_COLUMNS);
    }

    /**
     * Validate tracking polling, timing relationships, and backoff configuration strictly.
     *
     * Requires:
     *   attempt_window = provider_timeout + budget_lock_wait + budget_lock_seconds + ATTEMPT_PROCESSING_SAFETY_MARGIN_SECONDS
     *   claim_timeout_seconds > attempt_window
     *   overlap_lock_seconds > max_run_seconds + attempt_window
     *   overlap_lock_seconds <= SCHEDULER_OVERLAP_EXPIRY_MINUTES * 60
     *
     * @return array{
     *   valid: bool,
     *   reason?: string,
     *   config?: array{
     *     connect_timeout_seconds: int,
     *     provider_timeout_seconds: int,
     *     budget_lock_seconds: int,
     *     budget_lock_wait_seconds: int,
     *     attempt_window_seconds: int,
     *     cooldown_hours: int,
     *     claim_timeout_seconds: int,
     *     max_attempts_per_run: int,
     *     max_candidates_per_run: int,
     *     max_run_seconds: int,
     *     overlap_lock_seconds: int,
     *     scheduler_overlap_expiry_minutes: int,
     *     max_failure_count: int,
     *     max_consecutive_provider_failures: int,
     *     backoff_hours: list<int>
     *   }
     * }
     */
    public function validatePollingConfig(): array
    {
        $connectTimeout = $this->parseIntRange(config('services.rajaongkir.connect_timeout', 3), RajaOngkirShippingClient::MIN_CONNECT_TIMEOUT_SECONDS, RajaOngkirShippingClient::MAX_CONNECT_TIMEOUT_SECONDS);
        $providerTimeout = $this->parseIntRange(config('services.rajaongkir.timeout', 8), RajaOngkirShippingClient::MIN_TIMEOUT_SECONDS, RajaOngkirShippingClient::MAX_TIMEOUT_SECONDS);
        $budgetLockSeconds = $this->parseIntRange(config('services.rajaongkir.budget.lock_seconds', 5), 1, 300);
        $budgetLockWaitSeconds = $this->parseIntRange(config('services.rajaongkir.budget.lock_wait_seconds', 2), 0, 60);

        if (
            $connectTimeout === null
            || $providerTimeout === null
            || $connectTimeout > $providerTimeout
            || $budgetLockSeconds === null
            || $budgetLockWaitSeconds === null
        ) {
            return ['valid' => false, 'reason' => 'invalid_provider_or_budget_timing'];
        }

        $cooldownHours = $this->parseIntRange(config('services.rajaongkir.tracking.cooldown_hours', 6), 1, 168);
        $claimTimeout = $this->parseIntRange(config('services.rajaongkir.tracking.claim_timeout_seconds', 120), 10, 3600);
        $maxAttempts = $this->parseIntRange(config('services.rajaongkir.tracking.max_attempts_per_run', 10), 1, 100);
        $maxCandidates = $this->parseIntRange(config('services.rajaongkir.tracking.max_candidates_per_run', 100), 1, 1000);
        $maxRunSeconds = $this->parseIntRange(config('services.rajaongkir.tracking.max_run_seconds', 120), 5, 600);
        $overlapLockSeconds = $this->parseIntRange(config('services.rajaongkir.tracking.overlap_lock_seconds', 300), 10, self::MAX_OVERLAP_LOCK_SECONDS);
        $maxFailureCount = $this->parseIntRange(config('services.rajaongkir.tracking.max_failure_count', 1000), 1, 100000);
        $maxConsecFailures = $this->parseIntRange(config('services.rajaongkir.tracking.max_consecutive_provider_failures', 3), 1, 20);

        $rawBackoff = config('services.rajaongkir.tracking.backoff_hours', [6, 12, 24, 48]);
        if (!is_array($rawBackoff) || $rawBackoff === []) {
            return ['valid' => false, 'reason' => 'invalid_backoff_schedule'];
        }

        $backoffHours = [];
        $prev = 0;
        foreach ($rawBackoff as $h) {
            $parsed = $this->parseIntRange($h, 1, 168);
            if ($parsed === null || $parsed < $prev) {
                return ['valid' => false, 'reason' => 'invalid_backoff_schedule'];
            }
            $backoffHours[] = $parsed;
            $prev = $parsed;
        }

        if (
            $cooldownHours === null
            || $claimTimeout === null
            || $maxAttempts === null
            || $maxCandidates === null
            || $maxRunSeconds === null
            || $overlapLockSeconds === null
            || $maxFailureCount === null
            || $maxConsecFailures === null
        ) {
            return ['valid' => false, 'reason' => 'invalid_polling_numeric_range'];
        }

        $attemptWindowSeconds = $providerTimeout + $budgetLockWaitSeconds + $budgetLockSeconds + self::ATTEMPT_PROCESSING_SAFETY_MARGIN_SECONDS;
        if ($claimTimeout <= $attemptWindowSeconds) {
            return ['valid' => false, 'reason' => 'claim_timeout_not_greater_than_attempt_window'];
        }

        if ($overlapLockSeconds <= ($maxRunSeconds + $attemptWindowSeconds)) {
            return ['valid' => false, 'reason' => 'overlap_lock_not_greater_than_run_plus_attempt_window'];
        }

        return [
            'valid' => true,
            'config' => [
                'connect_timeout_seconds' => $connectTimeout,
                'provider_timeout_seconds' => $providerTimeout,
                'budget_lock_seconds' => $budgetLockSeconds,
                'budget_lock_wait_seconds' => $budgetLockWaitSeconds,
                'attempt_window_seconds' => $attemptWindowSeconds,
                'cooldown_hours' => $cooldownHours,
                'claim_timeout_seconds' => $claimTimeout,
                'max_attempts_per_run' => $maxAttempts,
                'max_candidates_per_run' => $maxCandidates,
                'max_run_seconds' => $maxRunSeconds,
                'overlap_lock_seconds' => $overlapLockSeconds,
                'scheduler_overlap_expiry_minutes' => self::SCHEDULER_OVERLAP_EXPIRY_MINUTES,
                'max_failure_count' => $maxFailureCount,
                'max_consecutive_provider_failures' => $maxConsecFailures,
                'backoff_hours' => $backoffHours,
            ],
        ];
    }

    /**
     * Evaluate local tracking eligibility without performing any database writes or HTTP calls.
     *
     * Note: Does NOT exclude ended campaigns for already-dispatched pending goods parcels.
     *
     * @return array{
     *   eligible: bool,
     *   reason: ?string,
     *   canonical_courier: ?string,
     *   normalized_awb: ?string,
     *   requires_phone: bool,
     *   phone_last5: ?string
     * }
     */
    public function evaluateEligibility(Shipment $shipment, ?Donation $donation, CarbonInterface $nowUtc, ?int $claimTimeoutSeconds = null): array
    {
        $claimTimeout = $claimTimeoutSeconds ?? $this->parseIntRange(config('services.rajaongkir.tracking.claim_timeout_seconds', 120), 10, 3600) ?? 120;

        if (!is_int($shipment->id) || $shipment->id < 1) {
            return $this->ineligible('invalid_shipment_identity');
        }

        if ($donation === null || $donation->deleted_at !== null) {
            return $this->ineligible('donation_missing_or_deleted');
        }

        if ($donation->jenis !== 'barang') {
            return $this->ineligible('non_goods_donation');
        }

        if ($donation->metode_pengiriman !== 'dikirim_sendiri') {
            return $this->ineligible('not_self_shipped');
        }

        if ($donation->status !== 'menunggu_konfirmasi') {
            return $this->ineligible('donation_not_pending_confirmation');
        }

        $status = (string) $shipment->status;
        if ($status === self::STATUS_DITERIMA) {
            return $this->ineligible('already_delivered');
        }
        if (!array_key_exists($status, self::STATUS_RANKS)) {
            return $this->ineligible('unsupported_local_status');
        }

        $normalizedAwb = $this->normalizeAwb($shipment->no_resi);
        if ($normalizedAwb === null) {
            return $this->ineligible('invalid_or_missing_awb');
        }

        $canonicalCourier = is_string($shipment->ekspedisi)
            ? $this->courierMapper->tryNormalizeLocalName($shipment->ekspedisi)
            : null;
        if ($canonicalCourier === null) {
            return $this->ineligible('unsupported_courier');
        }

        if (!$this->courierMapper->supportsTracking($canonicalCourier) || $this->courierMapper->toTrackingCode($canonicalCourier) === null) {
            $reason = $canonicalCourier === 'SiCepat' ? 'sicepat_tracking_disabled' : 'courier_tracking_disabled';

            return $this->ineligible($reason);
        }

        $requiresPhone = $this->courierMapper->requiresRecipientPhoneLast5($canonicalCourier);
        $phoneLast5 = null;
        if ($requiresPhone) {
            try {
                $decrypted = $shipment->recipient_phone_last5;
            } catch (DecryptException|\Throwable) {
                return $this->ineligible('jne_verification_undecryptable');
            }

            if ($decrypted === null || $decrypted === '') {
                return $this->ineligible('jne_verification_missing');
            }
            if (!is_string($decrypted) || preg_match('/\A[0-9]{5}\z/', $decrypted) !== 1) {
                return $this->ineligible('jne_verification_invalid');
            }
            $phoneLast5 = $decrypted;
        }

        if ($shipment->tracking_attempt_token !== null) {
            $attemptAt = $shipment->last_tracking_attempt_at;
            if ($attemptAt === null || $attemptAt->copy()->addSeconds($claimTimeout)->gt($nowUtc)) {
                return $this->ineligible('attempt_in_progress');
            }
        }

        if ($shipment->next_tracking_attempt_at !== null && $shipment->next_tracking_attempt_at->gt($nowUtc)) {
            return $this->ineligible('cooldown_active');
        }

        return [
            'eligible' => true,
            'reason' => null,
            'canonical_courier' => $canonicalCourier,
            'normalized_awb' => $normalizedAwb,
            'requires_phone' => $requiresPhone,
            'phone_last5' => $phoneLast5,
        ];
    }

    /**
     * Track a single shipment safely:
     * 1. Claim inside short DB transaction (releases locks before HTTP)
     * 2. Dispatch provider HTTP outside all DB transactions
     * 3. Synchronize inside fresh locked DB transaction with ownership & context revalidation
     *
     * @return array{
     *   ok: bool,
     *   outcome: string,
     *   reason: ?string,
     *   error_code: ?string,
     *   shipment_id: int,
     *   previous_status: ?string,
     *   current_status: ?string,
     *   http_dispatched: bool
     * }
     */
    public function trackShipment(int $shipmentId): array
    {
        if (config('services.rajaongkir.enabled') !== true) {
            return $this->result(false, 'skipped', 'integration_disabled', RajaOngkirShippingClient::ERROR_INTEGRATION_DISABLED, $shipmentId, null, null, false);
        }

        if (config('services.rajaongkir.tracking.enabled') !== true) {
            return $this->result(false, 'skipped', 'tracking_disabled', RajaOngkirShippingClient::ERROR_TRACKING_DISABLED, $shipmentId, null, null, false);
        }

        if (!$this->hasTrackingSchema()) {
            return $this->result(false, 'skipped', 'schema_not_ready', null, $shipmentId, null, null, false);
        }

        $pollingConfig = $this->validatePollingConfig();
        if (!$pollingConfig['valid']) {
            return $this->result(false, 'skipped', 'configuration_invalid', RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID, $shipmentId, null, null, false);
        }
        $config = $pollingConfig['config'];

        if ($shipmentId < 1) {
            return $this->result(false, 'skipped', 'invalid_shipment_identity', null, $shipmentId, null, null, false);
        }

        // Phase 1: Short locked claim transaction (no HTTP, no cache calls inside lock)
        $claimOutcome = DB::transaction(function () use ($shipmentId, $config) {
            /** @var Shipment|null $shipment */
            $shipment = Shipment::whereKey($shipmentId)->lockForUpdate()->first();
            if ($shipment === null) {
                return ['claimed' => false, 'reason' => 'shipment_not_found', 'status' => null];
            }

            /** @var Donation|null $donation */
            $donation = Donation::withTrashed()->whereKey($shipment->donation_id)->lockForUpdate()->first();
            $claimNow = now('UTC');

            $eval = $this->evaluateEligibility($shipment, $donation, $claimNow, $config['claim_timeout_seconds']);
            if (!$eval['eligible']) {
                return [
                    'claimed' => false,
                    'reason' => $eval['reason'],
                    'status' => (string) $shipment->status,
                ];
            }

            $attemptToken = bin2hex(random_bytes(32));
            $shipment->tracking_attempt_token = $attemptToken;
            $shipment->last_tracking_attempt_at = $claimNow;
            $shipment->next_tracking_attempt_at = $claimNow->copy()->addSeconds($config['claim_timeout_seconds']);
            $shipment->save();

            return [
                'claimed' => true,
                'captured' => [
                    'shipment_id' => (int) $shipment->id,
                    'donation_id' => (int) $shipment->donation_id,
                    'courier' => $eval['canonical_courier'],
                    'awb' => $eval['normalized_awb'],
                    'requires_phone' => $eval['requires_phone'],
                    'phone_last5' => $eval['phone_last5'],
                    'attempt_token' => $attemptToken,
                    'initial_status' => (string) $shipment->status,
                ],
            ];
        });

        if (!$claimOutcome['claimed']) {
            return $this->result(
                false,
                'skipped',
                $claimOutcome['reason'],
                null,
                $shipmentId,
                $claimOutcome['status'],
                $claimOutcome['status'],
                false
            );
        }

        $captured = $claimOutcome['captured'];

        // Phase 2: External provider HTTP strictly outside DB transactions/row locks
        $clientResult = $this->client->trackWaybill(
            $captured['awb'],
            $captured['courier'],
            $captured['phone_last5']
        );

        $propagatedErrorCode = ($clientResult['ok'] !== true && is_string($clientResult['error_code'] ?? null))
            ? $clientResult['error_code']
            : null;
        $httpDispatched = ($clientResult['ok'] === true)
            || ($propagatedErrorCode !== null && in_array($propagatedErrorCode, self::DISPATCHED_PROVIDER_ERROR_CODES, true));

        // Phase 3: Fresh locked-state synchronization transaction
        try {
            return DB::transaction(function () use ($captured, $clientResult, $config, $httpDispatched, $propagatedErrorCode) {
                /** @var Shipment|null $freshShipment */
                $freshShipment = Shipment::whereKey($captured['shipment_id'])->lockForUpdate()->first();
                if ($freshShipment === null) {
                    return $this->result(false, 'stale_rejected', 'stale_shipment_deleted', $propagatedErrorCode, $captured['shipment_id'], $captured['initial_status'], null, $httpDispatched);
                }

                if (
                    !is_string($freshShipment->tracking_attempt_token)
                    || !hash_equals($freshShipment->tracking_attempt_token, $captured['attempt_token'])
                ) {
                    return $this->result(
                        false,
                        'stale_rejected',
                        'stale_attempt_superseded',
                        $propagatedErrorCode,
                        $captured['shipment_id'],
                        (string) $freshShipment->status,
                        (string) $freshShipment->status,
                        $httpDispatched
                    );
                }

                /** @var Donation|null $freshDonation */
                $freshDonation = Donation::withTrashed()->whereKey($freshShipment->donation_id)->lockForUpdate()->first();
                if (!$this->matchesCapturedContext($freshShipment, $freshDonation, $captured)) {
                    $freshShipment->tracking_attempt_token = null;
                    $freshShipment->save();

                    return $this->result(
                        false,
                        'stale_rejected',
                        'stale_context_changed',
                        $propagatedErrorCode,
                        $captured['shipment_id'],
                        (string) $freshShipment->status,
                        (string) $freshShipment->status,
                        $httpDispatched
                    );
                }

                $syncNow = now('UTC');
                $previousStatus = (string) $freshShipment->status;

                if (!$clientResult['ok']) {
                    $errorCode = $propagatedErrorCode ?? 'unknown_local_error';

                    if (!$httpDispatched && in_array($errorCode, self::BUDGET_DENIAL_ERROR_CODES, true)) {
                        // Budget denial is NOT a provider failure: preserve failure count (including null), status, and last_tracked_at.
                        $freshShipment->tracking_attempt_token = null;
                        $freshShipment->next_tracking_attempt_at = $syncNow->copy()->addMinutes(self::LOCAL_DEFERRAL_MINUTES);
                        $freshShipment->save();

                        return $this->result(
                            false,
                            'budget_blocked',
                            $errorCode,
                            $errorCode,
                            $captured['shipment_id'],
                            $previousStatus,
                            $previousStatus,
                            false
                        );
                    }

                    if (!$httpDispatched) {
                        // Local pre-dispatch error (e.g. configuration_missing, invalid_input, tracking_disabled)
                        // must NEVER increment consecutive provider failure counters.
                        $freshShipment->tracking_attempt_token = null;
                        $freshShipment->next_tracking_attempt_at = $syncNow->copy()->addMinutes(self::LOCAL_DEFERRAL_MINUTES);
                        $freshShipment->save();

                        return $this->result(
                            false,
                            'local_deferred',
                            $errorCode,
                            $errorCode,
                            $captured['shipment_id'],
                            $previousStatus,
                            $previousStatus,
                            false
                        );
                    }

                    $this->applyBoundedFailureBackoff($freshShipment, $syncNow, $config);

                    return $this->result(
                        false,
                        'provider_failed',
                        $errorCode,
                        $errorCode,
                        $captured['shipment_id'],
                        $previousStatus,
                        $previousStatus,
                        true
                    );
                }

                $targetStatus = $this->mapProviderStatus($clientResult['data']);
                if ($targetStatus === null) {
                    $this->applyBoundedFailureBackoff($freshShipment, $syncNow, $config);

                    return $this->result(
                        false,
                        'unsupported_provider_status',
                        'unsupported_provider_status',
                        null,
                        $captured['shipment_id'],
                        $previousStatus,
                        $previousStatus,
                        true
                    );
                }

                $currentRank = self::STATUS_RANKS[$previousStatus] ?? 0;
                $targetRank = self::STATUS_RANKS[$targetStatus] ?? 0;

                if ($targetRank < $currentRank) {
                    // Preserve last-known higher-ranked status and last_tracked_at on regressive observation.
                    $freshShipment->tracking_attempt_token = null;
                    $freshShipment->next_tracking_attempt_at = $syncNow->copy()->addHours($config['cooldown_hours']);
                    $freshShipment->save();

                    return $this->result(
                        true,
                        'stale_regressive_status',
                        'regressive_provider_status',
                        null,
                        $captured['shipment_id'],
                        $previousStatus,
                        $previousStatus,
                        true
                    );
                }

                $freshShipment->status = $targetStatus;
                $freshShipment->last_tracked_at = $syncNow;
                $freshShipment->tracking_failure_count = 0;
                $freshShipment->tracking_attempt_token = null;
                $freshShipment->next_tracking_attempt_at = $targetStatus === self::STATUS_DITERIMA
                    ? null
                    : $syncNow->copy()->addHours($config['cooldown_hours']);
                $freshShipment->save();

                $outcome = $targetStatus === self::STATUS_DITERIMA
                    ? 'delivered'
                    : ($targetStatus !== $previousStatus ? 'updated' : 'unchanged');

                return $this->result(
                    true,
                    $outcome,
                    null,
                    null,
                    $captured['shipment_id'],
                    $previousStatus,
                    $targetStatus,
                    true
                );
            });
        } catch (\Throwable) {
            return $this->result(
                false,
                'persistence_failed',
                'sync_transaction_failed',
                $propagatedErrorCode,
                $captured['shipment_id'],
                $captured['initial_status'],
                $captured['initial_status'],
                $httpDispatched
            );
        }
    }

    /**
     * Map normalized tracking payload through the explicit reviewed allowlist.
     *
     * @param array{delivered?: bool, summary_status?: string, delivery_status?: string} $data
     */
    public function mapProviderStatus(array $data): ?string
    {
        $delivered = $data['delivered'] ?? null;
        $summaryStatus = $data['summary_status'] ?? null;
        $deliveryStatus = $data['delivery_status'] ?? null;

        if (!is_bool($delivered) || !is_string($summaryStatus) || !is_string($deliveryStatus)) {
            return null;
        }

        if ($summaryStatus !== $deliveryStatus) {
            return null;
        }

        if ($delivered === true && $summaryStatus === 'DELIVERED') {
            return self::STATUS_DITERIMA;
        }

        if ($delivered === false && $summaryStatus === 'MANIFESTED') {
            return self::STATUS_DIKIRIM;
        }

        if ($delivered === false && $summaryStatus === 'ON PROCESS') {
            return self::STATUS_DALAM_PERJALANAN;
        }

        return null;
    }

    /**
     * @param array{
     *   shipment_id: int,
     *   donation_id: int,
     *   courier: string,
     *   awb: string,
     *   requires_phone: bool,
     *   phone_last5: ?string,
     *   attempt_token: string,
     *   initial_status: string
     * } $captured
     */
    private function matchesCapturedContext(Shipment $freshShipment, ?Donation $freshDonation, array $captured): bool
    {
        if ((int) $freshShipment->donation_id !== $captured['donation_id']) {
            return false;
        }

        if (
            $freshDonation === null
            || $freshDonation->deleted_at !== null
            || $freshDonation->jenis !== 'barang'
            || $freshDonation->metode_pengiriman !== 'dikirim_sendiri'
            || $freshDonation->status !== 'menunggu_konfirmasi'
        ) {
            return false;
        }

        $freshStatus = (string) $freshShipment->status;
        if ($freshStatus === self::STATUS_DITERIMA || !array_key_exists($freshStatus, self::STATUS_RANKS)) {
            return false;
        }

        $freshCourier = is_string($freshShipment->ekspedisi)
            ? $this->courierMapper->tryNormalizeLocalName($freshShipment->ekspedisi)
            : null;
        $freshAwb = $this->normalizeAwb($freshShipment->no_resi);

        if (
            $freshCourier !== $captured['courier']
            || !$this->courierMapper->supportsTracking($freshCourier)
            || $this->courierMapper->toTrackingCode($freshCourier) === null
            || $freshAwb !== $captured['awb']
        ) {
            return false;
        }

        if ($captured['requires_phone']) {
            try {
                $freshPhone = $freshShipment->recipient_phone_last5;
            } catch (DecryptException|\Throwable) {
                return false;
            }

            if (
                !is_string($freshPhone)
                || preg_match('/\A[0-9]{5}\z/', $freshPhone) !== 1
                || !is_string($captured['phone_last5'])
                || !hash_equals($freshPhone, $captured['phone_last5'])
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{backoff_hours: list<int>, max_failure_count: int} $config
     */
    private function applyBoundedFailureBackoff(Shipment $shipment, CarbonInterface $syncNow, array $config): void
    {
        $currentFailures = is_int($shipment->tracking_failure_count) && $shipment->tracking_failure_count >= 0
            ? $shipment->tracking_failure_count
            : 0;
        $nextFailures = min($config['max_failure_count'], $currentFailures + 1);

        $backoffSchedule = $config['backoff_hours'];
        $scheduleIndex = min(count($backoffSchedule) - 1, max(0, $nextFailures - 1));
        $delayHours = $backoffSchedule[$scheduleIndex];

        $shipment->tracking_failure_count = $nextFailures;
        $shipment->tracking_attempt_token = null;
        $shipment->next_tracking_attempt_at = $syncNow->copy()->addHours($delayHours);
        $shipment->save();
    }

    private function normalizeAwb(mixed $awb): ?string
    {
        if (!is_string($awb) || preg_match('/[\x00-\x1F\x7F]/u', $awb) === 1) {
            return null;
        }

        $trimmed = trim($awb);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > RajaOngkirShippingClient::MAX_AWB_LENGTH) {
            return null;
        }

        return $trimmed;
    }

    private function parseIntRange(mixed $value, int $min, int $max): ?int
    {
        if (is_int($value)) {
            return ($value >= $min && $value <= $max) ? $value : null;
        }

        if (is_string($value) && preg_match('/^(0|[1-9]\d*)$/', $value) === 1) {
            $intVal = (int) $value;
            if ((string) $intVal === $value && $intVal >= $min && $intVal <= $max) {
                return $intVal;
            }
        }

        return null;
    }

    /**
     * @return array{eligible: false, reason: string, canonical_courier: null, normalized_awb: null, requires_phone: false, phone_last5: null}
     */
    private function ineligible(string $reason): array
    {
        return [
            'eligible' => false,
            'reason' => $reason,
            'canonical_courier' => null,
            'normalized_awb' => null,
            'requires_phone' => false,
            'phone_last5' => null,
        ];
    }

    /**
     * @return array{
     *   ok: bool,
     *   outcome: string,
     *   reason: ?string,
     *   error_code: ?string,
     *   shipment_id: int,
     *   previous_status: ?string,
     *   current_status: ?string,
     *   http_dispatched: bool
     * }
     */
    private function result(
        bool $ok,
        string $outcome,
        ?string $reason,
        ?string $errorCode,
        int $shipmentId,
        ?string $previousStatus,
        ?string $currentStatus,
        bool $httpDispatched
    ): array {
        return [
            'ok' => $ok,
            'outcome' => $outcome,
            'reason' => $reason,
            'error_code' => $errorCode,
            'shipment_id' => $shipmentId,
            'previous_status' => $previousStatus,
            'current_status' => $currentStatus,
            'http_dispatched' => $httpDispatched,
        ];
    }
}
