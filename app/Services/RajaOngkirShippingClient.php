<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Safe HTTP client foundation for RajaOngkir by Komerce — API Shipping Cost.
 *
 * Implements ONLY the authorized domestic location lookup, domestic shipping cost
 * estimation, and mocked/guarded AWB tracking contracts. Does NOT implement order
 * creation, pickup, labels, COD, retries, or automatic redirects.
 */
class RajaOngkirShippingClient
{
    public const PROVIDER_NAME = 'rajaongkir_shipping_cost';

    public const ALLOWED_SCHEME = 'https';

    public const ALLOWED_HOST = 'rajaongkir.komerce.id';

    public const ALLOWED_BASE_PATH = '/api/v1';

    public const ENDPOINT_DOMESTIC_DESTINATION = '/destination/domestic-destination';

    public const ENDPOINT_DOMESTIC_COST = '/calculate/domestic-cost';

    public const ENDPOINT_TRACK_WAYBILL = '/track/waybill';

    public const MIN_SEARCH_LENGTH = 2;

    public const MAX_SEARCH_LENGTH = 100;

    public const MAX_AWB_LENGTH = 255;

    public const MIN_LIMIT = 1;

    public const MAX_LIMIT = 50;

    public const MIN_OFFSET = 0;

    public const MAX_OFFSET = 1000;

    public const MIN_ORIGIN_ID = 1;

    public const MAX_LOCATION_ID = 2147483647;

    public const MIN_WEIGHT_GRAMS = 1;

    public const MAX_WEIGHT_GRAMS = 500000;

    public const MIN_COST_IDR = 1;

    /**
     * Maximum whole-IDR value safely representable in shipments.estimasi_ongkir decimal(12,2).
     */
    public const MAX_COST_IDR = 9999999999;

    public const MIN_CONNECT_TIMEOUT_SECONDS = 1;

    public const MAX_CONNECT_TIMEOUT_SECONDS = 15;

    public const MIN_TIMEOUT_SECONDS = 1;

    public const MAX_TIMEOUT_SECONDS = 30;

    public const ERROR_INTEGRATION_DISABLED = 'integration_disabled';

    public const ERROR_TRACKING_DISABLED = 'tracking_disabled';

    public const ERROR_CONFIGURATION_MISSING = 'configuration_missing';

    public const ERROR_CONFIGURATION_INVALID = 'configuration_invalid';

    public const ERROR_INVALID_INPUT = 'invalid_input';

    public const ERROR_UNSUPPORTED_COURIER = 'unsupported_courier';

    public const ERROR_CONNECTION_FAILURE = 'connection_failure';

    public const ERROR_AUTHENTICATION_FAILED = 'authentication_failed';

    public const ERROR_RATE_LIMITED = 'rate_limited';

    public const ERROR_PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const ERROR_PROVIDER_REJECTED = 'provider_rejected';

    public const ERROR_INVALID_RESPONSE = 'invalid_response';

    public const ERROR_IDENTITY_MISMATCH = 'identity_mismatch';

    public const ERROR_INCONSISTENT_TRACKING = 'inconsistent_tracking';

    public const ERROR_BUDGET_EXHAUSTED = 'budget_exhausted';

    public const ERROR_TRACKING_BUDGET_BLOCKED = 'tracking_budget_blocked';

    public const ERROR_BUDGET_UNAVAILABLE = 'budget_unavailable';

    private CourierMapper $courierMapper;

    private ShippingRequestBudget $budget;

    /**
     * Precondition (B-02): Callers handling untrusted HTTP/JSON/form payloads MUST validate
     * raw scalar inputs via App\Support\ExactShippingInput before invoking typed int methods.
     */
    public function __construct(?CourierMapper $courierMapper = null, ?ShippingRequestBudget $budget = null)
    {
        // Do not cache API keys on instance properties so serialized objects never contain secrets.
        $this->courierMapper = $courierMapper ?? new CourierMapper();
        $this->budget = $budget ?? new ShippingRequestBudget();
    }

    /**
     * Search domestic destinations via GET /destination/domestic-destination.
     *
     * @return array{
     *   ok: bool,
     *   error_code: ?string,
     *   message: ?string,
     *   http_status: ?int,
     *   data: list<array{
     *     id: int,
     *     label: string,
     *     province_name: string,
     *     city_name: string,
     *     district_name: string,
     *     subdistrict_name: string,
     *     zip_code: ?string
     *   }>
     * }
     */
    public function searchDomesticDestinations(string $search, int $limit = 10, int $offset = 0): array
    {
        $operation = 'search_domestic_destinations';

        $configResult = $this->validateConfiguration();
        if (!$configResult['valid']) {
            return $this->failure(
                $operation,
                $configResult['error_code'],
                $configResult['message'],
                null,
                0.0
            );
        }

        $normalizedSearch = $this->normalizeSearchQuery($search);
        if ($normalizedSearch === null || $limit < self::MIN_LIMIT || $limit > self::MAX_LIMIT || $offset < self::MIN_OFFSET || $offset > self::MAX_OFFSET) {
            return $this->failure(
                $operation,
                self::ERROR_INVALID_INPUT,
                'Parameter pencarian lokasi pengiriman tidak valid.',
                null,
                0.0
            );
        }

        $budgetResult = $this->budget->reserve($operation);
        if (!$budgetResult['ok']) {
            $isExhausted = $budgetResult['status'] === ShippingRequestBudget::STATUS_EXHAUSTED;

            return $this->failure(
                $operation,
                $isExhausted ? self::ERROR_BUDGET_EXHAUSTED : self::ERROR_BUDGET_UNAVAILABLE,
                $isExhausted
                    ? 'Batas harian permintaan pencarian lokasi sementara tercapai.'
                    : 'Pengaman kuota layanan pengiriman sedang tidak tersedia.',
                null,
                0.0
            );
        }

        $config = $configResult['config'];
        $url = $config['base_url'] . self::ENDPOINT_DOMESTIC_DESTINATION;
        $startedNs = hrtime(true);

        try {
            $response = $this->buildSafeHttpRequest($config)
                ->get($url, [
                    'search' => $normalizedSearch,
                    'limit' => $limit,
                    'offset' => $offset,
                ]);
        } catch (\Throwable $e) {
            return $this->failure(
                $operation,
                self::ERROR_CONNECTION_FAILURE,
                'Layanan pencarian lokasi pengiriman sedang tidak dapat dihubungi.',
                null,
                $this->elapsedMs($startedNs),
                $e::class
            );
        }

        $elapsedMs = $this->elapsedMs($startedNs);
        $envelope = $this->validateResponseEnvelope($response);
        if (!$envelope['ok']) {
            return $this->failure(
                $operation,
                $envelope['error_code'],
                $envelope['message'],
                $envelope['http_status'],
                $elapsedMs
            );
        }

        $normalizedItems = [];
        foreach ($envelope['data'] as $item) {
            $normalized = $this->normalizeDestinationItem($item);
            if ($normalized === null) {
                return $this->failure(
                    $operation,
                    self::ERROR_INVALID_RESPONSE,
                    'Format data lokasi dari penyedia pengiriman tidak valid.',
                    $response->status(),
                    $elapsedMs
                );
            }
            $normalizedItems[] = $normalized;
        }

        $this->recordDiagnostic($operation, $response->status(), $elapsedMs, 'success', null);

        return [
            'ok' => true,
            'error_code' => null,
            'message' => null,
            'http_status' => $response->status(),
            'data' => $normalizedItems,
        ];
    }

    /**
     * Calculate domestic shipping cost via POST /calculate/domestic-cost.
     *
     * @return array{
     *   ok: bool,
     *   error_code: ?string,
     *   message: ?string,
     *   http_status: ?int,
     *   data: list<array{
     *     courier: string,
     *     courier_code: string,
     *     service: string,
     *     description: string,
     *     cost_idr: int,
     *     etd: ?string
     *   }>
     * }
     */
    public function calculateDomesticCost(int $originId, int $destinationId, int $weightGrams, string $courier): array
    {
        $operation = 'calculate_domestic_cost';

        $configResult = $this->validateConfiguration();
        if (!$configResult['valid']) {
            return $this->failure(
                $operation,
                $configResult['error_code'],
                $configResult['message'],
                null,
                0.0
            );
        }

        if (
            $originId < self::MIN_ORIGIN_ID
            || $originId > self::MAX_LOCATION_ID
            || $destinationId < self::MIN_ORIGIN_ID
            || $destinationId > self::MAX_LOCATION_ID
            || $weightGrams < self::MIN_WEIGHT_GRAMS
            || $weightGrams > self::MAX_WEIGHT_GRAMS
            || trim($courier) === ''
        ) {
            return $this->failure(
                $operation,
                self::ERROR_INVALID_INPUT,
                'Parameter perhitungan estimasi ongkos kirim tidak valid.',
                null,
                0.0
            );
        }

        $canonicalCourier = $this->courierMapper->tryNormalizeLocalName($courier);
        if ($canonicalCourier === null || !$this->courierMapper->supportsCost($canonicalCourier)) {
            return $this->failure(
                $operation,
                self::ERROR_UNSUPPORTED_COURIER,
                'Ekspedisi yang dipilih belum didukung untuk estimasi ongkos kirim.',
                null,
                0.0
            );
        }

        $courierCode = $this->courierMapper->toCostCode($canonicalCourier);

        $budgetResult = $this->budget->reserve($operation);
        if (!$budgetResult['ok']) {
            $isExhausted = $budgetResult['status'] === ShippingRequestBudget::STATUS_EXHAUSTED;

            return $this->failure(
                $operation,
                $isExhausted ? self::ERROR_BUDGET_EXHAUSTED : self::ERROR_BUDGET_UNAVAILABLE,
                $isExhausted
                    ? 'Batas harian permintaan estimasi ongkos kirim sementara tercapai.'
                    : 'Pengaman kuota layanan pengiriman sedang tidak tersedia.',
                null,
                0.0
            );
        }

        $config = $configResult['config'];
        $url = $config['base_url'] . self::ENDPOINT_DOMESTIC_COST;
        $startedNs = hrtime(true);

        try {
            $response = $this->buildSafeHttpRequest($config)
                ->asForm()
                ->post($url, [
                    'origin' => $originId,
                    'destination' => $destinationId,
                    'weight' => $weightGrams,
                    'courier' => $courierCode,
                ]);
        } catch (\Throwable $e) {
            return $this->failure(
                $operation,
                self::ERROR_CONNECTION_FAILURE,
                'Layanan estimasi ongkos kirim sedang tidak dapat dihubungi.',
                null,
                $this->elapsedMs($startedNs),
                $e::class
            );
        }

        $elapsedMs = $this->elapsedMs($startedNs);
        $envelope = $this->validateResponseEnvelope($response);
        if (!$envelope['ok']) {
            return $this->failure(
                $operation,
                $envelope['error_code'],
                $envelope['message'],
                $envelope['http_status'],
                $elapsedMs
            );
        }

        $normalizedQuotes = [];
        foreach ($envelope['data'] as $item) {
            $normalized = $this->normalizeCostItem($item, $canonicalCourier, $courierCode);
            if ($normalized === null) {
                return $this->failure(
                    $operation,
                    self::ERROR_INVALID_RESPONSE,
                    'Format tarif pengiriman dari penyedia tidak valid.',
                    $response->status(),
                    $elapsedMs
                );
            }
            $normalizedQuotes[] = $normalized;
        }

        $this->recordDiagnostic($operation, $response->status(), $elapsedMs, 'success', null);

        return [
            'ok' => true,
            'error_code' => null,
            'message' => null,
            'http_status' => $response->status(),
            'data' => $normalizedQuotes,
        ];
    }

    /**
     * Track a shipment waybill via POST /track/waybill using provisional x-www-form-urlencoded placement.
     *
     * @return array{
     *   ok: bool,
     *   error_code: ?string,
     *   message: ?string,
     *   http_status: ?int,
     *   data: array{
     *     waybill_number?: string,
     *     courier_code?: string,
     *     delivered?: bool,
     *     summary_status?: string,
     *     delivery_status?: string
     *   }
     * }
     */
    public function trackWaybill(string $awb, string $courier, ?string $recipientPhoneLast5 = null): array
    {
        $operation = ShippingRequestBudget::OPERATION_TRACK_WAYBILL;

        $configResult = $this->validateConfiguration();
        if (!$configResult['valid']) {
            return $this->failure(
                $operation,
                $configResult['error_code'],
                $configResult['message'],
                null,
                0.0
            );
        }

        $trackingEnabled = config('services.rajaongkir.tracking.enabled');
        if ($trackingEnabled === false || $trackingEnabled === null) {
            return $this->failure(
                $operation,
                self::ERROR_TRACKING_DISABLED,
                'Fitur tracking pengiriman otomatis sedang dinonaktifkan.',
                null,
                0.0
            );
        }
        if ($trackingEnabled !== true) {
            return $this->failure(
                $operation,
                self::ERROR_CONFIGURATION_INVALID,
                'Konfigurasi aktivasi tracking pengiriman tidak valid.',
                null,
                0.0
            );
        }

        $normalizedAwb = $this->normalizeAwb($awb);
        if ($normalizedAwb === null || trim($courier) === '') {
            return $this->failure(
                $operation,
                self::ERROR_INVALID_INPUT,
                'Nomor resi atau ekspedisi untuk tracking tidak valid.',
                null,
                0.0
            );
        }

        $canonicalCourier = $this->courierMapper->tryNormalizeLocalName($courier);
        $trackingCode = $canonicalCourier !== null ? $this->courierMapper->toTrackingCode($canonicalCourier) : null;
        if (
            $canonicalCourier === null
            || !$this->courierMapper->supportsTracking($canonicalCourier)
            || $trackingCode === null
        ) {
            return $this->failure(
                $operation,
                self::ERROR_UNSUPPORTED_COURIER,
                'Ekspedisi ini belum didukung untuk tracking otomatis.',
                null,
                0.0
            );
        }

        $requiresPhone = $this->courierMapper->requiresRecipientPhoneLast5($canonicalCourier);
        if ($requiresPhone) {
            if (!is_string($recipientPhoneLast5) || preg_match('/\A[0-9]{5}\z/', $recipientPhoneLast5) !== 1) {
                return $this->failure(
                    $operation,
                    self::ERROR_INVALID_INPUT,
                    'Verifikasi 5 digit terakhir nomor telepon penerima tidak valid untuk tracking ekspedisi ini.',
                    null,
                    0.0
                );
            }
        }

        $budgetResult = $this->budget->reserve($operation);
        if (!$budgetResult['ok']) {
            $errorCode = match ($budgetResult['status']) {
                ShippingRequestBudget::STATUS_EXHAUSTED => self::ERROR_BUDGET_EXHAUSTED,
                ShippingRequestBudget::STATUS_TRACKING_BUDGET_BLOCKED => self::ERROR_TRACKING_BUDGET_BLOCKED,
                default => self::ERROR_BUDGET_UNAVAILABLE,
            };

            $message = match ($errorCode) {
                self::ERROR_BUDGET_EXHAUSTED => 'Batas harian permintaan layanan pengiriman sementara tercapai.',
                self::ERROR_TRACKING_BUDGET_BLOCKED => 'Kuota aman tracking pengiriman sementara tercapai untuk melindungi estimasi ongkir.',
                default => 'Pengaman kuota layanan pengiriman sedang tidak tersedia.',
            };

            return $this->failure($operation, $errorCode, $message, null, 0.0);
        }

        $formParams = [
            'awb' => $normalizedAwb,
            'courier' => $trackingCode,
        ];
        if ($requiresPhone) {
            $formParams['last_phone_number'] = $recipientPhoneLast5;
        }

        $config = $configResult['config'];
        $url = $config['base_url'] . self::ENDPOINT_TRACK_WAYBILL;
        $startedNs = hrtime(true);

        try {
            $response = $this->buildSafeHttpRequest($config)
                ->asForm()
                ->post($url, $formParams);
        } catch (\Throwable $e) {
            return $this->failure(
                $operation,
                self::ERROR_CONNECTION_FAILURE,
                'Layanan tracking pengiriman sedang tidak dapat dihubungi.',
                null,
                $this->elapsedMs($startedNs),
                $e::class
            );
        }

        $elapsedMs = $this->elapsedMs($startedNs);
        $envelope = $this->validateResponseEnvelope($response, true);
        if (!$envelope['ok']) {
            return $this->failure(
                $operation,
                $envelope['error_code'],
                $envelope['message'],
                $envelope['http_status'],
                $elapsedMs
            );
        }

        $parsed = $this->normalizeTrackingData($envelope['data'], $normalizedAwb, $trackingCode);
        if (!$parsed['ok']) {
            return $this->failure(
                $operation,
                $parsed['error_code'],
                $parsed['message'],
                $response->status(),
                $elapsedMs
            );
        }

        $this->recordDiagnostic($operation, $response->status(), $elapsedMs, 'success', null);

        return [
            'ok' => true,
            'error_code' => null,
            'message' => null,
            'http_status' => $response->status(),
            'data' => $parsed['data'],
        ];
    }

    /**
     * @return array{
     *   valid: bool,
     *   error_code?: string,
     *   message?: string,
     *   config?: array{
     *     api_key: string,
     *     base_url: string,
     *     connect_timeout: int,
     *     timeout: int
     *   }
     * }
     */
    private function validateConfiguration(): array
    {
        $enabled = config('services.rajaongkir.enabled');
        if ($enabled === false || $enabled === null) {
            return [
                'valid' => false,
                'error_code' => self::ERROR_INTEGRATION_DISABLED,
                'message' => 'Integrasi layanan ongkos kirim sedang dinonaktifkan.',
            ];
        }
        if ($enabled !== true) {
            return [
                'valid' => false,
                'error_code' => self::ERROR_CONFIGURATION_INVALID,
                'message' => 'Konfigurasi aktivasi layanan ongkos kirim tidak valid.',
            ];
        }

        $apiKey = config('services.rajaongkir.api_key');
        if ($apiKey === null) {
            return [
                'valid' => false,
                'error_code' => self::ERROR_CONFIGURATION_MISSING,
                'message' => 'Kredensial layanan ongkos kirim belum dikonfigurasi.',
            ];
        }
        if (!is_string($apiKey)) {
            return [
                'valid' => false,
                'error_code' => self::ERROR_CONFIGURATION_INVALID,
                'message' => 'Format kredensial layanan ongkos kirim tidak valid.',
            ];
        }
        $trimmedKey = trim($apiKey);
        if ($trimmedKey === '') {
            return [
                'valid' => false,
                'error_code' => self::ERROR_CONFIGURATION_MISSING,
                'message' => 'Kredensial layanan ongkos kirim belum dikonfigurasi.',
            ];
        }
        if (preg_match('/[\r\n\0]/', $apiKey) === 1 || $trimmedKey !== $apiKey) {
            return [
                'valid' => false,
                'error_code' => self::ERROR_CONFIGURATION_INVALID,
                'message' => 'Format kredensial layanan ongkos kirim tidak valid.',
            ];
        }

        $baseUrl = config('services.rajaongkir.base_url');
        if ($baseUrl === null || (is_string($baseUrl) && trim($baseUrl) === '')) {
            return [
                'valid' => false,
                'error_code' => self::ERROR_CONFIGURATION_MISSING,
                'message' => 'URL dasar layanan ongkos kirim belum dikonfigurasi.',
            ];
        }
        $normalizedBaseUrl = $this->validateBaseUrl($baseUrl);
        if ($normalizedBaseUrl === null) {
            return [
                'valid' => false,
                'error_code' => self::ERROR_CONFIGURATION_INVALID,
                'message' => 'Konfigurasi URL dasar layanan ongkos kirim tidak diizinkan.',
            ];
        }

        $connectTimeout = $this->parsePositiveConfigInt(
            config('services.rajaongkir.connect_timeout'),
            self::MIN_CONNECT_TIMEOUT_SECONDS,
            self::MAX_CONNECT_TIMEOUT_SECONDS
        );
        $timeout = $this->parsePositiveConfigInt(
            config('services.rajaongkir.timeout'),
            self::MIN_TIMEOUT_SECONDS,
            self::MAX_TIMEOUT_SECONDS
        );

        if ($connectTimeout === null || $timeout === null || $connectTimeout > $timeout) {
            return [
                'valid' => false,
                'error_code' => self::ERROR_CONFIGURATION_INVALID,
                'message' => 'Konfigurasi batas waktu layanan ongkos kirim tidak valid.',
            ];
        }

        return [
            'valid' => true,
            'config' => [
                'api_key' => $trimmedKey,
                'base_url' => $normalizedBaseUrl,
                'connect_timeout' => $connectTimeout,
                'timeout' => $timeout,
            ],
        ];
    }

    private function validateBaseUrl(mixed $baseUrl): ?string
    {
        if (!is_string($baseUrl)) {
            return null;
        }

        $trimmed = trim($baseUrl);
        if ($trimmed === '' || preg_match('/[\s?#\0@\\\\]/', $trimmed) === 1) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return null;
        }

        if (
            strtolower((string) ($parts['scheme'] ?? '')) !== self::ALLOWED_SCHEME
            || strtolower((string) ($parts['host'] ?? '')) !== self::ALLOWED_HOST
            || isset($parts['port'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            return null;
        }

        $path = '/' . trim((string) ($parts['path'] ?? ''), '/');
        if ($path !== self::ALLOWED_BASE_PATH) {
            return null;
        }

        return self::ALLOWED_SCHEME . '://' . self::ALLOWED_HOST . self::ALLOWED_BASE_PATH;
    }

    private function parsePositiveConfigInt(mixed $value, int $min, int $max): ?int
    {
        if (is_int($value)) {
            return ($value >= $min && $value <= $max) ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9]\d*$/', $value) === 1) {
            $intVal = (int) $value;
            if ((string) $intVal === $value && $intVal >= $min && $intVal <= $max) {
                return $intVal;
            }
        }

        return null;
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
        if ($length < self::MIN_SEARCH_LENGTH || $length > self::MAX_SEARCH_LENGTH) {
            return null;
        }

        // Reject URL-like fragments, query delimiters, or symbol-only strings before HTTP dispatch.
        if (preg_match('/[?#&=\\\\\/]/u', $collapsed) === 1 || preg_match('/https?:/i', $collapsed) === 1) {
            return null;
        }

        if (preg_match('/[\p{L}\p{N}]/u', $collapsed) !== 1) {
            return null;
        }

        return $collapsed;
    }

    /**
     * @param array{api_key: string, base_url: string, connect_timeout: int, timeout: int} $config
     */
    private function buildSafeHttpRequest(array $config): \Illuminate\Http\Client\PendingRequest
    {
        return Http::acceptJson()
            ->withHeaders(['key' => $config['api_key']])
            ->connectTimeout($config['connect_timeout'])
            ->timeout($config['timeout'])
            ->withoutRedirecting()
            ->withOptions([
                'verify' => true,
                'allow_redirects' => false,
            ]);
    }

    /**
     * @return array{ok: true, data: list<mixed>|\stdClass}|array{ok: false, error_code: string, message: string, http_status: int}
     */
    private function validateResponseEnvelope(Response $response, bool $expectObjectData = false): array
    {
        $status = $response->status();

        if ($status === 401 || $status === 403) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_AUTHENTICATION_FAILED,
                'message' => 'Otentikasi ke penyedia layanan pengiriman gagal.',
                'http_status' => $status,
            ];
        }

        if ($status === 429) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_RATE_LIMITED,
                'message' => 'Layanan penyedia pengiriman sedang padat. Silakan coba lagi beberapa saat.',
                'http_status' => $status,
            ];
        }

        if ($status >= 500 && $status <= 599) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_PROVIDER_UNAVAILABLE,
                'message' => 'Penyedia layanan pengiriman sedang mengalami gangguan sementara.',
                'http_status' => $status,
            ];
        }

        if ($status >= 300 && $status <= 399) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Respons pengalihan dari penyedia layanan pengiriman ditolak.',
                'http_status' => $status,
            ];
        }

        if ($status >= 400 && $status <= 499) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_PROVIDER_REJECTED,
                'message' => 'Permintaan ditolak oleh penyedia layanan pengiriman.',
                'http_status' => $status,
            ];
        }

        if ($status !== 200) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Status respons penyedia layanan pengiriman tidak valid.',
                'http_status' => $status,
            ];
        }

        try {
            // Decode preserving JSON object (\stdClass) vs JSON array (array) distinction (B-01).
            $decoded = json_decode($response->body(), false, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Respons JSON dari penyedia layanan pengiriman tidak valid.',
                'http_status' => $status,
            ];
        }

        if (!($decoded instanceof \stdClass)) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Struktur respons penyedia layanan pengiriman tidak valid.',
                'http_status' => $status,
            ];
        }

        $meta = property_exists($decoded, 'meta') ? $decoded->meta : null;
        if (!($meta instanceof \stdClass) || !property_exists($meta, 'code') || !is_int($meta->code) || !property_exists($meta, 'status')) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Metadata respons penyedia layanan pengiriman tidak valid.',
                'http_status' => $status,
            ];
        }

        // S-02: Accept ONLY documented 'success' string or boolean true for success,
        // and 'error'/'failed' or boolean false for provider failure. Reject arbitrary truthy values.
        $rawStatus = $meta->status;
        $statusKind = match (true) {
            $rawStatus === 'success' || $rawStatus === true => 'success',
            $rawStatus === 'error' || $rawStatus === 'failed' || $rawStatus === false => 'failure',
            default => 'invalid',
        };

        if ($statusKind === 'invalid') {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Indikator status penyedia layanan pengiriman tidak valid.',
                'http_status' => $status,
            ];
        }

        $metaCode = $meta->code;
        if (($statusKind === 'success' && $metaCode !== 200) || ($statusKind === 'failure' && $metaCode === 200)) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Indikator status penyedia layanan pengiriman saling bertentangan.',
                'http_status' => $status,
            ];
        }

        if ($statusKind === 'failure') {
            return [
                'ok' => false,
                'error_code' => self::ERROR_PROVIDER_REJECTED,
                'message' => 'Permintaan ditolak oleh penyedia layanan pengiriman.',
                'http_status' => $status,
            ];
        }

        if ($expectObjectData) {
            // Successful tracking data MUST be a literal JSON object (\stdClass), never a JSON array or null.
            if (!property_exists($decoded, 'data') || !($decoded->data instanceof \stdClass)) {
                return [
                    'ok' => false,
                    'error_code' => self::ERROR_INVALID_RESPONSE,
                    'message' => 'Payload data tracking dari penyedia pengiriman tidak valid.',
                    'http_status' => $status,
                ];
            }
        } else {
            // Successful location/cost data MUST be a literal JSON array (list), never {} or {"0": {...}} or null.
            if (!property_exists($decoded, 'data') || !is_array($decoded->data)) {
                return [
                    'ok' => false,
                    'error_code' => self::ERROR_INVALID_RESPONSE,
                    'message' => 'Payload data penyedia layanan pengiriman tidak valid.',
                    'http_status' => $status,
                ];
            }
        }

        return [
            'ok' => true,
            'data' => $decoded->data,
        ];
    }

    private function normalizeAwb(string $awb): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/u', $awb) === 1) {
            return null;
        }

        $trimmed = trim($awb);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > self::MAX_AWB_LENGTH) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @return array{ok: true, data: array{waybill_number: string, courier_code: string, delivered: bool, summary_status: string, delivery_status: string}}|array{ok: false, error_code: string, message: string}
     */
    private function normalizeTrackingData(\stdClass $data, string $expectedAwb, string $expectedCourierCode): array
    {
        if (!property_exists($data, 'delivered') || !is_bool($data->delivered)) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Status pengiriman delivered dari penyedia tidak valid.',
            ];
        }

        if (!property_exists($data, 'summary') || !($data->summary instanceof \stdClass)) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Ringkasan tracking dari penyedia tidak valid.',
            ];
        }

        if (!property_exists($data, 'delivery_status') || !($data->delivery_status instanceof \stdClass)) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Status pengantaran tracking dari penyedia tidak valid.',
            ];
        }

        if (property_exists($data, 'details') && $data->details !== null) {
            if (!($data->details instanceof \stdClass)) {
                return [
                    'ok' => false,
                    'error_code' => self::ERROR_INVALID_RESPONSE,
                    'message' => 'Detail tracking dari penyedia tidak valid.',
                ];
            }
            if (property_exists($data->details, 'waybill_number') && $data->details->waybill_number !== null) {
                $detailsAwb = $this->parseRequiredNonEmptyString($data->details->waybill_number);
                if ($detailsAwb === null) {
                    return [
                        'ok' => false,
                        'error_code' => self::ERROR_INVALID_RESPONSE,
                        'message' => 'Nomor resi pada detail tracking tidak valid.',
                    ];
                }
                if ($detailsAwb !== $expectedAwb) {
                    return [
                        'ok' => false,
                        'error_code' => self::ERROR_IDENTITY_MISMATCH,
                        'message' => 'Nomor resi pada detail tracking tidak sesuai.',
                    ];
                }
            }
        }

        if (property_exists($data, 'manifest') && $data->manifest !== null && !is_array($data->manifest)) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Riwayat manifes tracking dari penyedia tidak valid.',
            ];
        }

        $summary = $data->summary;
        $delivery = $data->delivery_status;

        $returnedAwb = $this->parseRequiredNonEmptyString($summary->waybill_number ?? null);
        $returnedCourierCode = $this->parseRequiredNonEmptyString($summary->courier_code ?? null);
        $rawSummaryStatus = $this->parseRequiredNonEmptyString($summary->status ?? null);
        $rawDeliveryStatus = $this->parseRequiredNonEmptyString($delivery->status ?? null);

        if ($returnedAwb === null || $returnedCourierCode === null || $rawSummaryStatus === null || $rawDeliveryStatus === null) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INVALID_RESPONSE,
                'message' => 'Field wajib tracking dari penyedia tidak lengkap.',
            ];
        }

        if ($returnedAwb !== $expectedAwb || strtolower($returnedCourierCode) !== $expectedCourierCode) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_IDENTITY_MISMATCH,
                'message' => 'Identitas resi atau kurir pada respons tracking tidak sesuai.',
            ];
        }

        $summaryStatus = $this->normalizeTrackingStatusLabel($rawSummaryStatus);
        $deliveryStatus = $this->normalizeTrackingStatusLabel($rawDeliveryStatus);
        $delivered = $data->delivered;

        if ($summaryStatus !== $deliveryStatus) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INCONSISTENT_TRACKING,
                'message' => 'Indikator status ringkasan dan status pengantaran tidak konsisten.',
            ];
        }

        if ($delivered && ($summaryStatus !== 'DELIVERED' || $deliveryStatus !== 'DELIVERED')) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INCONSISTENT_TRACKING,
                'message' => 'Indikator delivered bertentangan dengan status pengiriman.',
            ];
        }

        if (!$delivered && ($summaryStatus === 'DELIVERED' || $deliveryStatus === 'DELIVERED')) {
            return [
                'ok' => false,
                'error_code' => self::ERROR_INCONSISTENT_TRACKING,
                'message' => 'Status DELIVERED bertentangan dengan indikator delivered bernilai false.',
            ];
        }

        return [
            'ok' => true,
            'data' => [
                'waybill_number' => $returnedAwb,
                'courier_code' => strtolower($returnedCourierCode),
                'delivered' => $delivered,
                'summary_status' => $summaryStatus,
                'delivery_status' => $deliveryStatus,
            ],
        ];
    }

    private function normalizeTrackingStatusLabel(string $status): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($status));

        return strtoupper($collapsed ?? trim($status));
    }

    /**
     * @return array{
     *   id: int,
     *   label: string,
     *   province_name: string,
     *   city_name: string,
     *   district_name: string,
     *   subdistrict_name: string,
     *   zip_code: ?string
     * }|null
     */
    private function normalizeDestinationItem(mixed $rawItem): ?array
    {
        if (!($rawItem instanceof \stdClass)) {
            return null;
        }
        $item = get_object_vars($rawItem);

        $id = $this->parsePositiveDestinationId($item['id'] ?? null);
        $label = $this->parseRequiredNonEmptyString($item['label'] ?? null);
        $province = $this->parseRequiredNonEmptyString($item['province_name'] ?? null);
        $city = $this->parseRequiredNonEmptyString($item['city_name'] ?? null);
        $district = $this->parseStringField($item['district_name'] ?? null);
        $subdistrict = $this->parseStringField($item['subdistrict_name'] ?? null);

        if ($id === null || $label === null || $province === null || $city === null || $district === null || $subdistrict === null) {
            return null;
        }

        $zipCodeRaw = $item['zip_code'] ?? null;
        if ($zipCodeRaw === null) {
            $zipCode = null;
        } elseif (is_string($zipCodeRaw)) {
            $trimmedZip = trim($zipCodeRaw);
            $zipCode = $trimmedZip === '' ? null : $trimmedZip;
        } else {
            return null;
        }

        return [
            'id' => $id,
            'label' => $label,
            'province_name' => $province,
            'city_name' => $city,
            'district_name' => $district,
            'subdistrict_name' => $subdistrict,
            'zip_code' => $zipCode,
        ];
    }

    /**
     * @return array{
     *   courier: string,
     *   courier_code: string,
     *   service: string,
     *   description: string,
     *   cost_idr: int,
     *   etd: ?string
     * }|null
     */
    private function normalizeCostItem(mixed $rawItem, string $canonicalCourier, string $expectedCourierCode): ?array
    {
        if (!($rawItem instanceof \stdClass)) {
            return null;
        }
        $item = get_object_vars($rawItem);

        if (array_key_exists('costs', $item)) {
            return null;
        }

        $returnedCode = $this->parseRequiredNonEmptyString($item['code'] ?? null);
        if ($returnedCode === null || strtolower($returnedCode) !== $expectedCourierCode) {
            return null;
        }

        $service = $this->parseRequiredNonEmptyString($item['service'] ?? null);
        if ($service === null) {
            return null;
        }

        $description = '';
        if (array_key_exists('description', $item) && $item['description'] !== null) {
            $parsedDesc = $this->parseStringField($item['description']);
            if ($parsedDesc === null) {
                return null;
            }
            $description = $parsedDesc;
        }

        $costIdr = $this->parseExactWholeIdr($item['cost'] ?? null);
        if ($costIdr === null) {
            return null;
        }

        $etd = null;
        if (array_key_exists('etd', $item) && $item['etd'] !== null) {
            if (!is_string($item['etd'])) {
                return null;
            }
            $trimmedEtd = trim($item['etd']);
            $etd = ($trimmedEtd === '' || $trimmedEtd === '-') ? null : $trimmedEtd;
        }

        return [
            'courier' => $canonicalCourier,
            'courier_code' => $expectedCourierCode,
            'service' => $service,
            'description' => $description,
            'cost_idr' => $costIdr,
            'etd' => $etd,
        ];
    }

    private function parsePositiveDestinationId(mixed $value): ?int
    {
        if (is_int($value)) {
            return ($value >= self::MIN_ORIGIN_ID && $value <= self::MAX_LOCATION_ID) ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9]\d{0,9}$/', $value) === 1) {
            $intVal = (int) $value;
            if ((string) $intVal === $value && $intVal >= self::MIN_ORIGIN_ID && $intVal <= self::MAX_LOCATION_ID) {
                return $intVal;
            }
        }

        return null;
    }

    /**
     * Validate exact positive whole-IDR cost without float coercion or lossy rounding.
     *
     * Zero-cost quotations are rejected because domestic courier quotes in IDR must be >= 1.
     */
    private function parseExactWholeIdr(mixed $value): ?int
    {
        if (is_int($value)) {
            return ($value >= self::MIN_COST_IDR && $value <= self::MAX_COST_IDR) ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9]\d{0,9}$/', $value) === 1) {
            $intVal = (int) $value;
            if ((string) $intVal === $value && $intVal >= self::MIN_COST_IDR && $intVal <= self::MAX_COST_IDR) {
                return $intVal;
            }
        }

        return null;
    }

    private function parseRequiredNonEmptyString(mixed $value): ?string
    {
        $parsed = $this->parseStringField($value);
        if ($parsed === null || $parsed === '') {
            return null;
        }

        return $parsed;
    }

    private function parseStringField(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        return trim($value);
    }

    private function elapsedMs(int $startedNs): float
    {
        return round((hrtime(true) - $startedNs) / 1_000_000, 2);
    }

    /**
     * @return array{ok: false, error_code: string, message: string, http_status: ?int, data: list<never>}
     */
    private function failure(
        string $operation,
        string $errorCode,
        string $message,
        ?int $httpStatus,
        float $elapsedMs,
        ?string $errorClass = null
    ): array {
        $this->recordDiagnostic($operation, $httpStatus, $elapsedMs, $errorCode, $errorClass);

        return [
            'ok' => false,
            'error_code' => $errorCode,
            'message' => $message,
            'http_status' => $httpStatus,
            'data' => [],
        ];
    }

    private function recordDiagnostic(
        string $operation,
        ?int $httpStatus,
        float $elapsedMs,
        string $result,
        ?string $errorClass
    ): void {
        try {
            Log::info('RajaOngkir shipping request diagnostic', [
                'provider' => self::PROVIDER_NAME,
                'operation' => $operation,
                'http_status' => $httpStatus,
                'elapsed_ms' => $elapsedMs,
                'result' => $result,
                'error_class' => $errorClass,
            ]);
        } catch (\Throwable) {
            // Diagnostic logging failure must never alter the sanitized shipping result contract.
        }
    }
}
