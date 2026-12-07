<?php

use App\Services\RajaOngkirShippingClient;
use App\Services\ShippingRequestBudget;
use Carbon\Carbon;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.connections.mysql.database'))->toBe('wecare_testing');
    Http::preventStrayRequests();
    Log::spy();

    config([
        'services.rajaongkir.enabled' => true,
        'services.rajaongkir.tracking.enabled' => true,
        'services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY',
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.connect_timeout' => 3,
        'services.rajaongkir.timeout' => 8,
        'services.rajaongkir.budget.store' => 'array',
        'services.rajaongkir.budget.max_attempts_per_24h' => 3,
        'services.rajaongkir.budget.window_seconds' => 86400,
        'services.rajaongkir.budget.lock_seconds' => 5,
        'services.rajaongkir.budget.lock_wait_seconds' => 0,
        'services.rajaongkir.budget.tracking_ceiling' => 30,
        'services.rajaongkir.budget.tracking_protected_capacity' => 0,
    ]);
    Cache::store('array')->flush();
});

afterEach(function () {
    Carbon::setTestNow();
    Cache::swap(new \Illuminate\Cache\CacheManager(app()));
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.tracking.enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.budget.store' => null,
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
        'services.rajaongkir.budget.tracking_ceiling' => 30,
        'services.rajaongkir.budget.tracking_protected_capacity' => 30,
    ]);
});

test('Group F: shared budget counts successful and failed provider dispatches, rejects when exhausted, and restores after rolling window expiry', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
        'https://rajaongkir.komerce.id/api/v1/calculate/domestic-cost' => Http::sequence()
            ->push(['meta' => ['code' => 500, 'status' => 'error']], 500)
            ->push(['meta' => ['code' => 200, 'status' => 'success'], 'data' => []], 200),
    ]);

    $budget = new ShippingRequestBudget();
    $client = new RajaOngkirShippingClient(null, $budget);

    // 1. Successful destination search consumes 1
    expect($client->searchDomesticDestinations('jakarta')['ok'])->toBeTrue();
    expect($budget->snapshot()['count'])->toBe(1);

    // 2. Failed provider 500 cost calculation still consumes 1 (attempt was dispatched)
    $failed = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');
    expect($failed['ok'])->toBeFalse();
    expect($failed['error_code'])->toBe(RajaOngkirShippingClient::ERROR_PROVIDER_UNAVAILABLE);
    expect($budget->snapshot()['count'])->toBe(2);

    // 3. Invalid inputs do NOT consume budget
    expect($client->searchDomesticDestinations('a')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);
    expect($client->calculateDomesticCost(31555, 68423, 1000, 'POS')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_UNSUPPORTED_COURIER);
    expect($budget->snapshot()['count'])->toBe(2);

    // 4. Third valid attempt reaches limit (3/3)
    expect($client->calculateDomesticCost(31555, 68423, 1000, 'JNE')['ok'])->toBeTrue();
    expect($budget->snapshot()['count'])->toBe(3);

    // 5. Fourth attempt is blocked BEFORE HTTP dispatch
    $blocked = $client->searchDomesticDestinations('bandung');
    expect($blocked['ok'])->toBeFalse();
    expect($blocked['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_EXHAUSTED);
    Http::assertSentCount(3);

    // 6. Rolling 24h window expiry restores capacity
    Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:01', 'UTC'));
    expect($budget->snapshot()['count'])->toBe(0);
    expect($client->searchDomesticDestinations('bandung')['ok'])->toBeTrue();
    Http::assertSentCount(4);
});

test('Group F: disabled integration and invalid configuration do not consume provider budget', function () {
    Http::fake();
    $budget = new ShippingRequestBudget();
    $client = new RajaOngkirShippingClient(null, $budget);

    config(['services.rajaongkir.enabled' => false]);
    expect($client->searchDomesticDestinations('jakarta')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INTEGRATION_DISABLED);

    config(['services.rajaongkir.enabled' => true, 'services.rajaongkir.api_key' => '']);
    expect($client->calculateDomesticCost(31555, 68423, 1000, 'JNE')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_CONFIGURATION_MISSING);

    expect($budget->snapshot()['count'])->toBe(0);
    Http::assertNothingSent();
});

test('C-01: observes real lock acquisition, state read, persisted write, and lock release BEFORE HTTP dispatch for both searchDomesticDestinations and calculateDomesticCost', function (string $operation) {
    config(['services.rajaongkir.budget.store' => 'mocked_budget']);
    $events = [];
    $lockHeld = false;

    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('get')->once()->andReturnUsing(function () use (&$events, &$lockHeld) {
        $lockHeld = true;
        $events[] = 'lock_acquired';

        return true;
    });
    $lock->shouldReceive('release')->once()->andReturnUsing(function () use (&$events, &$lockHeld) {
        $lockHeld = false;
        $events[] = 'lock_released';

        return true;
    });

    $store = Mockery::mock(Repository::class);
    $store->shouldReceive('lock')->once()->andReturn($lock);
    $store->shouldReceive('get')->once()->with(ShippingRequestBudget::CACHE_KEY_ATTEMPTS, [])->andReturnUsing(function () use (&$events, &$lockHeld) {
        expect($lockHeld)->toBeTrue();
        $events[] = 'budget_read';

        return [];
    });
    $store->shouldReceive('put')->once()->withArgs(function ($key, $val, $ttl) {
        return $key === ShippingRequestBudget::CACHE_KEY_ATTEMPTS
            && is_array($val)
            && count($val) === 1
            && is_int($ttl);
    })->andReturnUsing(function () use (&$events, &$lockHeld) {
        expect($lockHeld)->toBeTrue();
        $events[] = 'budget_written';

        return true;
    });

    Cache::shouldReceive('store')->with('mocked_budget')->once()->andReturn($store);

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => function () use (&$events, &$lockHeld) {
            expect($lockHeld)->toBeFalse();
            $events[] = 'http_invoked';

            return Http::response(['meta' => ['code' => 200, 'status' => 'success'], 'data' => []], 200);
        },
        'https://rajaongkir.komerce.id/api/v1/calculate/domestic-cost' => function () use (&$events, &$lockHeld) {
            expect($lockHeld)->toBeFalse();
            $events[] = 'http_invoked';

            return Http::response(['meta' => ['code' => 200, 'status' => 'success'], 'data' => []], 200);
        },
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use (&$events, &$lockHeld) {
            expect($lockHeld)->toBeFalse();
            $events[] = 'http_invoked';

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => false,
                    'summary' => [
                        'courier_code' => 'jnt',
                        'waybill_number' => 'SYNTH-BUDGET-01',
                        'status' => 'ON PROCESS',
                    ],
                    'delivery_status' => ['status' => 'ON PROCESS'],
                ],
            ], 200);
        },
    ]);

    $client = new RajaOngkirShippingClient(null, new ShippingRequestBudget());
    $res = match ($operation) {
        'destination' => $client->searchDomesticDestinations('jakarta'),
        'cost' => $client->calculateDomesticCost(31555, 68423, 1000, 'JNE'),
        'tracking' => $client->trackWaybill('SYNTH-BUDGET-01', 'J&T Express'),
    };

    expect($res['ok'])->toBeTrue();
    expect($events)->toBe([
        'lock_acquired',
        'budget_read',
        'budget_written',
        'lock_released',
        'http_invoked',
    ]);
    Http::assertSentCount(1);
})->with(['destination', 'cost', 'tracking']);

test('C-01: fails closed with zero HTTP dispatches on false-returning write, throwing write, lock failure, false/throwing release, and exhausted pruning failure', function (string $operation) {
    config(['services.rajaongkir.budget.store' => 'mocked_budget']);
    Http::fake();
    $client = new RajaOngkirShippingClient(null, new ShippingRequestBudget());
    $invoke = fn () => match ($operation) {
        'destination' => $client->searchDomesticDestinations('jakarta'),
        'cost' => $client->calculateDomesticCost(31555, 68423, 1000, 'JNE'),
        'tracking' => $client->trackWaybill('SYNTH-FAIL-01', 'J&T Express'),
    };

    // 1. False-returning cache write (twice consecutively) must NEVER return reserved or allow HTTP
    for ($i = 0; $i < 2; $i++) {
        $events = [];
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once()->andReturnUsing(function () use (&$events) {
            $events[] = 'lock_released';

            return true;
        });

        $store = Mockery::mock(Repository::class);
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $store->shouldReceive('get')->once()->andReturn([]);
        $store->shouldReceive('put')->once()->andReturn(false);

        Cache::shouldReceive('store')->with('mocked_budget')->once()->andReturn($store);

        $falseRes = $invoke();
        expect($falseRes['ok'])->toBeFalse();
        expect($falseRes['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE);
        expect($events)->toBe(['lock_released']);
    }

    // 2. Throwing cache write fails closed and still attempts lock release
    $throwEvents = [];
    $throwLock = Mockery::mock(Lock::class);
    $throwLock->shouldReceive('get')->once()->andReturn(true);
    $throwLock->shouldReceive('release')->once()->andReturnUsing(function () use (&$throwEvents) {
        $throwEvents[] = 'lock_released';

        return true;
    });
    $throwStore = Mockery::mock(Repository::class);
    $throwStore->shouldReceive('lock')->once()->andReturn($throwLock);
    $throwStore->shouldReceive('get')->once()->andReturn([]);
    $throwStore->shouldReceive('put')->once()->andThrow(new RuntimeException('Write failed on budget store'));
    Cache::shouldReceive('store')->with('mocked_budget')->once()->andReturn($throwStore);

    $throwRes = $invoke();
    expect($throwRes['ok'])->toBeFalse();
    expect($throwRes['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE);
    expect($throwEvents)->toBe(['lock_released']);

    // 3. Lock acquisition failure fails closed
    $blockedLock = Mockery::mock(Lock::class);
    $blockedLock->shouldReceive('get')->once()->andReturn(false);
    $blockedStore = Mockery::mock(Repository::class);
    $blockedStore->shouldReceive('lock')->once()->andReturn($blockedLock);
    Cache::shouldReceive('store')->with('mocked_budget')->once()->andReturn($blockedStore);

    $lockFail = $invoke();
    expect($lockFail['ok'])->toBeFalse();
    expect($lockFail['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE);

    // 4. Lost/failed lock release (returning false) is treated conservatively (fails closed even if put succeeded)
    $lostLock = Mockery::mock(Lock::class);
    $lostLock->shouldReceive('get')->once()->andReturn(true);
    $lostLock->shouldReceive('release')->once()->andReturn(false);
    $lostStore = Mockery::mock(Repository::class);
    $lostStore->shouldReceive('lock')->once()->andReturn($lostLock);
    $lostStore->shouldReceive('get')->once()->andReturn([]);
    $lostStore->shouldReceive('put')->once()->andReturn(true);
    Cache::shouldReceive('store')->with('mocked_budget')->once()->andReturn($lostStore);

    $releaseFail = $invoke();
    expect($releaseFail['ok'])->toBeFalse();
    expect($releaseFail['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE);

    // 4b. Throwing lock release is safely isolated and fails closed with zero HTTP
    $throwReleaseLock = Mockery::mock(Lock::class);
    $throwReleaseLock->shouldReceive('get')->once()->andReturn(true);
    $throwReleaseLock->shouldReceive('release')->once()->andThrow(new RuntimeException('Lock release failed'));
    $throwReleaseStore = Mockery::mock(Repository::class);
    $throwReleaseStore->shouldReceive('lock')->once()->andReturn($throwReleaseLock);
    $throwReleaseStore->shouldReceive('get')->once()->andReturn([]);
    $throwReleaseStore->shouldReceive('put')->once()->andReturn(true);
    Cache::shouldReceive('store')->with('mocked_budget')->once()->andReturn($throwReleaseStore);

    $releaseThrowRes = $invoke();
    expect($releaseThrowRes['ok'])->toBeFalse();
    expect($releaseThrowRes['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE);

    // 5. Exhausted budget remains budget_exhausted when optional pruning write throws or returns false
    config(['services.rajaongkir.budget.max_attempts_per_24h' => 2]);
    $nowTs = now('UTC')->timestamp;
    foreach ([false, new RuntimeException('Prune failed')] as $pruneBehavior) {
        $exLock = Mockery::mock(Lock::class);
        $exLock->shouldReceive('get')->once()->andReturn(true);
        $exLock->shouldReceive('release')->once()->andReturn(true);
        $exStore = Mockery::mock(Repository::class);
        $exStore->shouldReceive('lock')->once()->andReturn($exLock);
        $exStore->shouldReceive('get')->once()->andReturn([$nowTs - 10, $nowTs - 5]);
        $putExpectation = $exStore->shouldReceive('put')->once();
        if ($pruneBehavior instanceof Throwable) {
            $putExpectation->andThrow($pruneBehavior);
        } else {
            $putExpectation->andReturn($pruneBehavior);
        }
        Cache::shouldReceive('store')->with('mocked_budget')->once()->andReturn($exStore);

        $exRes = $invoke();
        expect($exRes['ok'])->toBeFalse();
        expect($exRes['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_EXHAUSTED);
    }

    // 6. Corrupted non-array/non-int budget state fails closed
    $corruptLock = Mockery::mock(Lock::class);
    $corruptLock->shouldReceive('get')->once()->andReturn(true);
    $corruptLock->shouldReceive('release')->once()->andReturn(true);
    $corruptStore = Mockery::mock(Repository::class);
    $corruptStore->shouldReceive('lock')->once()->andReturn($corruptLock);
    $corruptStore->shouldReceive('get')->once()->andReturn('corrupted');
    Cache::shouldReceive('store')->with('mocked_budget')->once()->andReturn($corruptStore);

    $corruptRes = $invoke();
    expect($corruptRes['ok'])->toBeFalse();
    expect($corruptRes['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE);

    Http::assertNothingSent();
})->with(['destination', 'cost', 'tracking']);

test('Group I: tracking shares global budget, respects conservative ceiling/protected capacity, and leaves location/cost capacity intact', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
    config([
        'services.rajaongkir.budget.max_attempts_per_24h' => 6,
        'services.rajaongkir.budget.tracking_ceiling' => 3,
        'services.rajaongkir.budget.tracking_protected_capacity' => 3,
    ]);

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
        'https://rajaongkir.komerce.id/api/v1/calculate/domestic-cost' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [
                'delivered' => false,
                'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-JNT-1', 'status' => 'ON PROCESS'],
                'delivery_status' => ['status' => 'ON PROCESS'],
            ],
        ], 200),
    ]);

    $budget = new ShippingRequestBudget();
    $client = new RajaOngkirShippingClient(null, $budget);

    // 1 location + 2 tracking = 3/6 shared usage (tracking hits ceiling 3 / protected floor 3)
    expect($client->searchDomesticDestinations('jakarta')['ok'])->toBeTrue();
    expect($client->trackWaybill('SYNTH-JNT-1', 'J&T Express')['ok'])->toBeTrue();
    expect($client->trackWaybill('SYNTH-JNT-1', 'J&T Express')['ok'])->toBeTrue();
    expect($budget->snapshot()['count'])->toBe(3);

    // 4th total attempt via tracking MUST be blocked before HTTP to protect remaining 3 slots
    $blockedTracking = $client->trackWaybill('SYNTH-JNT-1', 'J&T Express');
    expect($blockedTracking['ok'])->toBeFalse();
    expect($blockedTracking['error_code'])->toBe(RajaOngkirShippingClient::ERROR_TRACKING_BUDGET_BLOCKED);
    expect($budget->snapshot()['count'])->toBe(3);
    Http::assertSentCount(3);

    // Interactive location & cost MUST still succeed up to global max 6
    expect($client->calculateDomesticCost(31555, 68423, 1000, 'JNE')['ok'])->toBeTrue();
    expect($client->searchDomesticDestinations('bandung')['ok'])->toBeTrue();
    expect($client->calculateDomesticCost(31555, 68423, 1000, 'J&T Express')['ok'])->toBeTrue();
    expect($budget->snapshot()['count'])->toBe(6);

    // 7th request hits global exhaustion
    expect($client->searchDomesticDestinations('surabaya')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_EXHAUSTED);
    Http::assertSentCount(6);

    // Rolling window expiry restores tracking capacity cleanly
    Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:01', 'UTC'));
    expect($client->trackWaybill('SYNTH-JNT-1', 'J&T Express')['ok'])->toBeTrue();
    Http::assertSentCount(7);
});

test('Group I: invalid tracking budget configuration fails closed without HTTP', function () {
    Http::fake();
    config([
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
        'services.rajaongkir.budget.tracking_ceiling' => 0,
        'services.rajaongkir.budget.tracking_protected_capacity' => 30,
    ]);

    $client = new RajaOngkirShippingClient(null, new ShippingRequestBudget());
    $res = $client->trackWaybill('SYNTH-CFG-01', 'J&T Express');
    expect($res['ok'])->toBeFalse();
    expect($res['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE);

    config([
        'services.rajaongkir.budget.tracking_ceiling' => 30,
        'services.rajaongkir.budget.tracking_protected_capacity' => -5,
    ]);
    $res2 = $client->trackWaybill('SYNTH-CFG-01', 'J&T Express');
    expect($res2['ok'])->toBeFalse();
    expect($res2['error_code'])->toBe(RajaOngkirShippingClient::ERROR_BUDGET_UNAVAILABLE);

    Http::assertNothingSent();
});

test('D-01: malformed non-integer budget config strings are never coerced to 0 and fail closed in reserve and snapshot', function () {
    Http::fake();
    $budget = new ShippingRequestBudget();

    config(['services.rajaongkir.budget.tracking_protected_capacity' => 'abc']);
    $r1 = $budget->reserve(ShippingRequestBudget::OPERATION_TRACK_WAYBILL);
    expect($r1['ok'])->toBeFalse()->and($r1['status'])->toBe(ShippingRequestBudget::STATUS_UNAVAILABLE);

    config([
        'services.rajaongkir.budget.tracking_protected_capacity' => 30,
        'services.rajaongkir.budget.lock_wait_seconds' => 'abc',
    ]);
    $r2 = $budget->reserve(ShippingRequestBudget::OPERATION_TRACK_WAYBILL);
    expect($r2['ok'])->toBeFalse()->and($r2['status'])->toBe(ShippingRequestBudget::STATUS_UNAVAILABLE);

    config([
        'services.rajaongkir.budget.lock_wait_seconds' => 2,
        'services.rajaongkir.budget.max_attempts_per_24h' => 'not-an-int',
    ]);
    $snap = $budget->snapshot();
    expect($snap['ok'])->toBeFalse()->and($snap['limit'])->toBe(0);

    Http::assertNothingSent();
});

test('Group F/I: shared database cache store on verified wecare_testing data and lock connections supports budget reservation and cleanup', function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.default'))->toBe('mysql');

    config([
        'services.rajaongkir.budget.store' => 'database',
        'services.rajaongkir.budget.max_attempts_per_24h' => 2,
        'services.rajaongkir.budget.lock_wait_seconds' => 1,
    ]);

    $dbStore = Cache::store('database');
    $rawStore = $dbStore->getStore();
    expect($rawStore)->toBeInstanceOf(DatabaseStore::class);

    // Mandatory E7.1-D cache connection verification on BOTH data and lock connections before any write
    $dataConn = $rawStore->getConnection();
    $lockConn = $rawStore->getLockConnection();

    $dataRow = $dataConn->selectOne('SELECT DATABASE() AS db, @@session.time_zone AS tz');
    $lockRow = $lockConn->selectOne('SELECT DATABASE() AS db, @@session.time_zone AS tz');

    expect($dataRow->db ?? null)->toBe('wecare_testing');
    expect($dataRow->tz ?? null)->toBe('+00:00');
    expect($lockRow->db ?? null)->toBe('wecare_testing');
    expect($lockRow->tz ?? null)->toBe('+00:00');

    $dbStore->forget(ShippingRequestBudget::CACHE_KEY_ATTEMPTS);

    try {
        $budget = new ShippingRequestBudget();
        $r1 = $budget->reserve('search_domestic_destinations');
        $r2 = $budget->reserve('calculate_domestic_cost');
        $r3 = $budget->reserve('calculate_domestic_cost');

        expect($r1['ok'])->toBeTrue()->and($r1['count'])->toBe(1);
        expect($r2['ok'])->toBeTrue()->and($r2['count'])->toBe(2);
        expect($r3['ok'])->toBeFalse()->and($r3['status'])->toBe(ShippingRequestBudget::STATUS_EXHAUSTED);
    } finally {
        $dbStore->forget(ShippingRequestBudget::CACHE_KEY_ATTEMPTS);
    }
});
