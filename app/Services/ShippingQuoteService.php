<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\User;
use App\Support\ExactShippingInput;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Coordinates normalized location caching, user/context-bound location selection
 * proofs, and server-authoritative short-lived shipping quotation tokens.
 *
 * Replay semantics: An unexpired quote_token may be reused by the same authenticated
 * donor for the same campaign and unchanged bound parameters until its expires_at
 * timestamp; quote tokens are informational and do not serve as a donation
 * idempotency ledger. Because location selection and quote tokens share independent
 * 15-minute lifetimes, a quoted submission also requires its bound origin selection
 * proof to remain unexpired at submission time.
 */
class ShippingQuoteService
{
    public const PURPOSE_DONOR_ORIGIN = 'donor_origin';

    public const PURPOSE_CAMPAIGN_CREATE = 'campaign_create_destination';

    public const PURPOSE_CAMPAIGN_EDIT = 'campaign_edit_destination';

    public const LOCATION_CACHE_PREFIX = 'rajaongkir:loc:v1:';

    public const SELECTION_TOKEN_PREFIX = 'rajaongkir:locsel:v1:';

    public const QUOTE_TOKEN_PREFIX = 'rajaongkir:quote:v1:';

    public const ERROR_SELECTION_STORE_UNAVAILABLE = 'selection_store_unavailable';

    public const ERROR_QUOTE_STORE_UNAVAILABLE = 'quote_store_unavailable';

    public function __construct(
        private RajaOngkirShippingClient $client,
        private CourierMapper $courierMapper
    ) {}

    public function isShippingEnabled(): bool
    {
        return config('services.rajaongkir.enabled') === true;
    }

    public function hasCampaignDestinationSchema(): bool
    {
        return Schema::hasColumns('campaigns', ['shipping_destination_id', 'shipping_destination_label']);
    }

    public function hasShipmentQuotationSchema(): bool
    {
        return Schema::hasColumns('shipments', ['origin_destination_id', 'destination_id', 'berat_gram', 'layanan_kurir']);
    }

    /**
     * Search normalized administrative locations with shared caching and issue
     * per-user, per-context opaque selection tokens.
     *
     * @return array{
     *   ok: bool,
     *   error_code: ?string,
     *   message: ?string,
     *   http_status: int,
     *   cache_hit: bool,
     *   items: list<array<string, mixed>>
     * }
     */
    public function searchLocationsForContext(
        User $user,
        string $purpose,
        ?int $campaignId,
        string $search,
        int $limit = 10,
        int $offset = 0
    ): array {
        if (!$this->isShippingEnabled()) {
            return [
                'ok' => false,
                'error_code' => RajaOngkirShippingClient::ERROR_INTEGRATION_DISABLED,
                'message' => 'Integrasi layanan ongkos kirim sedang dinonaktifkan.',
                'http_status' => 503,
                'cache_hit' => false,
                'items' => [],
            ];
        }

        $normalizedSearch = $this->normalizeSearchQuery($search);
        if (
            $normalizedSearch === null
            || $limit < RajaOngkirShippingClient::MIN_LIMIT
            || $limit > RajaOngkirShippingClient::MAX_LIMIT
            || $offset < RajaOngkirShippingClient::MIN_OFFSET
            || $offset > RajaOngkirShippingClient::MAX_OFFSET
        ) {
            return [
                'ok' => false,
                'error_code' => RajaOngkirShippingClient::ERROR_INVALID_INPUT,
                'message' => 'Kata kunci atau parameter pencarian lokasi tidak valid.',
                'http_status' => 422,
                'cache_hit' => false,
                'items' => [],
            ];
        }

        try {
            $store = $this->resolveCacheStore();
        } catch (\Throwable) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_SELECTION_STORE_UNAVAILABLE,
                'message' => 'Layanan penyimpanan pilihan lokasi sedang tidak tersedia. Anda tetap dapat mengirim donasi secara manual.',
                'http_status' => 503,
                'cache_hit' => false,
                'items' => [],
            ];
        }

        $cacheKey = self::LOCATION_CACHE_PREFIX . hash(
            'sha256',
            mb_strtolower($normalizedSearch, 'UTF-8') . '|' . $limit . '|' . $offset
        );

        $cacheHit = false;
        $locations = null;

        try {
            $cached = $store->get($cacheKey);
            if (is_array($cached) && array_key_exists('items', $cached) && is_array($cached['items'])) {
                $locations = $cached['items'];
                $cacheHit = true;
            }
        } catch (\Throwable) {
            $locations = null;
        }

        if ($locations === null) {
            $providerResult = $this->client->searchDomesticDestinations($normalizedSearch, $limit, $offset);
            if (!$providerResult['ok']) {
                return [
                    'ok' => false,
                    'error_code' => $providerResult['error_code'],
                    'message' => $providerResult['message'] ?? 'Pencarian lokasi sedang tidak tersedia.',
                    'http_status' => $this->mapErrorToHttpStatus($providerResult['error_code']),
                    'cache_hit' => false,
                    'items' => [],
                ];
            }

            $locations = $providerResult['data'];
            $ttl = $locations === []
                ? max(1, (int) config('services.rajaongkir.cache.empty_location_ttl_seconds', 300))
                : max(1, (int) config('services.rajaongkir.cache.location_ttl_seconds', 86400));

            try {
                // Optional shared location optimization cache: write failure is non-fatal.
                $store->put($cacheKey, ['items' => $locations], $ttl);
            } catch (\Throwable) {
                // Non-fatal: continue to critical user-bound selection token issuance.
            }
        }

        $selectionTtl = max(60, (int) config('services.rajaongkir.cache.selection_token_ttl_seconds', 900));
        $nowTs = now('UTC')->timestamp;
        $expiresAt = $nowTs + $selectionTtl;

        $itemsWithTokens = [];
        $issuedTokenKeys = [];
        foreach ($locations as $loc) {
            if (!is_array($loc) || !isset($loc['id'], $loc['label'])) {
                continue;
            }

            $locId = ExactShippingInput::parsePositiveLocationId($loc['id']);
            $normalizedLocLabel = $this->normalizeDestinationLabel($loc['label']);
            if ($locId === null || !is_int($loc['id']) || $normalizedLocLabel === null) {
                continue;
            }

            $token = bin2hex(random_bytes(32));
            $tokenKey = self::SELECTION_TOKEN_PREFIX . hash('sha256', $token);

            try {
                $stored = $store->put($tokenKey, [
                    'user_id' => (int) $user->id,
                    'purpose' => $purpose,
                    'campaign_id' => $campaignId,
                    'destination_id' => $locId,
                    'label' => $normalizedLocLabel,
                    'issued_at' => $nowTs,
                    'expires_at' => $expiresAt,
                ], $selectionTtl);
            } catch (\Throwable) {
                $stored = false;
            }

            if ($stored !== true) {
                $this->cleanupIssuedTokenKeys($store, $issuedTokenKeys);

                return [
                    'ok' => false,
                    'error_code' => self::ERROR_SELECTION_STORE_UNAVAILABLE,
                    'message' => 'Layanan penyimpanan pilihan lokasi sedang tidak tersedia. Anda tetap dapat mengirim donasi secara manual.',
                    'http_status' => 503,
                    'cache_hit' => $cacheHit,
                    'items' => [],
                ];
            }

            $issuedTokenKeys[] = $tokenKey;
            $itemsWithTokens[] = [
                'selection_token' => $token,
                'id' => $locId,
                'label' => $normalizedLocLabel,
                'province_name' => (string) ($loc['province_name'] ?? ''),
                'city_name' => (string) ($loc['city_name'] ?? ''),
                'district_name' => (string) ($loc['district_name'] ?? ''),
                'subdistrict_name' => (string) ($loc['subdistrict_name'] ?? ''),
                'zip_code' => $loc['zip_code'] ?? null,
            ];
        }

        return [
            'ok' => true,
            'error_code' => null,
            'message' => null,
            'http_status' => 200,
            'cache_hit' => $cacheHit,
            'items' => $itemsWithTokens,
        ];
    }

    /**
     * Resolve and validate a user-and-context-bound opaque location selection token.
     *
     * @return array{destination_id: int, label: string}|null
     */
    public function resolveLocationSelectionToken(
        string $token,
        User $user,
        string $expectedPurpose,
        ?int $expectedCampaignId
    ): ?array {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        try {
            $record = $this->resolveCacheStore()->get(self::SELECTION_TOKEN_PREFIX . hash('sha256', $token));
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($record)) {
            return null;
        }

        $nowTs = now('UTC')->timestamp;
        if (
            !isset($record['user_id'], $record['purpose'], $record['destination_id'], $record['label'], $record['issued_at'], $record['expires_at'])
            || !array_key_exists('campaign_id', $record)
            || !is_int($record['user_id'])
            || !is_string($record['purpose'])
            || !is_int($record['destination_id'])
            || !is_string($record['label'])
            || !is_int($record['issued_at'])
            || !is_int($record['expires_at'])
        ) {
            return null;
        }

        $validPurposes = [
            self::PURPOSE_DONOR_ORIGIN,
            self::PURPOSE_CAMPAIGN_CREATE,
            self::PURPOSE_CAMPAIGN_EDIT,
        ];
        if (!in_array($record['purpose'], $validPurposes, true)) {
            return null;
        }

        if (
            $record['user_id'] < 1
            || $record['destination_id'] < ExactShippingInput::MIN_LOCATION_ID
            || $record['destination_id'] > ExactShippingInput::MAX_LOCATION_ID
            || $record['issued_at'] < 1
            || $record['expires_at'] < $record['issued_at']
        ) {
            return null;
        }

        if ($expectedCampaignId === null) {
            if ($record['campaign_id'] !== null) {
                return null;
            }
        } elseif (!is_int($record['campaign_id']) || $record['campaign_id'] < 1 || $record['campaign_id'] !== $expectedCampaignId) {
            return null;
        }

        $normalizedLabel = $this->normalizeDestinationLabel($record['label']);
        if ($normalizedLabel === null) {
            return null;
        }

        if (
            $record['user_id'] !== (int) $user->id
            || $record['purpose'] !== $expectedPurpose
            || $record['expires_at'] <= $nowTs
        ) {
            return null;
        }

        return [
            'destination_id' => $record['destination_id'],
            'label' => $normalizedLabel,
        ];
    }

    /**
     * Request domestic shipping quotations for a campaign and bind each service
     * option to a server-authoritative opaque quote_token.
     *
     * @return array{
     *   ok: bool,
     *   error_code: ?string,
     *   message: ?string,
     *   http_status: int,
     *   destination_label: ?string,
     *   quotes: list<array<string, mixed>>
     * }
     */
    public function requestQuotesForCampaign(
        User $donor,
        Campaign $campaign,
        string $originSelectionToken,
        int $weightGrams,
        string $courier
    ): array {
        if (!$this->isShippingEnabled()) {
            return [
                'ok' => false,
                'error_code' => RajaOngkirShippingClient::ERROR_INTEGRATION_DISABLED,
                'message' => 'Integrasi layanan ongkos kirim sedang dinonaktifkan.',
                'http_status' => 503,
                'destination_label' => null,
                'quotes' => [],
            ];
        }

        if (!$this->hasCampaignDestinationSchema() || !$this->hasShipmentQuotationSchema()) {
            return [
                'ok' => false,
                'error_code' => 'schema_not_ready',
                'message' => 'Skema database pengiriman belum siap.',
                'http_status' => 503,
                'destination_label' => null,
                'quotes' => [],
            ];
        }

        $destinationId = $campaign->shipping_destination_id;
        $destinationLabel = $this->normalizeDestinationLabel($campaign->shipping_destination_label);
        if (
            !is_int($destinationId)
            || $destinationId < ExactShippingInput::MIN_LOCATION_ID
            || $destinationId > ExactShippingInput::MAX_LOCATION_ID
            || $destinationLabel === null
        ) {
            return [
                'ok' => false,
                'error_code' => 'campaign_destination_missing',
                'message' => 'Campaign ini belum memiliki tujuan pengiriman yang terkonfigurasi.',
                'http_status' => 422,
                'destination_label' => null,
                'quotes' => [],
            ];
        }

        $origin = $this->resolveLocationSelectionToken(
            $originSelectionToken,
            $donor,
            self::PURPOSE_DONOR_ORIGIN,
            (int) $campaign->id
        );

        if ($origin === null) {
            return [
                'ok' => false,
                'error_code' => 'invalid_origin_selection',
                'message' => 'Asal pengiriman tidak valid atau sudah kedaluwarsa. Silakan pilih ulang lokasi asal.',
                'http_status' => 422,
                'destination_label' => $destinationLabel,
                'quotes' => [],
            ];
        }

        $canonicalCourier = $this->courierMapper->tryNormalizeLocalName($courier);
        if ($canonicalCourier === null || !$this->courierMapper->supportsCost($canonicalCourier)) {
            return [
                'ok' => false,
                'error_code' => RajaOngkirShippingClient::ERROR_UNSUPPORTED_COURIER,
                'message' => 'Ekspedisi yang dipilih belum didukung untuk estimasi ongkos kirim.',
                'http_status' => 422,
                'destination_label' => $destinationLabel,
                'quotes' => [],
            ];
        }

        if ($weightGrams < RajaOngkirShippingClient::MIN_WEIGHT_GRAMS || $weightGrams > RajaOngkirShippingClient::MAX_WEIGHT_GRAMS) {
            return [
                'ok' => false,
                'error_code' => RajaOngkirShippingClient::ERROR_INVALID_INPUT,
                'message' => 'Berat paket harus antara 1 hingga 500.000 gram.',
                'http_status' => 422,
                'destination_label' => $destinationLabel,
                'quotes' => [],
            ];
        }

        $providerResult = $this->client->calculateDomesticCost(
            $origin['destination_id'],
            $destinationId,
            $weightGrams,
            $canonicalCourier
        );

        if (!$providerResult['ok']) {
            return [
                'ok' => false,
                'error_code' => $providerResult['error_code'],
                'message' => $providerResult['message'] ?? 'Estimasi ongkos kirim belum dapat diambil.',
                'http_status' => $this->mapErrorToHttpStatus($providerResult['error_code']),
                'destination_label' => $destinationLabel,
                'quotes' => [],
            ];
        }

        try {
            $store = $this->resolveCacheStore();
        } catch (\Throwable) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_QUOTE_STORE_UNAVAILABLE,
                'message' => 'Layanan penyimpanan estimasi ongkos kirim sedang tidak tersedia. Anda tetap dapat melanjutkan tanpa estimasi ongkir.',
                'http_status' => 503,
                'destination_label' => $destinationLabel,
                'quotes' => [],
            ];
        }

        $quoteTtl = max(60, (int) config('services.rajaongkir.cache.quote_token_ttl_seconds', 900));
        $nowTs = now('UTC')->timestamp;
        $expiresAt = $nowTs + $quoteTtl;
        $quotes = [];
        $issuedTokenKeys = [];

        foreach ($providerResult['data'] as $option) {
            $serviceName = trim((string) ($option['service'] ?? ''));
            $optionCourier = $this->courierMapper->tryNormalizeLocalName((string) ($option['courier'] ?? ''));
            $expectedOptionCode = $optionCourier !== null ? $this->courierMapper->toCostCode($optionCourier) : null;
            $optionCostIdr = $option['cost_idr'] ?? null;

            if (
                $serviceName === ''
                || mb_strlen($serviceName, 'UTF-8') > 100
                || $optionCourier === null
                || $expectedOptionCode === null
                || ($option['courier_code'] ?? null) !== $expectedOptionCode
                || !is_int($optionCostIdr)
                || $optionCostIdr < RajaOngkirShippingClient::MIN_COST_IDR
                || $optionCostIdr > RajaOngkirShippingClient::MAX_COST_IDR
            ) {
                $this->cleanupIssuedTokenKeys($store, $issuedTokenKeys);

                return [
                    'ok' => false,
                    'error_code' => RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
                    'message' => 'Format layanan pengiriman dari penyedia tidak valid.',
                    'http_status' => 502,
                    'destination_label' => $destinationLabel,
                    'quotes' => [],
                ];
            }

            $token = bin2hex(random_bytes(32));
            $tokenKey = self::QUOTE_TOKEN_PREFIX . hash('sha256', $token);

            try {
                $stored = $store->put($tokenKey, [
                    'donor_id' => (int) $donor->id,
                    'campaign_id' => (int) $campaign->id,
                    'origin_destination_id' => $origin['destination_id'],
                    'origin_label' => $origin['label'],
                    'destination_id' => $destinationId,
                    'destination_label' => $destinationLabel,
                    'weight_grams' => $weightGrams,
                    'courier' => $optionCourier,
                    'courier_code' => $expectedOptionCode,
                    'service' => $serviceName,
                    'description' => (string) ($option['description'] ?? ''),
                    'cost_idr' => $optionCostIdr,
                    'etd' => $option['etd'] ?? null,
                    'issued_at' => $nowTs,
                    'expires_at' => $expiresAt,
                ], $quoteTtl);
            } catch (\Throwable) {
                $stored = false;
            }

            if ($stored !== true) {
                $this->cleanupIssuedTokenKeys($store, $issuedTokenKeys);

                return [
                    'ok' => false,
                    'error_code' => self::ERROR_QUOTE_STORE_UNAVAILABLE,
                    'message' => 'Layanan penyimpanan estimasi ongkos kirim sedang tidak tersedia. Anda tetap dapat melanjutkan tanpa estimasi ongkir.',
                    'http_status' => 503,
                    'destination_label' => $destinationLabel,
                    'quotes' => [],
                ];
            }

            $issuedTokenKeys[] = $tokenKey;
            $quotes[] = [
                'quote_token' => $token,
                'courier' => $optionCourier,
                'courier_code' => $expectedOptionCode,
                'service' => $serviceName,
                'description' => (string) ($option['description'] ?? ''),
                'cost_idr' => $optionCostIdr,
                'etd' => $option['etd'] ?? null,
                'expires_at_utc' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
            ];
        }

        return [
            'ok' => true,
            'error_code' => null,
            'message' => $quotes === []
                ? 'Tidak ada layanan pengiriman tersedia untuk rute dan berat tersebut.'
                : null,
            'http_status' => 200,
            'destination_label' => $destinationLabel,
            'quotes' => $quotes,
        ];
    }

    /**
     * Validate a submitted quote_token against authenticated donor, campaign,
     * current destination fingerprint, and ALL required submitted bound parameters
     * without making HTTP calls.
     *
     * @param array{
     *   courier: mixed,
     *   berat_gram: mixed,
     *   origin_destination_id: mixed,
     *   layanan_kurir: mixed
     * } $submittedContext
     * @return array{ok: true, quote: array<string, mixed>}|array{ok: false, reason: string, message: string}
     */
    public function validateQuoteToken(string $token, User $donor, Campaign $campaign, array $submittedContext): array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return [
                'ok' => false,
                'reason' => 'invalid_token_format',
                'message' => 'Token estimasi ongkos kirim tidak valid. Silakan cek ongkir ulang atau lanjut tanpa estimasi.',
            ];
        }

        try {
            $record = $this->resolveCacheStore()->get(self::QUOTE_TOKEN_PREFIX . hash('sha256', $token));
        } catch (\Throwable) {
            return [
                'ok' => false,
                'reason' => 'quote_store_unavailable',
                'message' => 'Token estimasi ongkos kirim tidak dapat diverifikasi.',
            ];
        }

        if (!is_array($record)) {
            return [
                'ok' => false,
                'reason' => 'quote_missing_or_expired',
                'message' => 'Estimasi ongkos kirim tidak ditemukan atau sudah kedaluwarsa. Silakan cek ongkir ulang.',
            ];
        }

        $requiredIntKeys = ['donor_id', 'campaign_id', 'origin_destination_id', 'destination_id', 'weight_grams', 'cost_idr', 'issued_at', 'expires_at'];
        foreach ($requiredIntKeys as $k) {
            if (!isset($record[$k]) || !is_int($record[$k])) {
                return [
                    'ok' => false,
                    'reason' => 'malformed_quote_record',
                    'message' => 'Data estimasi ongkos kirim tidak valid.',
                ];
            }
        }

        $normalizedRecordDestLabel = isset($record['destination_label'])
            ? $this->normalizeDestinationLabel($record['destination_label'])
            : null;
        $recordCourier = (isset($record['courier']) && is_string($record['courier']))
            ? $this->courierMapper->tryNormalizeLocalName($record['courier'])
            : null;
        $expectedRecordCode = $recordCourier !== null
            ? $this->courierMapper->toCostCode($recordCourier)
            : null;

        if (
            $record['donor_id'] < 1
            || $record['campaign_id'] < 1
            || $record['origin_destination_id'] < ExactShippingInput::MIN_LOCATION_ID
            || $record['origin_destination_id'] > ExactShippingInput::MAX_LOCATION_ID
            || $record['destination_id'] < ExactShippingInput::MIN_LOCATION_ID
            || $record['destination_id'] > ExactShippingInput::MAX_LOCATION_ID
            || $record['weight_grams'] < RajaOngkirShippingClient::MIN_WEIGHT_GRAMS
            || $record['weight_grams'] > RajaOngkirShippingClient::MAX_WEIGHT_GRAMS
            || $record['cost_idr'] < RajaOngkirShippingClient::MIN_COST_IDR
            || $record['cost_idr'] > RajaOngkirShippingClient::MAX_COST_IDR
            || $record['issued_at'] < 1
            || $record['expires_at'] < $record['issued_at']
            || !isset($record['destination_label'], $record['courier'], $record['courier_code'], $record['service'])
            || !is_string($record['destination_label'])
            || $normalizedRecordDestLabel === null
            || $normalizedRecordDestLabel !== $record['destination_label']
            || $recordCourier === null
            || $recordCourier !== $record['courier']
            || !$this->courierMapper->supportsCost($recordCourier)
            || $expectedRecordCode === null
            || $record['courier_code'] !== $expectedRecordCode
            || !is_string($record['service'])
            || trim($record['service']) === ''
            || trim($record['service']) !== $record['service']
            || mb_strlen($record['service'], 'UTF-8') > 100
        ) {
            return [
                'ok' => false,
                'reason' => 'malformed_quote_record',
                'message' => 'Data estimasi ongkos kirim tidak valid.',
            ];
        }

        $nowTs = now('UTC')->timestamp;
        if ($record['expires_at'] <= $nowTs) {
            return [
                'ok' => false,
                'reason' => 'quote_expired',
                'message' => 'Estimasi ongkos kirim sudah kedaluwarsa. Silakan cek ongkir ulang atau lanjut tanpa estimasi.',
            ];
        }

        if ($record['donor_id'] !== (int) $donor->id || $record['campaign_id'] !== (int) $campaign->id) {
            return [
                'ok' => false,
                'reason' => 'quote_ownership_mismatch',
                'message' => 'Token estimasi ongkos kirim tidak sesuai dengan akun atau campaign ini.',
            ];
        }

        if ($campaign->status !== 'aktif' || !in_array($campaign->tipe_bantuan, ['barang', 'keduanya'], true)) {
            return [
                'ok' => false,
                'reason' => 'campaign_not_eligible',
                'message' => 'Campaign tidak lagi menerima donasi barang.',
            ];
        }

        $currentDestId = ExactShippingInput::parsePositiveLocationId($campaign->shipping_destination_id);
        $currentDestLabel = $this->normalizeDestinationLabel($campaign->shipping_destination_label);
        if (
            $currentDestId === null
            || $currentDestLabel === null
            || $currentDestId !== $record['destination_id']
            || $currentDestLabel !== $record['destination_label']
        ) {
            return [
                'ok' => false,
                'reason' => 'campaign_destination_changed',
                'message' => 'Tujuan pengiriman campaign telah berubah. Silakan cek ongkir ulang.',
            ];
        }

        $submittedCourierRaw = $submittedContext['courier'] ?? null;
        $submittedCourier = is_string($submittedCourierRaw)
            ? $this->courierMapper->tryNormalizeLocalName($submittedCourierRaw)
            : null;
        if ($submittedCourier === null || $submittedCourier !== $record['courier']) {
            return [
                'ok' => false,
                'reason' => 'courier_mismatch',
                'message' => 'Ekspedisi tidak sesuai dengan estimasi ongkos kirim yang dipilih.',
            ];
        }

        $submittedOriginId = $submittedContext['origin_destination_id'] ?? null;
        if (!is_int($submittedOriginId) || $submittedOriginId < ExactShippingInput::MIN_LOCATION_ID) {
            return [
                'ok' => false,
                'reason' => 'origin_missing',
                'message' => 'Asal pengiriman wajib disertakan dan valid untuk menggunakan estimasi ongkos kirim.',
            ];
        }
        if ($submittedOriginId !== $record['origin_destination_id']) {
            return [
                'ok' => false,
                'reason' => 'origin_mismatch',
                'message' => 'Asal pengiriman berubah setelah cek ongkir. Silakan cek ongkir ulang.',
            ];
        }

        $submittedWeight = $submittedContext['berat_gram'] ?? null;
        if (!is_int($submittedWeight) || $submittedWeight < RajaOngkirShippingClient::MIN_WEIGHT_GRAMS) {
            return [
                'ok' => false,
                'reason' => 'weight_missing',
                'message' => 'Berat paket wajib disertakan untuk menggunakan estimasi ongkos kirim.',
            ];
        }
        if ($submittedWeight !== $record['weight_grams']) {
            return [
                'ok' => false,
                'reason' => 'weight_mismatch',
                'message' => 'Berat paket berubah setelah cek ongkir. Silakan cek ongkir ulang.',
            ];
        }

        $submittedServiceRaw = $submittedContext['layanan_kurir'] ?? null;
        $submittedService = is_string($submittedServiceRaw) ? trim($submittedServiceRaw) : '';
        if ($submittedService === '') {
            return [
                'ok' => false,
                'reason' => 'service_missing',
                'message' => 'Layanan kurir wajib dipilih untuk menggunakan estimasi ongkos kirim.',
            ];
        }
        if ($submittedService !== $record['service']) {
            return [
                'ok' => false,
                'reason' => 'service_mismatch',
                'message' => 'Layanan kurir tidak sesuai dengan estimasi ongkos kirim yang dipilih.',
            ];
        }

        return [
            'ok' => true,
            'quote' => $record,
        ];
    }

    /**
     * Revalidate a pre-validated quote record inside a DB transaction lock.
     * Performs zero cache or provider HTTP calls while the row lock is held.
     *
     * @param array<string, mixed> $quoteRecord
     * @return array{ok: true}|array{ok: false, message: string}
     */
    public function revalidateLockedCampaignQuote(array $quoteRecord, Campaign $lockedCampaign): array
    {
        $nowTs = now('UTC')->timestamp;
        $issuedAt = $quoteRecord['issued_at'] ?? 0;
        $expiresAt = $quoteRecord['expires_at'] ?? 0;

        if (!is_int($issuedAt) || !is_int($expiresAt) || $issuedAt < 1 || $expiresAt < $issuedAt || $expiresAt <= $nowTs) {
            return [
                'ok' => false,
                'message' => 'Estimasi ongkos kirim sudah kedaluwarsa. Silakan cek ongkir ulang.',
            ];
        }

        if (($quoteRecord['campaign_id'] ?? null) !== (int) $lockedCampaign->id) {
            return [
                'ok' => false,
                'message' => 'Token estimasi ongkos kirim tidak sesuai dengan campaign ini.',
            ];
        }

        if ($lockedCampaign->status !== 'aktif' || !in_array($lockedCampaign->tipe_bantuan, ['barang', 'keduanya'], true)) {
            return [
                'ok' => false,
                'message' => 'Campaign tidak lagi aktif menerima donasi barang.',
            ];
        }

        $lockedDestId = ExactShippingInput::parsePositiveLocationId($lockedCampaign->shipping_destination_id);
        $lockedDestLabel = $this->normalizeDestinationLabel($lockedCampaign->shipping_destination_label);
        $quotedDestLabel = $this->normalizeDestinationLabel($quoteRecord['destination_label'] ?? null);

        if (
            $lockedDestId === null
            || $lockedDestLabel === null
            || $quotedDestLabel === null
            || $lockedDestId !== ($quoteRecord['destination_id'] ?? -1)
            || $lockedDestLabel !== $quotedDestLabel
        ) {
            return [
                'ok' => false,
                'message' => 'Tujuan pengiriman campaign telah diperbarui. Silakan cek ongkir ulang.',
            ];
        }

        return ['ok' => true];
    }

    public function normalizeDestinationLabel(mixed $label): ?string
    {
        if (!is_string($label)) {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/u', $label) === 1) {
            return null;
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($label));
        if ($collapsed === null || $collapsed === '') {
            return null;
        }

        return mb_substr($collapsed, 0, 255, 'UTF-8');
    }

    /**
     * Best-effort cleanup of only the temporary token keys created by the current failed operation.
     *
     * @param list<string> $issuedKeys
     */
    private function cleanupIssuedTokenKeys(CacheRepository $store, array $issuedKeys): void
    {
        foreach ($issuedKeys as $key) {
            try {
                $store->forget($key);
            } catch (\Throwable) {
                // Cleanup failure must never mask the primary sanitized store-unavailable response.
            }
        }
    }

    private function normalizeSearchQuery(string $search): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/u', $search) === 1) {
            return null;
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($search));
        if ($collapsed === null || $collapsed === '') {
            return null;
        }

        $length = mb_strlen($collapsed, 'UTF-8');
        if ($length < RajaOngkirShippingClient::MIN_SEARCH_LENGTH || $length > RajaOngkirShippingClient::MAX_SEARCH_LENGTH) {
            return null;
        }

        if (preg_match('/[?#&=\\\\\/]/u', $collapsed) === 1 || preg_match('/https?:/i', $collapsed) === 1) {
            return null;
        }

        if (preg_match('/[\p{L}\p{N}]/u', $collapsed) !== 1) {
            return null;
        }

        return $collapsed;
    }

    private function mapErrorToHttpStatus(?string $errorCode): int
    {
        return match ($errorCode) {
            RajaOngkirShippingClient::ERROR_INVALID_INPUT,
            RajaOngkirShippingClient::ERROR_UNSUPPORTED_COURIER => 422,
            RajaOngkirShippingClient::ERROR_RATE_LIMITED,
            RajaOngkirShippingClient::ERROR_BUDGET_EXHAUSTED => 429,
            RajaOngkirShippingClient::ERROR_PROVIDER_REJECTED => 422,
            default => 503,
        };
    }

    private function resolveCacheStore(): CacheRepository
    {
        $storeName = config('services.rajaongkir.cache.store');

        return is_string($storeName) && trim($storeName) !== ''
            ? Cache::store(trim($storeName))
            : Cache::store();
    }
}
