<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Deterministic, dependency-free courier mapping and capability registry
 * for RajaOngkir by Komerce — API Shipping Cost.
 *
 * Keeps local stored display values ('JNE', 'J&T Express', 'SiCepat'),
 * provider cost codes, documented tracking capabilities, and runtime
 * account entitlement strictly separated.
 */
class CourierMapper
{
    public const CANONICAL_COURIERS = [
        'JNE',
        'J&T Express',
        'SiCepat',
    ];

    /**
     * Explicit alias map (normalized lowercase single-spaced keys -> canonical local display name).
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'jne' => 'JNE',
        'jalur nugraha ekakurir' => 'JNE',
        'j&t express' => 'J&T Express',
        'j&t' => 'J&T Express',
        'jnt' => 'J&T Express',
        'jnt express' => 'J&T Express',
        'sicepat' => 'SiCepat',
        'sicepat ekspres' => 'SiCepat',
        'sicepat express' => 'SiCepat',
    ];

    /**
     * Static capability metadata per canonical courier.
     *
     * Note: supports_tracking reflects documented provider/application capability,
     * NOT verified account entitlement or live endpoint availability.
     *
     * @var array<string, array{
     *   cost_code: string,
     *   tracking_code: ?string,
     *   recognized_provider_tracking_code: string,
     *   supports_cost: bool,
     *   supports_tracking: bool,
     *   requires_recipient_phone_last5: bool,
     *   tracking_restriction_reason: ?string
     * }>
     */
    private const CAPABILITIES = [
        'JNE' => [
            'cost_code' => 'jne',
            'tracking_code' => 'jne',
            'recognized_provider_tracking_code' => 'jne',
            'supports_cost' => true,
            'supports_tracking' => true,
            'requires_recipient_phone_last5' => true,
            'tracking_restriction_reason' => null,
        ],
        'J&T Express' => [
            'cost_code' => 'jnt',
            'tracking_code' => 'jnt',
            'recognized_provider_tracking_code' => 'jnt',
            'supports_cost' => true,
            'supports_tracking' => true,
            'requires_recipient_phone_last5' => false,
            'tracking_restriction_reason' => null,
        ],
        'SiCepat' => [
            'cost_code' => 'sicepat',
            'tracking_code' => null,
            'recognized_provider_tracking_code' => 'sicepat',
            'supports_cost' => true,
            'supports_tracking' => false,
            'requires_recipient_phone_last5' => false,
            'tracking_restriction_reason' => 'temporarily_disabled_provider_3pl_unavailable',
        ],
    ];

    /**
     * Return the canonical local display courier list preserved by WeCare.
     *
     * @return list<string>
     */
    public function supportedLocalCouriers(): array
    {
        return self::CANONICAL_COURIERS;
    }

    /**
     * Determine whether an input string matches an explicitly supported courier alias.
     */
    public function isRecognized(string $courier): bool
    {
        return $this->tryNormalizeLocalName($courier) !== null;
    }

    /**
     * Resolve an input string to its canonical local display value, or null when unrecognized.
     */
    public function tryNormalizeLocalName(string $courier): ?string
    {
        $normalizedKey = $this->normalizeLookupKey($courier);
        if ($normalizedKey === '') {
            return null;
        }

        return self::ALIASES[$normalizedKey] ?? null;
    }

    /**
     * Normalize an input string to its canonical local display value ('JNE', 'J&T Express', 'SiCepat').
     *
     * @throws InvalidArgumentException when the courier is empty or unrecognized.
     */
    public function normalizeLocalName(string $courier): string
    {
        $canonical = $this->tryNormalizeLocalName($courier);
        if ($canonical === null) {
            throw new InvalidArgumentException('Unsupported courier name.');
        }

        return $canonical;
    }

    /**
     * Map a recognized local courier name or alias to its RajaOngkir Shipping Cost code.
     *
     * @throws InvalidArgumentException when the courier is unrecognized or does not support cost lookup.
     */
    public function toCostCode(string $courier): string
    {
        $canonical = $this->normalizeLocalName($courier);
        $meta = self::CAPABILITIES[$canonical];

        if (!$meta['supports_cost']) {
            throw new InvalidArgumentException('Courier does not support domestic cost calculation.');
        }

        return $meta['cost_code'];
    }

    /**
     * Return the usable RajaOngkir tracking code when automatic tracking capability is enabled,
     * or null when disabled (e.g. SiCepat) or unrecognized.
     *
     * Future tracking dispatch MUST use this method and never dispatch when null is returned.
     */
    public function toTrackingCode(string $courier): ?string
    {
        $canonical = $this->tryNormalizeLocalName($courier);
        if ($canonical === null) {
            return null;
        }

        $meta = self::CAPABILITIES[$canonical];

        return $meta['supports_tracking'] ? $meta['tracking_code'] : null;
    }

    /**
     * Return the provider's recognized tracking code for documentation/reference awareness only.
     *
     * NOT for tracking dispatch: returns 'sicepat' even though automatic SiCepat tracking is disabled.
     */
    public function recognizedProviderTrackingCode(string $courier): ?string
    {
        $canonical = $this->tryNormalizeLocalName($courier);
        if ($canonical === null) {
            return null;
        }

        return self::CAPABILITIES[$canonical]['recognized_provider_tracking_code'];
    }

    /**
     * Whether the courier is supported for domestic shipping cost calculation.
     */
    public function supportsCost(string $courier): bool
    {
        $canonical = $this->tryNormalizeLocalName($courier);
        if ($canonical === null) {
            return false;
        }

        return self::CAPABILITIES[$canonical]['supports_cost'];
    }

    /**
     * Whether automatic AWB tracking is enabled in implementation capability metadata.
     *
     * Does NOT assert runtime integration activation, Starter account entitlement,
     * or live upstream courier availability.
     */
    public function supportsTracking(string $courier): bool
    {
        $canonical = $this->tryNormalizeLocalName($courier);
        if ($canonical === null) {
            return false;
        }

        return self::CAPABILITIES[$canonical]['supports_tracking'];
    }

    /**
     * Whether RajaOngkir tracking documentation requires recipient's last 5 phone digits (JNE).
     */
    public function requiresRecipientPhoneLast5(string $courier): bool
    {
        $canonical = $this->tryNormalizeLocalName($courier);
        if ($canonical === null) {
            return false;
        }

        return self::CAPABILITIES[$canonical]['requires_recipient_phone_last5'];
    }

    /**
     * Return a deterministic capability summary for a recognized courier, or null if unrecognized.
     *
     * @return array{
     *   canonical_name: string,
     *   cost_code: string,
     *   tracking_code: ?string,
     *   recognized_provider_tracking_code: string,
     *   supports_cost: bool,
     *   supports_tracking: bool,
     *   requires_recipient_phone_last5: bool,
     *   tracking_restriction_reason: ?string,
     *   account_entitlement_verified: bool
     * }|null
     */
    public function describeCapabilities(string $courier): ?array
    {
        $canonical = $this->tryNormalizeLocalName($courier);
        if ($canonical === null) {
            return null;
        }

        $meta = self::CAPABILITIES[$canonical];

        return [
            'canonical_name' => $canonical,
            'cost_code' => $meta['cost_code'],
            'tracking_code' => $meta['tracking_code'],
            'recognized_provider_tracking_code' => $meta['recognized_provider_tracking_code'],
            'supports_cost' => $meta['supports_cost'],
            'supports_tracking' => $meta['supports_tracking'],
            'requires_recipient_phone_last5' => $meta['requires_recipient_phone_last5'],
            'tracking_restriction_reason' => $meta['tracking_restriction_reason'],
            'account_entitlement_verified' => false,
        ];
    }

    private function normalizeLookupKey(string $courier): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($courier));

        return strtolower($collapsed ?? '');
    }
}
