<?php

use App\Models\Campaign;
use App\Models\User;
use App\Services\CourierMapper;
use App\Services\RajaOngkirShippingClient;
use App\Services\ShippingQuoteService;
use App\Services\ShippingRequestBudget;
use Carbon\Carbon;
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
        'services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY',
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.connect_timeout' => 3,
        'services.rajaongkir.timeout' => 8,
        'services.rajaongkir.cache.store' => 'array',
        'services.rajaongkir.cache.location_ttl_seconds' => 86400,
        'services.rajaongkir.cache.empty_location_ttl_seconds' => 300,
        'services.rajaongkir.cache.selection_token_ttl_seconds' => 900,
        'services.rajaongkir.cache.quote_token_ttl_seconds' => 900,
        'services.rajaongkir.budget.store' => 'array',
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
    ]);
    Cache::store('array')->flush();
});

afterEach(function () {
    Carbon::setTestNow();
    Cache::swap(new \Illuminate\Cache\CacheManager(app()));
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.cache.store' => null,
        'services.rajaongkir.budget.store' => null,
    ]);
});

function makeSyntheticUser(int $id, string $role = 'donatur'): User
{
    return (new User())->forceFill(['id' => $id, 'name' => 'User ' . $id, 'role' => $role]);
}

function makeSyntheticGoodsCampaign(int $id = 501, ?int $destId = 68423, ?string $destLabel = 'BANDUNG WETAN, BANDUNG'): Campaign
{
    return (new Campaign())->forceFill([
        'id' => $id,
        'status' => 'aktif',
        'tipe_bantuan' => 'barang',
        'shipping_destination_id' => $destId,
        'shipping_destination_label' => $destLabel,
    ]);
}

test('Group E: caches normalized locations without consuming budget on cache hits, skips caching errors, and isolates user selection tokens', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 08:00:00', 'UTC'));

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::sequence()
            ->push([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [[
                    'id' => 31555,
                    'label' => 'KEMAYORAN, JAKARTA PUSAT',
                    'province_name' => 'DKI JAKARTA',
                    'city_name' => 'JAKARTA PUSAT',
                    'district_name' => 'KEMAYORAN',
                    'subdistrict_name' => 'KEMAYORAN',
                    'zip_code' => '10620',
                ]],
            ], 200)
            ->push([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [[
                    'id' => 31556,
                    'label' => 'GAMBIR, JAKARTA PUSAT',
                    'province_name' => 'DKI JAKARTA',
                    'city_name' => 'JAKARTA PUSAT',
                    'district_name' => 'GAMBIR',
                    'subdistrict_name' => 'GAMBIR',
                    'zip_code' => '10110',
                ]],
            ], 200)
            ->push(['meta' => ['code' => 500, 'status' => 'error']], 500)
            ->push(['meta' => ['code' => 200, 'status' => 'success'], 'data' => []], 200),
    ]);

    $budget = new ShippingRequestBudget();
    $service = new ShippingQuoteService(new RajaOngkirShippingClient(null, $budget), new CourierMapper());

    $donorA = makeSyntheticUser(101);
    $donorB = makeSyntheticUser(102);

    // 1. First lookup hits mocked provider and consumes 1 budget
    $res1 = $service->searchLocationsForContext($donorA, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, '  Jakarta  ', 10, 0);
    expect($res1['ok'])->toBeTrue()->and($res1['cache_hit'])->toBeFalse();
    expect($budget->snapshot()['count'])->toBe(1);
    $tokenA = $res1['items'][0]['selection_token'];

    // 2. Repeated normalized lookup for Donor B uses cache (0 provider call, 0 budget) and issues distinct token
    $res2 = $service->searchLocationsForContext($donorB, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'jakarta', 10, 0);
    expect($res2['ok'])->toBeTrue()->and($res2['cache_hit'])->toBeTrue();
    expect($budget->snapshot()['count'])->toBe(1);
    $tokenB = $res2['items'][0]['selection_token'];
    expect($tokenB)->not->toBe($tokenA);

    // Shared cache must never let Donor B use Donor A's selection token
    expect($service->resolveLocationSelectionToken($tokenA, $donorB, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501))->toBeNull();
    expect($service->resolveLocationSelectionToken($tokenA, $donorA, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501)['destination_id'])->toBe(31555);

    // 3. Pagination change misses cache
    $res3 = $service->searchLocationsForContext($donorA, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'jakarta', 10, 10);
    expect($res3['ok'])->toBeTrue()->and($res3['cache_hit'])->toBeFalse();
    expect($budget->snapshot()['count'])->toBe(2);

    // 4. Provider 500 failure is NOT cached as empty result
    $errRes = $service->searchLocationsForContext($donorA, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'surabaya', 10, 0);
    expect($errRes['ok'])->toBeFalse();
    $retryAfterErr = $service->searchLocationsForContext($donorA, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'surabaya', 10, 0);
    expect($retryAfterErr['ok'])->toBeTrue()->and($retryAfterErr['cache_hit'])->toBeFalse();
    expect($retryAfterErr['items'])->toBe([]);

    Http::assertSentCount(4);
});

test('Group H: quote tokens bind donor, campaign, origin, weight, courier, service, destination, expiry, and allow documented multi-use before expiry', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'UTC'));

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'id' => 31555,
                'label' => 'KEMAYORAN, JAKARTA PUSAT',
                'province_name' => 'DKI JAKARTA',
                'city_name' => 'JAKARTA PUSAT',
                'district_name' => 'KEMAYORAN',
                'subdistrict_name' => 'KEMAYORAN',
                'zip_code' => '10620',
            ]],
        ], 200),
        'https://rajaongkir.komerce.id/api/v1/calculate/domestic-cost' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'name' => 'JNE',
                'code' => 'jne',
                'service' => 'REG',
                'description' => 'Layanan Reguler',
                'cost' => 18000,
                'etd' => '2-3',
            ]],
        ], 200),
    ]);

    $service = new ShippingQuoteService(new RajaOngkirShippingClient(), new CourierMapper());
    $donor = makeSyntheticUser(101);
    $otherDonor = makeSyntheticUser(102);
    $campaign = makeSyntheticGoodsCampaign(501, 68423, 'BANDUNG WETAN, BANDUNG');
    $otherCampaign = makeSyntheticGoodsCampaign(502, 68423, 'BANDUNG WETAN, BANDUNG');

    $locRes = $service->searchLocationsForContext($donor, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'kemayoran');
    $originToken = $locRes['items'][0]['selection_token'];

    $quoteRes = $service->requestQuotesForCampaign($donor, $campaign, $originToken, 1000, 'JNE');
    expect($quoteRes['ok'])->toBeTrue();
    $quoteToken = $quoteRes['quotes'][0]['quote_token'];
    expect(strlen($quoteToken))->toBe(64);
    expect($quoteRes['quotes'][0]['cost_idr'])->toBe(18000);

    $validContext = [
        'courier' => 'JNE',
        'berat_gram' => 1000,
        'origin_destination_id' => 31555,
        'layanan_kurir' => 'REG',
    ];

    // Valid & documented multi-use before expiry
    $check1 = $service->validateQuoteToken($quoteToken, $donor, $campaign, $validContext);
    $check2 = $service->validateQuoteToken($quoteToken, $donor, $campaign, $validContext);
    expect($check1['ok'])->toBeTrue()->and($check1['quote']['cost_idr'])->toBe(18000);
    expect($check2['ok'])->toBeTrue();

    // Tampering / mismatch checks (zero extra HTTP requests)
    expect($service->validateQuoteToken('not-a-valid-token', $donor, $campaign, $validContext)['reason'])->toBe('invalid_token_format');
    expect($service->validateQuoteToken(str_repeat('a', 64), $donor, $campaign, $validContext)['reason'])->toBe('quote_missing_or_expired');
    expect($service->validateQuoteToken($quoteToken, $otherDonor, $campaign, $validContext)['reason'])->toBe('quote_ownership_mismatch');
    expect($service->validateQuoteToken($quoteToken, $donor, $otherCampaign, $validContext)['reason'])->toBe('quote_ownership_mismatch');
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, array_merge($validContext, ['origin_destination_id' => 99999]))['reason'])->toBe('origin_mismatch');
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, array_merge($validContext, ['berat_gram' => 2000]))['reason'])->toBe('weight_mismatch');
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, array_merge($validContext, ['courier' => 'SiCepat']))['reason'])->toBe('courier_mismatch');
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, array_merge($validContext, ['layanan_kurir' => 'YES']))['reason'])->toBe('service_mismatch');

    // Campaign destination change invalidates quote
    $changedDestCampaign = makeSyntheticGoodsCampaign(501, 68999, 'CIMAHI');
    expect($service->validateQuoteToken($quoteToken, $donor, $changedDestCampaign, $validContext)['reason'])->toBe('campaign_destination_changed');

    // Malformed cache record rejected
    Cache::store('array')->put(ShippingQuoteService::QUOTE_TOKEN_PREFIX . hash('sha256', $quoteToken), ['corrupted' => true], 900);
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, $validContext)['reason'])->toBe('malformed_quote_record');

    // Explicit timestamp expiry rejected even if cache entry still exists (and TTL eviction also rejected)
    $freshRes = $service->requestQuotesForCampaign($donor, $campaign, $originToken, 1000, 'JNE');
    $freshToken = $freshRes['quotes'][0]['quote_token'];

    // Write a stale-timestamp record with long cache TTL to prove explicit expires_at check (beyond cache TTL)
    $staleRecordKey = ShippingQuoteService::QUOTE_TOKEN_PREFIX . hash('sha256', $freshToken);
    $staleRecord = Cache::store('array')->get($staleRecordKey);
    $staleRecord['issued_at'] = now('UTC')->timestamp - 901;
    $staleRecord['expires_at'] = now('UTC')->timestamp - 1;
    Cache::store('array')->put($staleRecordKey, $staleRecord, 3600);
    expect($service->validateQuoteToken($freshToken, $donor, $campaign, $validContext)['reason'])->toBe('quote_expired');

    Carbon::setTestNow(Carbon::parse('2026-12-02 09:15:01', 'UTC'));
    expect($service->validateQuoteToken($freshToken, $donor, $campaign, $validContext)['reason'])->toBe('quote_expired');

    // After cache TTL eviction, token also fails cleanly
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:30:00', 'UTC'));
    expect($service->validateQuoteToken($freshToken, $donor, $campaign, $validContext)['reason'])->toBe('quote_missing_or_expired');

    Http::assertSentCount(3);
});

test('C-01: selection and quote token issuance isolate cache resolution, false-return, throw, and mid-loop failures with cleanup while optional location cache remains non-fatal', function () {
    config(['services.rajaongkir.cache.store' => 'mocked_token_store']);
    $service = new ShippingQuoteService(new RajaOngkirShippingClient(), new CourierMapper());
    $donor = makeSyntheticUser(101);
    $campaign = makeSyntheticGoodsCampaign(501, 68423, 'BANDUNG WETAN, BANDUNG');

    $arrayStore = Cache::store('array');

    // 1. Cache store resolution throws before provider dispatch on location search
    Http::fake();
    Cache::shouldReceive('store')->with('array')->zeroOrMoreTimes()->andReturn($arrayStore);
    Cache::shouldReceive('store')->with('mocked_token_store')->once()->andThrow(new RuntimeException('SECRET_DSN_OR_STORE_ERR'));
    $resResolveFail = $service->searchLocationsForContext($donor, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'kemayoran');
    expect($resResolveFail['ok'])->toBeFalse();
    expect($resResolveFail['error_code'])->toBe(ShippingQuoteService::ERROR_SELECTION_STORE_UNAVAILABLE);
    expect($resResolveFail['http_status'])->toBe(503);
    expect($resResolveFail['items'])->toBe([]);
    expect($resResolveFail['message'])->not->toContain('SECRET_DSN');
    Http::assertNothingSent();

    // 2. Selection token write returns false -> zero tokens returned, no exception leaked
    Cache::swap(new \Illuminate\Cache\CacheManager(app()));
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::preventStrayRequests();
    $arrayStore->flush();
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [
                ['id' => 31555, 'label' => 'KEMAYORAN, JAKARTA PUSAT', 'province_name' => 'DKI JAKARTA', 'city_name' => 'JAKARTA PUSAT', 'district_name' => 'KEMAYORAN', 'subdistrict_name' => 'KEMAYORAN', 'zip_code' => '10620'],
                ['id' => 31556, 'label' => 'GAMBIR, JAKARTA PUSAT', 'province_name' => 'DKI JAKARTA', 'city_name' => 'JAKARTA PUSAT', 'district_name' => 'GAMBIR', 'subdistrict_name' => 'GAMBIR', 'zip_code' => '10110'],
            ],
        ], 200),
        'https://rajaongkir.komerce.id/api/v1/calculate/domestic-cost' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [
                ['name' => 'JNE', 'code' => 'jne', 'service' => 'REG', 'description' => 'Reguler', 'cost' => 18000, 'etd' => '2-3'],
                ['name' => 'JNE', 'code' => 'jne', 'service' => 'YES', 'description' => 'Yakin Esok Sampai', 'cost' => 32000, 'etd' => '1-1'],
            ],
        ], 200),
    ]);

    $selFalseStore = Mockery::mock(Repository::class);
    $selFalseStore->shouldReceive('get')->once()->andReturn(null);
    $selFalseStore->shouldReceive('put')->withArgs(fn ($k) => str_starts_with($k, ShippingQuoteService::LOCATION_CACHE_PREFIX))->once()->andReturn(true);
    $selFalseStore->shouldReceive('put')->withArgs(fn ($k) => str_starts_with($k, ShippingQuoteService::SELECTION_TOKEN_PREFIX))->once()->andReturn(false);
    Cache::shouldReceive('store')->with('array')->zeroOrMoreTimes()->andReturn($arrayStore);
    Cache::shouldReceive('store')->with('mocked_token_store')->once()->andReturn($selFalseStore);

    $selFalse = $service->searchLocationsForContext($donor, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'kemayoran');
    expect($selFalse['ok'])->toBeFalse()->and($selFalse['error_code'])->toBe(ShippingQuoteService::ERROR_SELECTION_STORE_UNAVAILABLE)->and($selFalse['items'])->toBe([]);

    // 3. Multi-option selection issuance fails midway (1st succeeds, 2nd throws; 1st key forgotten; cleanup throw ignored; flush NEVER called)
    $issuedSelKeys = [];
    $forgottenSelKeys = [];
    $selMidStore = Mockery::mock(Repository::class);
    $selMidStore->shouldReceive('get')->once()->andReturn(null);
    $selMidStore->shouldReceive('put')->withArgs(fn ($k) => str_starts_with($k, ShippingQuoteService::LOCATION_CACHE_PREFIX))->once()->andReturn(false); // optional cache write false is non-fatal!
    $selMidStore->shouldReceive('put')->withArgs(fn ($k) => str_starts_with($k, ShippingQuoteService::SELECTION_TOKEN_PREFIX))->twice()->andReturnUsing(function ($key) use (&$issuedSelKeys) {
        if (count($issuedSelKeys) === 0) {
            $issuedSelKeys[] = $key;

            return true;
        }

        throw new RuntimeException('RAW_TOKEN_STORE_EXCEPTION');
    });
    $selMidStore->shouldReceive('forget')->once()->andReturnUsing(function ($key) use (&$forgottenSelKeys) {
        $forgottenSelKeys[] = $key;

        throw new RuntimeException('Cleanup failure must not mask error');
    });
    $selMidStore->shouldNotReceive('flush');
    Cache::shouldReceive('store')->with('mocked_token_store')->once()->andReturn($selMidStore);

    $selMidFail = $service->searchLocationsForContext($donor, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'jakarta');
    expect($selMidFail['ok'])->toBeFalse();
    expect($selMidFail['error_code'])->toBe(ShippingQuoteService::ERROR_SELECTION_STORE_UNAVAILABLE);
    expect($selMidFail['items'])->toBe([]);
    expect($selMidFail['message'])->not->toContain('RAW_TOKEN_STORE_EXCEPTION');
    expect($forgottenSelKeys)->toBe($issuedSelKeys);

    // 4. Optional location cache write throws while critical selection-token puts succeed -> overall succeeds!
    $optFailStore = Mockery::mock(Repository::class);
    $optFailStore->shouldReceive('get')->once()->andReturn(null);
    $optFailStore->shouldReceive('put')->withArgs(fn ($k) => str_starts_with($k, ShippingQuoteService::LOCATION_CACHE_PREFIX))->once()->andThrow(new RuntimeException('Optional cache write error'));
    $optFailStore->shouldReceive('put')->withArgs(fn ($k) => str_starts_with($k, ShippingQuoteService::SELECTION_TOKEN_PREFIX))->twice()->andReturn(true);
    Cache::shouldReceive('store')->with('mocked_token_store')->once()->andReturn($optFailStore);

    $optFailOk = $service->searchLocationsForContext($donor, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'gambir');
    expect($optFailOk['ok'])->toBeTrue()->and(count($optFailOk['items']))->toBe(2);

    // 5. Quote token issuance failures (resolve throws, false write, mid-loop throw)
    $validOriginRecord = [
        'user_id' => 101,
        'purpose' => ShippingQuoteService::PURPOSE_DONOR_ORIGIN,
        'campaign_id' => 501,
        'destination_id' => 31555,
        'label' => 'KEMAYORAN, JAKARTA PUSAT',
        'issued_at' => now('UTC')->timestamp - 5,
        'expires_at' => now('UTC')->timestamp + 600,
    ];
    $originToken = str_repeat('a', 64);

    // 5a. resolve throws after origin lookup
    Cache::swap(new \Illuminate\Cache\CacheManager(app()));
    $arrayStore->flush();
    $originOnlyStore = Mockery::mock(Repository::class);
    $originOnlyStore->shouldReceive('get')->once()->andReturn($validOriginRecord);
    $callCount = 0;
    Cache::shouldReceive('store')->with('array')->zeroOrMoreTimes()->andReturn($arrayStore);
    Cache::shouldReceive('store')->with('mocked_token_store')->twice()->andReturnUsing(function () use (&$callCount, $originOnlyStore) {
        $callCount++;
        if ($callCount === 1) {
            return $originOnlyStore;
        }
        throw new RuntimeException('QUOTE_STORE_CONN_REFUSED');
    });

    $quoteResolveFail = $service->requestQuotesForCampaign($donor, $campaign, $originToken, 1000, 'JNE');
    expect($quoteResolveFail['ok'])->toBeFalse();
    expect($quoteResolveFail['error_code'])->toBe(ShippingQuoteService::ERROR_QUOTE_STORE_UNAVAILABLE);
    expect($quoteResolveFail['quotes'])->toBe([]);
    expect($quoteResolveFail['message'])->not->toContain('QUOTE_STORE_CONN_REFUSED');

    // 5b. Quote token write returns false
    Cache::swap(new \Illuminate\Cache\CacheManager(app()));
    $arrayStore->flush();
    $qFalseStore = Mockery::mock(Repository::class);
    $qFalseStore->shouldReceive('get')->once()->andReturn($validOriginRecord);
    $qFalseStore->shouldReceive('put')->once()->andReturn(false);
    Cache::shouldReceive('store')->with('array')->zeroOrMoreTimes()->andReturn($arrayStore);
    Cache::shouldReceive('store')->with('mocked_token_store')->twice()->andReturn($qFalseStore);

    $qFalseRes = $service->requestQuotesForCampaign($donor, $campaign, $originToken, 1000, 'JNE');
    expect($qFalseRes['ok'])->toBeFalse()->and($qFalseRes['error_code'])->toBe(ShippingQuoteService::ERROR_QUOTE_STORE_UNAVAILABLE)->and($qFalseRes['quotes'])->toBe([]);

    // 5c. Multi-option quote issuance fails midway (1st stored, 2nd throws, 1st cleaned via forget)
    Cache::swap(new \Illuminate\Cache\CacheManager(app()));
    $arrayStore->flush();
    $issuedQuoteKeys = [];
    $forgottenQuoteKeys = [];
    $qMidStore = Mockery::mock(Repository::class);
    $qMidStore->shouldReceive('get')->once()->andReturn($validOriginRecord);
    $qMidStore->shouldReceive('put')->twice()->andReturnUsing(function ($key) use (&$issuedQuoteKeys) {
        if (count($issuedQuoteKeys) === 0) {
            $issuedQuoteKeys[] = $key;

            return true;
        }

        throw new RuntimeException('MID_LOOP_QUOTE_ERR');
    });
    $qMidStore->shouldReceive('forget')->once()->andReturnUsing(function ($key) use (&$forgottenQuoteKeys) {
        $forgottenQuoteKeys[] = $key;

        return true;
    });
    $qMidStore->shouldNotReceive('flush');
    Cache::shouldReceive('store')->with('array')->zeroOrMoreTimes()->andReturn($arrayStore);
    Cache::shouldReceive('store')->with('mocked_token_store')->twice()->andReturn($qMidStore);

    $qMidRes = $service->requestQuotesForCampaign($donor, $campaign, $originToken, 1000, 'JNE');
    expect($qMidRes['ok'])->toBeFalse();
    expect($qMidRes['error_code'])->toBe(ShippingQuoteService::ERROR_QUOTE_STORE_UNAVAILABLE);
    expect($qMidRes['quotes'])->toBe([]);
    expect($qMidRes['message'])->not->toContain('MID_LOOP_QUOTE_ERR');
    expect($forgottenQuoteKeys)->toBe($issuedQuoteKeys);
});

test('C-03 unit: validates required bound quote parameters, destination fingerprint, and bounded cached selection/quote records', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'id' => 31555,
                'label' => 'KEMAYORAN, JAKARTA PUSAT',
                'province_name' => 'DKI JAKARTA',
                'city_name' => 'JAKARTA PUSAT',
                'district_name' => 'KEMAYORAN',
                'subdistrict_name' => 'KEMAYORAN',
                'zip_code' => '10620',
            ]],
        ], 200),
        'https://rajaongkir.komerce.id/api/v1/calculate/domestic-cost' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'name' => 'JNE',
                'code' => 'jne',
                'service' => 'REG',
                'description' => 'Layanan Reguler',
                'cost' => 18000,
                'etd' => '2-3',
            ]],
        ], 200),
    ]);

    $service = new ShippingQuoteService(new RajaOngkirShippingClient(), new CourierMapper());
    $donor = makeSyntheticUser(101);
    $campaign = makeSyntheticGoodsCampaign(501, 68423, 'BANDUNG WETAN, BANDUNG');

    $originToken = $service->searchLocationsForContext($donor, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501, 'kemayoran')['items'][0]['selection_token'];
    $quoteToken = $service->requestQuotesForCampaign($donor, $campaign, $originToken, 1000, 'JNE')['quotes'][0]['quote_token'];

    $validContext = [
        'courier' => 'JNE',
        'berat_gram' => 1000,
        'origin_destination_id' => 31555,
        'layanan_kurir' => 'REG',
    ];

    // Missing required bound parameters must NEVER skip validation
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, array_merge($validContext, ['origin_destination_id' => null]))['reason'])->toBe('origin_missing');
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, array_merge($validContext, ['berat_gram' => null]))['reason'])->toBe('weight_missing');
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, array_merge($validContext, ['layanan_kurir' => null]))['reason'])->toBe('service_missing');
    expect($service->validateQuoteToken($quoteToken, $donor, $campaign, array_merge($validContext, ['layanan_kurir' => '']))['reason'])->toBe('service_missing');

    // Same destination ID with changed authoritative label rejected both pre-tx and in locked tx revalidation
    $sameIdChangedLabel = makeSyntheticGoodsCampaign(501, 68423, 'COBLONG, BANDUNG');
    expect($service->validateQuoteToken($quoteToken, $donor, $sameIdChangedLabel, $validContext)['reason'])->toBe('campaign_destination_changed');
    $validQuoteRecord = $service->validateQuoteToken($quoteToken, $donor, $campaign, $validContext)['quote'];
    expect($service->revalidateLockedCampaignQuote($validQuoteRecord, $sameIdChangedLabel)['ok'])->toBeFalse();

    // Malformed cached selection token records (bad id, missing issued_at, issued_at > expires_at, empty label, bad purpose)
    $selKey = ShippingQuoteService::SELECTION_TOKEN_PREFIX . hash('sha256', $originToken);
    $goodSel = Cache::store('array')->get($selKey);
    foreach ([
        ['destination_id' => 0],
        ['destination_id' => '31555'],
        ['label' => '   '],
        ['issued_at' => $goodSel['expires_at'] + 10],
        ['purpose' => 'unknown_purpose'],
    ] as $mutation) {
        Cache::store('array')->put($selKey, array_merge($goodSel, $mutation), 900);
        expect($service->resolveLocationSelectionToken($originToken, $donor, ShippingQuoteService::PURPOSE_DONOR_ORIGIN, 501))->toBeNull();
    }

    // Malformed cached quote records (weight overflow, courier_code mismatch, missing destination_label, issued_at > expires_at, out-of-range destination_id)
    $qKey = ShippingQuoteService::QUOTE_TOKEN_PREFIX . hash('sha256', $quoteToken);
    $goodQuote = Cache::store('array')->get($qKey);
    foreach ([
        ['weight_grams' => 500001],
        ['courier_code' => 'sicepat'],
        ['destination_label' => ''],
        ['origin_destination_id' => 0],
        ['issued_at' => $goodQuote['expires_at'] + 5],
        ['cost_idr' => 0],
    ] as $mutation) {
        Cache::store('array')->put($qKey, array_merge($goodQuote, $mutation), 900);
        expect($service->validateQuoteToken($quoteToken, $donor, $campaign, $validContext)['reason'])->toBe('malformed_quote_record');
    }
});
