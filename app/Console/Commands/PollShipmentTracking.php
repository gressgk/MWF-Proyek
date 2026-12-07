<?php

namespace App\Console\Commands;

use App\Models\Shipment;
use App\Services\ShipmentTrackingService;
use App\Services\ShippingRequestBudget;
use App\Support\ExactShippingInput;
use Carbon\CarbonInterface;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PollShipmentTracking extends Command
{
    public const OVERLAP_LOCK_KEY = 'rajaongkir:tracking:poll:v1:lock';

    public const PROGRESSION_CURSOR_KEY = 'rajaongkir:tracking:poll:v1:cursor';

    public const SCHEDULE_EVENT_NAME = 'rajaongkir-poll-shipment-tracking';

    private const ALLOWED_INTERVAL_HOURS = [6, 12, 24];

    /**
     * Seven-day local application cursor retention policy to accommodate supported
     * 6h/12h/24h polling cadences, normal scheduling delays, and several missed runs.
     * Finite retention does not guarantee persistence across cache eviction, backend
     * loss, or downtime exceeding 7 days.
     */
    private const CURSOR_TTL_SECONDS = 604800;

    private const IMMEDIATE_STOP_ERRORS = [
        'budget_exhausted',
        'tracking_budget_blocked',
        'budget_unavailable',
        'authentication_failed',
        'rate_limited',
        'configuration_missing',
        'configuration_invalid',
        'integration_disabled',
        'tracking_disabled',
    ];

    protected $signature = 'shipping:poll-tracking
        {--dry-run : Inspect eligible candidates without provider requests, budget reservation, cache mutation, or persistence}
        {--limit= : Maximum provider tracking attempts for this run}';

    protected $description = 'Poll RajaOngkir AWB tracking safely for eligible pending self-shipped goods donations';

    /**
     * Register the disabled-by-default tracking schedule on Laravel's Schedule instance.
     * Idempotent: repeated invocation on the same Schedule never creates duplicate events.
     */
    public static function registerSchedule(Schedule $schedule): bool
    {
        if (
            config('services.rajaongkir.enabled') !== true
            || config('services.rajaongkir.tracking.enabled') !== true
            || config('services.rajaongkir.tracking.scheduler_enabled') !== true
        ) {
            return false;
        }

        $rawInterval = config('services.rajaongkir.tracking.interval_hours', 6);
        $intervalHours = null;
        if (is_int($rawInterval)) {
            $intervalHours = $rawInterval;
        } elseif (is_string($rawInterval) && preg_match('/^[1-9]\d*$/', $rawInterval) === 1) {
            $intervalHours = (int) $rawInterval;
        }

        if ($intervalHours === null || !in_array($intervalHours, self::ALLOWED_INTERVAL_HOURS, true)) {
            return false;
        }

        foreach ($schedule->events() as $existing) {
            if ($existing->description === self::SCHEDULE_EVENT_NAME) {
                return true;
            }
        }

        $event = $schedule->command(self::class);
        match ($intervalHours) {
            6 => $event->everySixHours(),
            12 => $event->cron('0 */12 * * *'),
            24 => $event->daily(),
        };

        $event->timezone('UTC')
            ->name(self::SCHEDULE_EVENT_NAME)
            ->withoutOverlapping(ShipmentTrackingService::SCHEDULER_OVERLAP_EXPIRY_MINUTES);

        return true;
    }

    /**
     * Validate that both the overlap lock store and the shared provider budget store
     * are lock-capable and shared-capable (rejecting process-local array/file/failover
     * outside explicit testing).
     *
     * @return array{ok: bool, reason?: string, overlap_store?: string, budget_store?: string}
     */
    public function validateOperationalCacheStores(?bool $allowTestingArray = null): array
    {
        $isTesting = $allowTestingArray ?? app()->environment('testing');
        $overlapStoreName = $this->configuredOverlapStoreName();
        $budgetStoreName = (new ShippingRequestBudget())->configuredStoreName();

        foreach (['overlap_store' => $overlapStoreName, 'budget_store' => $budgetStoreName] as $role => $storeName) {
            $check = $this->validateSingleCacheStore($storeName, $isTesting);
            if (!$check['ok']) {
                return [
                    'ok' => false,
                    'reason' => $role . ':' . $check['reason'],
                ];
            }
        }

        return [
            'ok' => true,
            'overlap_store' => $overlapStoreName,
            'budget_store' => $budgetStoreName,
        ];
    }

    public function handle(ShipmentTrackingService $trackingService): int
    {
        $enabled = config('services.rajaongkir.enabled');
        $trackingEnabled = config('services.rajaongkir.tracking.enabled');

        if (!in_array($enabled, [true, false, null], true) || !in_array($trackingEnabled, [true, false, null], true)) {
            $this->error('Tracking polling aborted: invalid integration activation configuration.');

            return self::FAILURE;
        }

        if ($enabled !== true || $trackingEnabled !== true) {
            $this->info('Tracking polling skipped: RajaOngkir tracking integration is disabled.');

            return self::SUCCESS;
        }

        if (!$trackingService->hasTrackingSchema()) {
            $this->info('Tracking polling skipped: shipment tracking schema is not ready.');

            return self::SUCCESS;
        }

        $configCheck = $trackingService->validatePollingConfig();
        if (!$configCheck['valid']) {
            $this->error('Tracking polling aborted: invalid polling configuration (' . ($configCheck['reason'] ?? 'invalid') . ').');

            return self::FAILURE;
        }
        $config = $configCheck['config'];

        $attemptLimit = $config['max_attempts_per_run'];
        $rawLimit = $this->option('limit');
        if ($rawLimit !== null && $rawLimit !== '') {
            $parsedLimit = ExactShippingInput::parseInt($rawLimit, 1, $config['max_attempts_per_run'], false);
            if ($parsedLimit === null) {
                $this->error('Tracking polling aborted: invalid --limit value.');

                return self::FAILURE;
            }
            $attemptLimit = $parsedLimit;
        }

        $isDryRun = (bool) $this->option('dry-run');
        $nowUtc = now('UTC');

        if ($isDryRun) {
            $selection = $this->selectCandidateRows($nowUtc, $config['max_candidates_per_run'], null);

            return $this->runDryRun(
                array_column($selection['rows'], 'id'),
                $attemptLimit,
                $nowUtc,
                $config,
                $trackingService
            );
        }

        $cacheCheck = $this->validateOperationalCacheStores();
        if (!$cacheCheck['ok']) {
            $this->error('Tracking polling aborted: unsafe or invalid operational cache store (' . ($cacheCheck['reason'] ?? 'invalid') . ').');

            return self::FAILURE;
        }

        try {
            $lockStore = $this->resolveOverlapStore();
            $lock = $lockStore->lock(self::OVERLAP_LOCK_KEY, $config['overlap_lock_seconds']);
            if ($lock->get() !== true) {
                $this->error('Tracking polling aborted: another polling run is currently active.');

                return self::FAILURE;
            }
        } catch (\Throwable) {
            $this->error('Tracking polling aborted: overlap protection lock unavailable.');

            return self::FAILURE;
        }

        $startedNs = hrtime(true);
        $admissionDeadlineNs = $config['max_run_seconds'] * 1_000_000_000;
        $cursorOwnershipLimitNs = max(1, $config['overlap_lock_seconds'] - 1) * 1_000_000_000;

        $cursorStatus = 'unchanged';
        $cursorRead = $this->readProgressionCursor($lockStore);
        $cursor = $cursorRead['cursor'];
        if (!$cursorRead['ok']) {
            $cursorStatus = 'read_failed_reset';
        }

        $selection = $this->selectCandidateRows($nowUtc, $config['max_candidates_per_run'], $cursor);
        $candidateRows = $selection['rows'];

        $scanned = 0;
        $providerAttempts = 0;
        $consecInfraFailures = 0;
        $stopReason = null;
        $outcomes = [];
        $lastProgressedRow = null;
        $stoppedEarly = false;
        $lockReleased = false;

        try {
            $chunks = array_chunk($candidateRows, 50);
            foreach ($chunks as $chunk) {
                foreach ($chunk as $row) {
                    if ($providerAttempts >= $attemptLimit) {
                        $stopReason = 'attempt_limit_reached';
                        $stoppedEarly = true;
                        break 2;
                    }
                    if ($scanned >= $config['max_candidates_per_run']) {
                        $stopReason = 'candidate_scan_limit_reached';
                        $stoppedEarly = true;
                        break 2;
                    }
                    if ((hrtime(true) - $startedNs) >= $admissionDeadlineNs) {
                        $stopReason = 'run_admission_deadline_reached';
                        $stoppedEarly = true;
                        break 2;
                    }

                    $res = $trackingService->trackShipment((int) $row['id']);
                    $scanned++;

                    $outcomeKey = $res['outcome'];
                    $outcomes[$outcomeKey] = ($outcomes[$outcomeKey] ?? 0) + 1;

                    if ($res['http_dispatched']) {
                        $providerAttempts++;
                    }

                    $errorCode = $res['error_code'];
                    $isDeferralOrStopOutcome = in_array($outcomeKey, ['budget_blocked', 'local_deferred', 'persistence_failed'], true)
                        || ($errorCode !== null && in_array($errorCode, self::IMMEDIATE_STOP_ERRORS, true));

                    if (!$isDeferralOrStopOutcome) {
                        $lastProgressedRow = $row;
                    }

                    if ($errorCode !== null && in_array($errorCode, self::IMMEDIATE_STOP_ERRORS, true)) {
                        $stopReason = $errorCode;
                        $stoppedEarly = true;
                        break 2;
                    }

                    if ($errorCode !== null && in_array($errorCode, [
                        'connection_failure',
                        'provider_unavailable',
                    ], true)) {
                        $consecInfraFailures++;
                        if ($consecInfraFailures >= $config['max_consecutive_provider_failures']) {
                            $stopReason = 'consecutive_provider_failures';
                            $stoppedEarly = true;
                            break 2;
                        }
                    } else {
                        $consecInfraFailures = 0;
                    }
                }
            }

            if ((hrtime(true) - $startedNs) < $cursorOwnershipLimitNs) {
                $cursorStatus = $this->updateProgressionCursor(
                    $lockStore,
                    $candidateRows,
                    $lastProgressedRow,
                    $stoppedEarly,
                    $cursorStatus
                );
            } else {
                $cursorStatus = 'skipped_lease_boundary';
            }
        } finally {
            try {
                // Owner-safe release only (never unconditional forceRelease).
                $lockReleased = ($lock->release() === true);
            } catch (\Throwable) {
                $lockReleased = false;
            }
        }

        $this->line(json_encode([
            'mode' => 'live_poll',
            'candidates_selected' => count($candidateRows),
            'scanned' => $scanned,
            'provider_attempts' => $providerAttempts,
            'attempt_limit' => $attemptLimit,
            'stop_reason' => $stopReason,
            'cursor_status' => $cursorStatus,
            'overlap_lock_released' => $lockReleased,
            'outcomes' => $outcomes,
        ], JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * Select bounded candidate rows ordered deterministically by
     * (tier, never_tracked_first, next_due_at, id), advancing strictly past $cursor
     * and wrapping around within $maxCandidates when reaching the end of the range.
     *
     * @param array{tier: int, nt: int, due: string, id: int}|null $cursor
     * @return array{rows: list<array{id: int, tier: int, nt: int, due: string}>, wrapped: bool}
     */
    private function selectCandidateRows(CarbonInterface $nowUtc, int $maxCandidates, ?array $cursor): array
    {
        $cutoff = $nowUtc->copy()->setTimezone('UTC')->format('Y-m-d H:i:s');

        $tierExpr = "CASE WHEN LOWER(TRIM(COALESCE(shipments.ekspedisi, ''))) IN ('j&t express', 'j&t', 'jnt', 'jnt express') OR (LOWER(TRIM(COALESCE(shipments.ekspedisi, ''))) IN ('jne', 'jalur nugraha ekakurir') AND shipments.recipient_phone_last5 IS NOT NULL) THEN 0 ELSE 1 END";
        $ntExpr = 'CASE WHEN shipments.last_tracked_at IS NULL THEN 0 ELSE 1 END';
        $dueExpr = "COALESCE(shipments.next_tracking_attempt_at, '1970-01-01 00:00:00')";

        $buildBase = static function () use ($cutoff, $tierExpr, $ntExpr, $dueExpr) {
            return DB::table('shipments')
                ->join('donations', 'donations.id', '=', 'shipments.donation_id')
                ->whereNull('donations.deleted_at')
                ->where('donations.jenis', 'barang')
                ->where('donations.metode_pengiriman', 'dikirim_sendiri')
                ->where('donations.status', 'menunggu_konfirmasi')
                ->whereIn('shipments.status', [
                    ShipmentTrackingService::STATUS_DIKIRIM,
                    ShipmentTrackingService::STATUS_DALAM_PERJALANAN,
                ])
                ->whereNotNull('shipments.no_resi')
                ->whereRaw("TRIM(shipments.no_resi) != ''")
                ->where(function ($q) use ($cutoff) {
                    $q->whereNull('shipments.next_tracking_attempt_at')
                        ->orWhere('shipments.next_tracking_attempt_at', '<=', $cutoff);
                })
                ->selectRaw("shipments.id AS id, ({$tierExpr}) AS tier, ({$ntExpr}) AS nt, ({$dueExpr}) AS due");
        };

        $mapRows = static function (iterable $rawRows): array {
            $out = [];
            foreach ($rawRows as $r) {
                $out[] = [
                    'id' => (int) $r->id,
                    'tier' => (int) $r->tier,
                    'nt' => (int) $r->nt,
                    'due' => (string) $r->due,
                ];
            }

            return $out;
        };

        if ($cursor === null) {
            $rows = DB::query()
                ->fromSub($buildBase(), 'cand')
                ->orderBy('cand.tier', 'asc')
                ->orderBy('cand.nt', 'asc')
                ->orderBy('cand.due', 'asc')
                ->orderBy('cand.id', 'asc')
                ->limit($maxCandidates)
                ->get();

            return ['rows' => $mapRows($rows), 'wrapped' => false];
        }

        $afterRaw = DB::query()
            ->fromSub($buildBase(), 'cand')
            ->whereRaw(
                '(cand.tier > ? OR (cand.tier = ? AND cand.nt > ?) OR (cand.tier = ? AND cand.nt = ? AND cand.due > ?) OR (cand.tier = ? AND cand.nt = ? AND cand.due = ? AND cand.id > ?))',
                [
                    $cursor['tier'],
                    $cursor['tier'], $cursor['nt'],
                    $cursor['tier'], $cursor['nt'], $cursor['due'],
                    $cursor['tier'], $cursor['nt'], $cursor['due'], $cursor['id'],
                ]
            )
            ->orderBy('cand.tier', 'asc')
            ->orderBy('cand.nt', 'asc')
            ->orderBy('cand.due', 'asc')
            ->orderBy('cand.id', 'asc')
            ->limit($maxCandidates)
            ->get();

        $rows = $mapRows($afterRaw);
        $wrapped = false;

        if (count($rows) < $maxCandidates) {
            $wrapped = true;
            $remaining = $maxCandidates - count($rows);
            $wrapRaw = DB::query()
                ->fromSub($buildBase(), 'cand')
                ->whereRaw(
                    '(cand.tier < ? OR (cand.tier = ? AND cand.nt < ?) OR (cand.tier = ? AND cand.nt = ? AND cand.due < ?) OR (cand.tier = ? AND cand.nt = ? AND cand.due = ? AND cand.id <= ?))',
                    [
                        $cursor['tier'],
                        $cursor['tier'], $cursor['nt'],
                        $cursor['tier'], $cursor['nt'], $cursor['due'],
                        $cursor['tier'], $cursor['nt'], $cursor['due'], $cursor['id'],
                    ]
                )
                ->orderBy('cand.tier', 'asc')
                ->orderBy('cand.nt', 'asc')
                ->orderBy('cand.due', 'asc')
                ->orderBy('cand.id', 'asc')
                ->limit($remaining)
                ->get();

            $rows = array_merge($rows, $mapRows($wrapRaw));
        }

        return ['rows' => $rows, 'wrapped' => $wrapped];
    }

    /**
     * Strictly read-only dry-run: zero HTTP, zero budget access, zero cache access, zero DB writes.
     *
     * @param list<int> $candidateIds
     * @param array{claim_timeout_seconds: int, max_candidates_per_run: int} $config
     */
    private function runDryRun(
        array $candidateIds,
        int $attemptLimit,
        CarbonInterface $nowUtc,
        array $config,
        ShipmentTrackingService $trackingService
    ): int {
        $eligibleIds = [];
        $skipReasons = [];

        foreach (array_chunk($candidateIds, 50) as $idChunk) {
            $shipments = Shipment::with(['Donation' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', $idChunk)
                ->get()
                ->keyBy('id');

            foreach ($idChunk as $id) {
                /** @var Shipment|null $shipment */
                $shipment = $shipments->get($id);
                if ($shipment === null) {
                    $skipReasons['shipment_not_found'] = ($skipReasons['shipment_not_found'] ?? 0) + 1;
                    continue;
                }

                $eval = $trackingService->evaluateEligibility(
                    $shipment,
                    $shipment->Donation,
                    $nowUtc,
                    $config['claim_timeout_seconds']
                );

                if ($eval['eligible']) {
                    $eligibleIds[] = (int) $shipment->id;
                } else {
                    $reason = $eval['reason'] ?? 'ineligible';
                    $skipReasons[$reason] = ($skipReasons[$reason] ?? 0) + 1;
                }
            }
        }

        $this->line(json_encode([
            'mode' => 'dry_run',
            'candidates_scanned' => count($candidateIds),
            'eligible_count' => count($eligibleIds),
            'planned_attempts' => min(count($eligibleIds), $attemptLimit),
            'attempt_limit' => $attemptLimit,
            'eligible_shipment_ids' => array_slice($eligibleIds, 0, $attemptLimit),
            'skip_reasons' => $skipReasons,
            'budget_inspection' => 'not_performed_in_read_only_mode',
        ], JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * @return array{ok: bool, cursor: array{tier: int, nt: int, due: string, id: int}|null}
     */
    private function readProgressionCursor(CacheRepository $store): array
    {
        try {
            $raw = $store->get(self::PROGRESSION_CURSOR_KEY);
        } catch (\Throwable) {
            return ['ok' => false, 'cursor' => null];
        }

        if ($raw === null) {
            return ['ok' => true, 'cursor' => null];
        }

        if (
            !is_array($raw)
            || !isset($raw['tier'], $raw['nt'], $raw['due'], $raw['id'])
            || !is_int($raw['tier'])
            || !is_int($raw['nt'])
            || !is_string($raw['due'])
            || !is_int($raw['id'])
            || $raw['id'] < 1
        ) {
            return ['ok' => false, 'cursor' => null];
        }

        return [
            'ok' => true,
            'cursor' => [
                'tier' => $raw['tier'],
                'nt' => $raw['nt'],
                'due' => $raw['due'],
                'id' => $raw['id'],
            ],
        ];
    }

    /**
     * @param list<array{id: int, tier: int, nt: int, due: string}> $candidateRows
     * @param array{id: int, tier: int, nt: int, due: string}|null $lastProgressedRow
     */
    private function updateProgressionCursor(
        CacheRepository $store,
        array $candidateRows,
        ?array $lastProgressedRow,
        bool $stoppedEarly,
        string $priorStatus
    ): string {
        try {
            if ($candidateRows === [] && !$stoppedEarly) {
                $store->forget(self::PROGRESSION_CURSOR_KEY);

                return 'cleared_empty';
            }

            if ($lastProgressedRow === null) {
                return $priorStatus === 'read_failed_reset' ? 'read_failed_reset' : 'unchanged';
            }

            $stored = $store->put(self::PROGRESSION_CURSOR_KEY, [
                'tier' => $lastProgressedRow['tier'],
                'nt' => $lastProgressedRow['nt'],
                'due' => $lastProgressedRow['due'],
                'id' => $lastProgressedRow['id'],
                'updated_at_utc' => now('UTC')->timestamp,
            ], self::CURSOR_TTL_SECONDS);

            if ($stored !== true) {
                return 'persist_failed';
            }

            return 'advanced';
        } catch (\Throwable) {
            return 'persist_failed';
        }
    }

    /**
     * @return array{ok: bool, reason?: string}
     */
    private function validateSingleCacheStore(string $storeName, bool $isTesting): array
    {
        if (trim($storeName) === '') {
            return ['ok' => false, 'reason' => 'empty_store_name'];
        }

        $storeConfig = config("cache.stores.{$storeName}");
        if (!is_array($storeConfig) || !is_string($storeConfig['driver'] ?? null) || trim($storeConfig['driver']) === '') {
            return ['ok' => false, 'reason' => 'unconfigured_store'];
        }

        $driver = strtolower(trim($storeConfig['driver']));
        if ($driver === 'failover') {
            return ['ok' => false, 'reason' => 'failover_store_disallowed'];
        }

        $allowedDrivers = $isTesting ? ['database', 'redis', 'array'] : ['database', 'redis'];
        if (!in_array($driver, $allowedDrivers, true)) {
            return ['ok' => false, 'reason' => 'non_shared_driver_' . $driver];
        }

        try {
            $rawStore = Cache::store($storeName)->getStore();
        } catch (\Throwable) {
            return ['ok' => false, 'reason' => 'store_resolution_failed'];
        }

        if (!($rawStore instanceof LockProvider)) {
            return ['ok' => false, 'reason' => 'missing_lock_provider'];
        }

        $allowedClasses = $isTesting
            ? [DatabaseStore::class, RedisStore::class, ArrayStore::class]
            : [DatabaseStore::class, RedisStore::class];

        $classValid = false;
        foreach ($allowedClasses as $cls) {
            if ($rawStore instanceof $cls) {
                $classValid = true;
                break;
            }
        }
        if (!$classValid) {
            return ['ok' => false, 'reason' => 'unsupported_store_class'];
        }

        if ($rawStore instanceof DatabaseStore) {
            try {
                $dataConn = $rawStore->getConnection();
                $lockConn = $rawStore->getLockConnection();
                foreach ([$dataConn, $lockConn] as $conn) {
                    if ($conn->getDriverName() === 'sqlite' && $conn->getDatabaseName() === ':memory:') {
                        return ['ok' => false, 'reason' => 'sqlite_memory_database_disallowed'];
                    }
                }
            } catch (\Throwable) {
                return ['ok' => false, 'reason' => 'database_cache_connection_invalid'];
            }
        }

        return ['ok' => true];
    }

    private function configuredOverlapStoreName(): string
    {
        $overlapStore = config('services.rajaongkir.tracking.overlap_store');
        if (is_string($overlapStore) && trim($overlapStore) !== '') {
            return trim($overlapStore);
        }

        return (new ShippingRequestBudget())->configuredStoreName();
    }

    private function resolveOverlapStore(): CacheRepository
    {
        return Cache::store($this->configuredOverlapStoreName());
    }
}
