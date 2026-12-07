<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;

/**
 * Shared, concurrency-aware rolling-window dispatch budget for RajaOngkir API calls.
 *
 * Counts actual outbound provider dispatch attempts (including failed attempts)
 * across location search, domestic cost calculations, and AWB tracking before HTTP
 * execution, protects interactive location/cost capacity via a conservative tracking
 * admission ceiling, releases locks before HTTP I/O, and fails closed on store errors.
 */
class ShippingRequestBudget
{
    public const CACHE_KEY_ATTEMPTS = 'rajaongkir:budget:v1:attempts';

    public const CACHE_KEY_LOCK = 'rajaongkir:budget:v1:lock';

    public const OPERATION_TRACK_WAYBILL = 'track_waybill';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_EXHAUSTED = 'budget_exhausted';

    public const STATUS_TRACKING_BUDGET_BLOCKED = 'tracking_budget_blocked';

    public const STATUS_UNAVAILABLE = 'budget_unavailable';

    /**
     * Reserve 1 outbound provider attempt slot inside the rolling window.
     *
     * @return array{ok: bool, status: string, remaining: int, count: int, limit: int}
     */
    public function reserve(string $operation): array
    {
        $maxAttempts = $this->parseConfigInt(config('services.rajaongkir.budget.max_attempts_per_24h', 60), 1, 10000);
        $windowSeconds = $this->parseConfigInt(config('services.rajaongkir.budget.window_seconds', 86400), 1, 2592000);
        $lockSeconds = $this->parseConfigInt(config('services.rajaongkir.budget.lock_seconds', 5), 1, 300);
        $lockWaitSeconds = $this->parseConfigInt(config('services.rajaongkir.budget.lock_wait_seconds', 2), 0, 60);

        if ($maxAttempts === null || $windowSeconds === null || $lockSeconds === null || $lockWaitSeconds === null) {
            return [
                'ok' => false,
                'status' => self::STATUS_UNAVAILABLE,
                'remaining' => 0,
                'count' => 0,
                'limit' => max(0, (int) config('services.rajaongkir.budget.max_attempts_per_24h', 0)),
            ];
        }

        $isTracking = $operation === self::OPERATION_TRACK_WAYBILL;
        $effectiveTrackingLimit = null;
        if ($isTracking) {
            $trackingCeiling = $this->parseConfigInt(config('services.rajaongkir.budget.tracking_ceiling', 30), 1, 10000);
            $protectedCapacity = $this->parseConfigInt(config('services.rajaongkir.budget.tracking_protected_capacity', 30), 0, 10000);
            if ($trackingCeiling === null || $protectedCapacity === null) {
                return [
                    'ok' => false,
                    'status' => self::STATUS_UNAVAILABLE,
                    'remaining' => 0,
                    'count' => 0,
                    'limit' => $maxAttempts,
                ];
            }

            // Conservative tracking admission: never exceed ceiling or consume protected interactive capacity.
            $effectiveTrackingLimit = min($trackingCeiling, max(0, $maxAttempts - $protectedCapacity));
        }

        try {
            $store = $this->resolveStore();
            $lock = $store->lock(self::CACHE_KEY_LOCK, $lockSeconds);
            $acquired = $lockWaitSeconds > 0 ? $lock->block($lockWaitSeconds) : $lock->get();

            if (!$acquired) {
                return [
                    'ok' => false,
                    'status' => self::STATUS_UNAVAILABLE,
                    'remaining' => 0,
                    'count' => 0,
                    'limit' => $maxAttempts,
                ];
            }

            $result = [
                'ok' => false,
                'status' => self::STATUS_UNAVAILABLE,
                'remaining' => 0,
                'count' => 0,
                'limit' => $maxAttempts,
            ];
            $released = false;

            try {
                $now = now('UTC')->timestamp;
                $cutoff = $now - $windowSeconds;
                $raw = $store->get(self::CACHE_KEY_ATTEMPTS, []);

                if (is_array($raw)) {
                    $activeTimestamps = [];
                    $validEntries = true;
                    foreach ($raw as $entry) {
                        if (!is_int($entry)) {
                            $validEntries = false;
                            break;
                        }
                        if ($entry > $cutoff && $entry <= $now + 60) {
                            $activeTimestamps[] = $entry;
                        }
                    }

                    if ($validEntries) {
                        $currentCount = count($activeTimestamps);
                        if ($currentCount >= $maxAttempts) {
                            // Optional pruning of expired timestamps must never fail-open if the write fails.
                            try {
                                $store->put(self::CACHE_KEY_ATTEMPTS, $activeTimestamps, $windowSeconds);
                            } catch (\Throwable) {
                                // Budget remains exhausted even if pruning write fails.
                            }

                            $result = [
                                'ok' => false,
                                'status' => self::STATUS_EXHAUSTED,
                                'remaining' => 0,
                                'count' => $currentCount,
                                'limit' => $maxAttempts,
                            ];
                        } elseif ($isTracking && $currentCount >= $effectiveTrackingLimit) {
                            // Optional pruning must never allow tracking beyond protected floor.
                            try {
                                $store->put(self::CACHE_KEY_ATTEMPTS, $activeTimestamps, $windowSeconds);
                            } catch (\Throwable) {
                                // Tracking admission remains denied.
                            }

                            $result = [
                                'ok' => false,
                                'status' => self::STATUS_TRACKING_BUDGET_BLOCKED,
                                'remaining' => max(0, $maxAttempts - $currentCount),
                                'count' => $currentCount,
                                'limit' => $maxAttempts,
                            ];
                        } else {
                            $activeTimestamps[] = $now;
                            $stored = $store->put(self::CACHE_KEY_ATTEMPTS, $activeTimestamps, $windowSeconds);

                            if ($stored === true) {
                                $newCount = count($activeTimestamps);
                                $result = [
                                    'ok' => true,
                                    'status' => self::STATUS_RESERVED,
                                    'remaining' => max(0, $maxAttempts - $newCount),
                                    'count' => $newCount,
                                    'limit' => $maxAttempts,
                                ];
                            }
                        }
                    }
                }
            } finally {
                try {
                    $released = ($lock->release() === true);
                } catch (\Throwable) {
                    $released = false;
                }
            }

            // Treat failed or lost lock release conservatively: never report an unconfirmed reservation.
            if ($result['ok'] === true && !$released) {
                return [
                    'ok' => false,
                    'status' => self::STATUS_UNAVAILABLE,
                    'remaining' => 0,
                    'count' => 0,
                    'limit' => $maxAttempts,
                ];
            }

            return $result;
        } catch (\Throwable) {
            return [
                'ok' => false,
                'status' => self::STATUS_UNAVAILABLE,
                'remaining' => 0,
                'count' => 0,
                'limit' => $maxAttempts,
            ];
        }
    }

    /**
     * Read-only inspection of current rolling-window attempts without reserving a slot.
     *
     * @return array{ok: bool, count: int, remaining: int, limit: int}
     */
    public function snapshot(): array
    {
        $maxAttempts = $this->parseConfigInt(config('services.rajaongkir.budget.max_attempts_per_24h', 60), 1, 10000);
        $windowSeconds = $this->parseConfigInt(config('services.rajaongkir.budget.window_seconds', 86400), 1, 2592000);

        if ($maxAttempts === null || $windowSeconds === null) {
            return ['ok' => false, 'count' => 0, 'remaining' => 0, 'limit' => 0];
        }

        try {
            $store = $this->resolveStore();
            $now = now('UTC')->timestamp;
            $cutoff = $now - $windowSeconds;
            $raw = $store->get(self::CACHE_KEY_ATTEMPTS, []);
            if (!is_array($raw)) {
                return ['ok' => false, 'count' => 0, 'remaining' => 0, 'limit' => $maxAttempts];
            }

            $count = 0;
            foreach ($raw as $entry) {
                if (!is_int($entry)) {
                    return ['ok' => false, 'count' => 0, 'remaining' => 0, 'limit' => $maxAttempts];
                }
                if ($entry > $cutoff && $entry <= $now + 60) {
                    $count++;
                }
            }

            return [
                'ok' => true,
                'count' => $count,
                'remaining' => max(0, $maxAttempts - $count),
                'limit' => $maxAttempts,
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'count' => 0, 'remaining' => 0, 'limit' => $maxAttempts];
        }
    }

    public function configuredStoreName(): string
    {
        $storeName = config('services.rajaongkir.budget.store');

        return is_string($storeName) && trim($storeName) !== ''
            ? trim($storeName)
            : (string) config('cache.default', 'database');
    }

    private function parseConfigInt(mixed $value, int $min, int $max): ?int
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

    private function resolveStore(): CacheRepository
    {
        $storeName = config('services.rajaongkir.budget.store');

        return is_string($storeName) && trim($storeName) !== ''
            ? Cache::store(trim($storeName))
            : Cache::store();
    }
}
