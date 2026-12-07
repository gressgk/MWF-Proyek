<?php

use App\Events\DonationPaymentVerified;
use App\Services\CourierMapper;
use App\Services\RajaOngkirShippingClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

uses(TestCase::class);

const DESTINATION_FAKE_URL = 'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*';
const COST_FAKE_URL = 'https://rajaongkir.komerce.id/api/v1/calculate/domestic-cost';

beforeEach(function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.default'))->toBe('mysql');
    expect(config('database.connections.mysql.database'))->toBe('wecare_testing');
    expect((string) config('database.connections.mysql.url', ''))->toBe('');

    Http::preventStrayRequests();
    Log::spy();

    config([
        'services.rajaongkir.enabled' => true,
        'services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY',
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.connect_timeout' => 3,
        'services.rajaongkir.timeout' => 8,
    ]);
});

afterEach(function () {
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.connect_timeout' => 3,
        'services.rajaongkir.timeout' => 8,
    ]);
});

// ============================================================
// Group F — Configuration safety
// ============================================================

test('Group F: rejects unsafe or incomplete configuration before dispatching any HTTP request', function (array $overrideConfig, string $expectedErrorCode) {
    Http::fake();
    config($overrideConfig);

    $client = new RajaOngkirShippingClient();
    $destResult = $client->searchDomesticDestinations('jakarta');
    $costResult = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');

    expect($destResult['ok'])->toBeFalse();
    expect($destResult['error_code'])->toBe($expectedErrorCode);
    expect($destResult['http_status'])->toBeNull();
    expect($destResult['data'])->toBe([]);

    expect($costResult['ok'])->toBeFalse();
    expect($costResult['error_code'])->toBe($expectedErrorCode);
    expect($costResult['http_status'])->toBeNull();
    expect($costResult['data'])->toBe([]);

    Http::assertNothingSent();
})->with([
    '1. disabled integration' => [
        ['services.rajaongkir.enabled' => false],
        RajaOngkirShippingClient::ERROR_INTEGRATION_DISABLED,
    ],
    '2. missing API key' => [
        ['services.rajaongkir.api_key' => null],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_MISSING,
    ],
    '3a. empty API key' => [
        ['services.rajaongkir.api_key' => ''],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_MISSING,
    ],
    '3b. whitespace-only API key' => [
        ['services.rajaongkir.api_key' => "   \t  "],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_MISSING,
    ],
    '4. invalid base URL syntax' => [
        ['services.rajaongkir.base_url' => 'not a valid url'],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
    '5. unexpected host' => [
        ['services.rajaongkir.base_url' => 'https://api.komship.id/api/v1'],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
    '6. insecure HTTP URL' => [
        ['services.rajaongkir.base_url' => 'http://rajaongkir.komerce.id/api/v1'],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
    '7a. unexpected query string in base URL' => [
        ['services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1?foo=bar'],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
    '7b. unexpected fragment in base URL' => [
        ['services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1#frag'],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
    '7c. unexpected base path replacement' => [
        ['services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v2'],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
    '8a. zero timeout configuration' => [
        ['services.rajaongkir.timeout' => 0],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
    '8b. connect_timeout greater than timeout' => [
        ['services.rajaongkir.connect_timeout' => 10, 'services.rajaongkir.timeout' => 5],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
    '8c. non-numeric timeout configuration' => [
        ['services.rajaongkir.timeout' => 'fast'],
        RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID,
    ],
]);

test('Group F9: valid synthetic configuration allows narrowly faked dispatch', function () {
    Http::fake([
        DESTINATION_FAKE_URL => Http::response([
            'meta' => ['message' => 'Success Get Domestic Destinations', 'code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->searchDomesticDestinations('jakarta');

    expect($result['ok'])->toBeTrue();
    expect($result['http_status'])->toBe(200);
    expect($result['data'])->toBe([]);
    Http::assertSentCount(1);
});

// ============================================================
// Group G — Location lookup request contract
// ============================================================

test('Group G: location lookup sends exact GET request, key header, URL-encoded query params, and no body', function () {
    Http::fake([
        DESTINATION_FAKE_URL => Http::response([
            'meta' => ['message' => 'Success Get Domestic Destinations', 'code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->searchDomesticDestinations('  Jakarta   Selatan ', 15, 30);

    expect($result['ok'])->toBeTrue();
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        $parts = parse_url($request->url());
        parse_str($parts['query'] ?? '', $query);

        return $request->method() === 'GET'
            && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') === 'rajaongkir.komerce.id'
            && ($parts['path'] ?? '') === '/api/v1/destination/domestic-destination'
            && $query === [
                'search' => 'Jakarta Selatan',
                'limit' => '15',
                'offset' => '30',
            ]
            && (str_contains($request->url(), 'search=Jakarta%20Selatan') || str_contains($request->url(), 'search=Jakarta+Selatan'))
            && $request->header('key') === ['TEST_ONLY_RAJAONGKIR_KEY']
            && !$request->hasHeader('Authorization')
            && $request->body() === '';
    });
});

test('Group G: rejects invalid location lookup inputs with zero HTTP requests', function (string $search, int $limit, int $offset) {
    Http::fake();
    $client = new RajaOngkirShippingClient();

    $result = $client->searchDomesticDestinations($search, $limit, $offset);

    expect($result['ok'])->toBeFalse();
    expect($result['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);
    expect($result['http_status'])->toBeNull();
    Http::assertNothingSent();
})->with([
    'empty search' => ['', 10, 0],
    'whitespace only' => ['   ', 10, 0],
    'too short single char' => ['a', 10, 0],
    'too long > 100 chars' => [str_repeat('a', 101), 10, 0],
    'URL query injection' => ['jakarta?extra=1', 10, 0],
    'URL scheme injection' => ['https://evil.test/jakarta', 10, 0],
    'symbols only' => ['---', 10, 0],
    'limit below min' => ['jakarta', 0, 0],
    'limit above max' => ['jakarta', 51, 0],
    'negative offset' => ['jakarta', 10, -1],
    'offset above max' => ['jakarta', 10, 1001],
]);

// ============================================================
// Group H — Location lookup response contract
// ============================================================

test('Group H: normalizes multiple valid destinations, preserves leading-zero zip_code string, and strips raw extras', function () {
    Http::fake([
        DESTINATION_FAKE_URL => Http::response([
            'meta' => ['message' => 'Success Get Domestic Destinations', 'code' => 200, 'status' => 'success'],
            'data' => [
                [
                    'id' => 31555,
                    'label' => 'KEMAYORAN, KEMAYORAN, JAKARTA PUSAT, DKI JAKARTA, 10620',
                    'province_name' => 'DKI JAKARTA',
                    'city_name' => 'JAKARTA PUSAT',
                    'district_name' => 'KEMAYORAN',
                    'subdistrict_name' => 'KEMAYORAN',
                    'zip_code' => '01062',
                    'raw_internal_flag' => 'should_be_stripped',
                ],
                [
                    'id' => '68423',
                    'label' => 'BANDUNG WETAN, BANDUNG, JAWA BARAT',
                    'province_name' => 'JAWA BARAT',
                    'city_name' => 'BANDUNG',
                    'district_name' => 'BANDUNG WETAN',
                    'subdistrict_name' => 'CITARUM',
                    'zip_code' => '',
                ],
            ],
        ], 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->searchDomesticDestinations('kemayoran');

    expect($result['ok'])->toBeTrue();
    expect($result['error_code'])->toBeNull();
    expect($result['http_status'])->toBe(200);
    expect($result['data'])->toBe([
        [
            'id' => 31555,
            'label' => 'KEMAYORAN, KEMAYORAN, JAKARTA PUSAT, DKI JAKARTA, 10620',
            'province_name' => 'DKI JAKARTA',
            'city_name' => 'JAKARTA PUSAT',
            'district_name' => 'KEMAYORAN',
            'subdistrict_name' => 'KEMAYORAN',
            'zip_code' => '01062',
        ],
        [
            'id' => 68423,
            'label' => 'BANDUNG WETAN, BANDUNG, JAWA BARAT',
            'province_name' => 'JAWA BARAT',
            'city_name' => 'BANDUNG',
            'district_name' => 'BANDUNG WETAN',
            'subdistrict_name' => 'CITARUM',
            'zip_code' => null,
        ],
    ]);
    expect(array_key_exists('raw_internal_flag', $result['data'][0]))->toBeFalse();
});

test('Group H (S-02): accepts documented boolean meta.status=true variant with code=200', function () {
    Http::fake([
        DESTINATION_FAKE_URL => Http::response([
            'meta' => ['message' => 'Success Get Domestic Destinations', 'code' => 200, 'status' => true],
            'data' => [
                [
                    'id' => 101,
                    'label' => 'GAMBIR, JAKARTA PUSAT',
                    'province_name' => 'DKI JAKARTA',
                    'city_name' => 'JAKARTA PUSAT',
                    'district_name' => 'GAMBIR',
                    'subdistrict_name' => 'GAMBIR',
                    'zip_code' => '10110',
                ],
            ],
        ], 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->searchDomesticDestinations('gambir');

    expect($result['ok'])->toBeTrue();
    expect($result['data'])->toHaveCount(1);
    expect($result['data'][0]['id'])->toBe(101);
});

test('Group H: rejects malformed destination responses and invalid envelopes', function (array $payload, string $expectedErrorCode) {
    Http::fake([
        DESTINATION_FAKE_URL => Http::response($payload, 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->searchDomesticDestinations('jakarta');

    expect($result['ok'])->toBeFalse();
    expect($result['error_code'])->toBe($expectedErrorCode);
    expect($result['data'])->toBe([]);
})->with([
    'missing data key' => [
        ['meta' => ['code' => 200, 'status' => 'success']],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'null data on success' => [
        ['meta' => ['code' => 200, 'status' => 'success'], 'data' => null],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'associative object instead of list' => [
        ['meta' => ['code' => 200, 'status' => 'success'], 'data' => ['id' => 1]],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'zero destination id' => [
        [
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'id' => 0,
                'label' => 'X',
                'province_name' => 'P',
                'city_name' => 'C',
                'district_name' => 'D',
                'subdistrict_name' => 'S',
                'zip_code' => '10110',
            ]],
        ],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'missing label' => [
        [
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'id' => 12,
                'label' => '',
                'province_name' => 'P',
                'city_name' => 'C',
                'district_name' => 'D',
                'subdistrict_name' => 'S',
                'zip_code' => '10110',
            ]],
        ],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'integer zip_code losing leading zero' => [
        [
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'id' => 12,
                'label' => 'Label',
                'province_name' => 'P',
                'city_name' => 'C',
                'district_name' => 'D',
                'subdistrict_name' => 'S',
                'zip_code' => 10110,
            ]],
        ],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'arbitrary truthy meta.status' => [
        ['meta' => ['code' => 200, 'status' => 'ok'], 'data' => []],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'conflicting meta.code 200 with status error' => [
        ['meta' => ['code' => 200, 'status' => 'error'], 'data' => []],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
]);

// ============================================================
// Group I — Domestic cost request contract
// ============================================================

test('Group I: domestic cost sends POST form-urlencoded with key header and mapped courier code', function (string $localCourier, string $expectedCode, string $expectedCanonical) {
    Http::fake([
        COST_FAKE_URL => Http::response([
            'meta' => ['message' => 'Success Calculate Domestic Shipping cost', 'code' => 200, 'status' => 'success'],
            'data' => [
                [
                    'name' => $expectedCanonical,
                    'code' => $expectedCode,
                    'service' => 'REG',
                    'description' => 'Reguler',
                    'cost' => 18000,
                    'etd' => '2-3',
                ],
            ],
        ], 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->calculateDomesticCost(31555, 68423, 1000, $localCourier);

    expect($result['ok'])->toBeTrue();
    expect($result['data'][0]['courier'])->toBe($expectedCanonical);
    expect($result['data'][0]['courier_code'])->toBe($expectedCode);
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($expectedCode) {
        return $request->method() === 'POST'
            && $request->url() === COST_FAKE_URL
            && $request->isForm()
            && $request->header('key') === ['TEST_ONLY_RAJAONGKIR_KEY']
            && !$request->hasHeader('Authorization')
            && $request->data() === [
                'origin' => 31555,
                'destination' => 68423,
                'weight' => 1000,
                'courier' => $expectedCode,
            ];
    });
})->with([
    'JNE' => ['JNE', 'jne', 'JNE'],
    'J&T Express' => ['J&T Express', 'jnt', 'J&T Express'],
    'SiCepat' => ['SiCepat', 'sicepat', 'SiCepat'],
]);

test('Group I: rejects invalid parameters and unsupported couriers before HTTP dispatch', function (int $origin, int $dest, int $weight, string $courier, string $expectedError) {
    Http::fake();
    $client = new RajaOngkirShippingClient();

    $result = $client->calculateDomesticCost($origin, $dest, $weight, $courier);

    expect($result['ok'])->toBeFalse();
    expect($result['error_code'])->toBe($expectedError);
    expect($result['http_status'])->toBeNull();
    Http::assertNothingSent();
})->with([
    'zero origin' => [0, 68423, 1000, 'JNE', RajaOngkirShippingClient::ERROR_INVALID_INPUT],
    'negative destination' => [31555, -1, 1000, 'JNE', RajaOngkirShippingClient::ERROR_INVALID_INPUT],
    'zero weight' => [31555, 68423, 0, 'JNE', RajaOngkirShippingClient::ERROR_INVALID_INPUT],
    'excessive weight > 500kg' => [31555, 68423, 500001, 'JNE', RajaOngkirShippingClient::ERROR_INVALID_INPUT],
    'empty courier' => [31555, 68423, 1000, '   ', RajaOngkirShippingClient::ERROR_INVALID_INPUT],
    'unsupported POS courier' => [31555, 68423, 1000, 'POS', RajaOngkirShippingClient::ERROR_UNSUPPORTED_COURIER],
    'multi courier string rejected' => [31555, 68423, 1000, 'jne:jnt', RajaOngkirShippingClient::ERROR_UNSUPPORTED_COURIER],
]);

// ============================================================
// Group J — Domestic cost response contract
// ============================================================

test('Group J: normalizes multiple services, empty data, exact IDR integers/strings, and unavailable ETD', function () {
    Http::fake([
        COST_FAKE_URL => Http::sequence()
            ->push([
                'meta' => ['message' => 'Success Calculate Domestic Shipping cost', 'code' => 200, 'status' => 'success'],
                'data' => [
                    [
                        'name' => 'JNE',
                        'code' => 'jne',
                        'service' => 'REG',
                        'description' => 'Layanan Reguler',
                        'cost' => 18000,
                        'etd' => '2-3',
                    ],
                    [
                        'name' => 'JNE',
                        'code' => 'JNE',
                        'service' => 'YES',
                        'description' => 'Yakin Esok Sampai',
                        'cost' => '32000',
                        'etd' => '-',
                    ],
                ],
            ], 200)
            ->push([
                'meta' => ['message' => 'Success Calculate Domestic Shipping cost', 'code' => 200, 'status' => 'success'],
                'data' => [],
            ], 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $multi = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');
    $empty = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');

    expect($multi['ok'])->toBeTrue();
    expect($multi['data'])->toBe([
        [
            'courier' => 'JNE',
            'courier_code' => 'jne',
            'service' => 'REG',
            'description' => 'Layanan Reguler',
            'cost_idr' => 18000,
            'etd' => '2-3',
        ],
        [
            'courier' => 'JNE',
            'courier_code' => 'jne',
            'service' => 'YES',
            'description' => 'Yakin Esok Sampai',
            'cost_idr' => 32000,
            'etd' => null,
        ],
    ]);

    expect($empty['ok'])->toBeTrue();
    expect($empty['error_code'])->toBeNull();
    expect($empty['data'])->toBe([]);
});

test('Group J: rejects invalid monetary cost values without float drift or zero fabrication', function (mixed $badCost) {
    Http::fake([
        COST_FAKE_URL => Http::response([
            'meta' => ['message' => 'Success', 'code' => 200, 'status' => 'success'],
            'data' => [[
                'name' => 'JNE',
                'code' => 'jne',
                'service' => 'REG',
                'description' => 'Reguler',
                'cost' => $badCost,
                'etd' => '2-3',
            ]],
        ], 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');

    expect($result['ok'])->toBeFalse();
    expect($result['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_RESPONSE);
    expect($result['data'])->toBe([]);
})->with([
    'zero int' => [0],
    'zero string' => ['0'],
    'negative int' => [-18000],
    'negative string' => ['-18000'],
    'float fractional' => [18000.5],
    'string fractional' => ['18000.50'],
    'string decimal .00' => ['18000.00'],
    'scientific notation' => ['1.8e4'],
    'boolean true' => [true],
    'boolean false' => [false],
    'comma formatted' => ['18,000'],
    'leading zero string' => ['018000'],
    'overflow beyond decimal(12,2)' => [10000000000],
    'array value' => [[18000]],
    'null value' => [null],
]);

test('Group J: rejects missing service, courier mismatch, nested legacy costs[], HTTP 200 provider error, and conflicting indicators', function (array $payload, string $expectedError) {
    Http::fake([
        COST_FAKE_URL => Http::response($payload, 200),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');

    expect($result['ok'])->toBeFalse();
    expect($result['error_code'])->toBe($expectedError);
    expect($result['data'])->toBe([]);
})->with([
    'missing service field' => [
        [
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [['name' => 'JNE', 'code' => 'jne', 'service' => '', 'cost' => 18000, 'etd' => '2-3']],
        ],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'mismatched courier identity' => [
        [
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [['name' => 'J&T', 'code' => 'jnt', 'service' => 'EZ', 'cost' => 18000, 'etd' => '2-3']],
        ],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'legacy nested costs[] structure rejected' => [
        [
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [['code' => 'jne', 'costs' => [['service' => 'REG', 'cost' => [['value' => 18000]]]]]],
        ],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'provider application-level error inside HTTP 200' => [
        [
            'meta' => ['message' => 'Origin not found', 'code' => 400, 'status' => 'error'],
            'data' => null,
        ],
        RajaOngkirShippingClient::ERROR_PROVIDER_REJECTED,
    ],
    'conflicting meta code 400 with status success' => [
        [
            'meta' => ['message' => 'Conflict', 'code' => 400, 'status' => 'success'],
            'data' => [],
        ],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
    'conflicting meta code 200 with status false' => [
        [
            'meta' => ['message' => 'Conflict', 'code' => 200, 'status' => false],
            'data' => null,
        ],
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
    ],
]);

// ============================================================
// Group K — Transport failures
// ============================================================

test('Group K: maps transport HTTP error statuses and redirects cleanly with zero retries', function (int $status, mixed $body, array $headers, string $expectedError) {
    Http::fake([
        COST_FAKE_URL => Http::response($body, $status, $headers),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');

    expect($result['ok'])->toBeFalse();
    expect($result['error_code'])->toBe($expectedError);
    expect($result['http_status'])->toBe($status);
    expect($result['data'])->toBe([]);
    Http::assertSentCount(1);
})->with([
    'HTTP 401' => [401, ['meta' => ['code' => 401, 'status' => 'error']], [], RajaOngkirShippingClient::ERROR_AUTHENTICATION_FAILED],
    'HTTP 403' => [403, ['meta' => ['code' => 403, 'status' => 'error']], [], RajaOngkirShippingClient::ERROR_AUTHENTICATION_FAILED],
    'HTTP 404' => [404, ['meta' => ['code' => 404, 'status' => 'error']], [], RajaOngkirShippingClient::ERROR_PROVIDER_REJECTED],
    'HTTP 429' => [429, ['meta' => ['code' => 429, 'status' => 'error']], [], RajaOngkirShippingClient::ERROR_RATE_LIMITED],
    'HTTP 500' => [500, ['meta' => ['code' => 500, 'status' => 'error']], [], RajaOngkirShippingClient::ERROR_PROVIDER_UNAVAILABLE],
    'HTTP 503' => [503, 'Service Unavailable', [], RajaOngkirShippingClient::ERROR_PROVIDER_UNAVAILABLE],
    'HTTP 302 redirect' => [302, '', ['Location' => 'https://attacker.example/leak'], RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'HTTP 200 non-JSON' => [200, '<html>Gateway Error</html>', [], RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'HTTP 200 malformed JSON' => [200, '{"meta":{"code":200', [], RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
]);

test('Group K: handles ConnectionException and timeout cleanly with zero retries', function (string $exceptionMessage) {
    $attempts = 0;
    Http::fake([
        DESTINATION_FAKE_URL => function () use (&$attempts, $exceptionMessage) {
            $attempts++;
            throw new ConnectionException($exceptionMessage);
        },
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->searchDomesticDestinations('bandung');

    expect($result['ok'])->toBeFalse();
    expect($result['error_code'])->toBe(RajaOngkirShippingClient::ERROR_CONNECTION_FAILURE);
    expect($result['http_status'])->toBeNull();
    expect($result['data'])->toBe([]);
    expect($attempts)->toBe(1);
})->with([
    'connection refused' => ['cURL error 7: Failed to connect'],
    'timeout' => ['cURL error 28: Operation timed out after 8001 milliseconds'],
]);

// ============================================================
// Group L — Secret redaction
// ============================================================

test('Group L: never exposes API keys, raw provider messages, or transport exception messages in results, logs, or serialization', function () {
    $secretKey = 'SYNTHETIC_SECRET_KEY_999111';
    $rawProviderLeak = 'RAW_PROVIDER_LEAK_TOKEN_888222';
    $rawExceptionLeak = 'RAW_TRANSPORT_LEAK_URL_777333';

    config(['services.rajaongkir.api_key' => $secretKey]);

    $capturedLogs = [];
    Log::shouldReceive('info')
        ->twice()
        ->andReturnUsing(function (string $message, array $context) use (&$capturedLogs) {
            $capturedLogs[] = ['message' => $message, 'context' => $context];
        });

    Http::fake([
        COST_FAKE_URL => Http::response([
            'meta' => ['message' => $rawProviderLeak, 'code' => 401, 'status' => 'error'],
            'data' => null,
        ], 401),
        DESTINATION_FAKE_URL => fn () => throw new ConnectionException($rawExceptionLeak),
    ]);

    $client = new RajaOngkirShippingClient();
    $authFailure = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');
    $connFailure = $client->searchDomesticDestinations('jakarta');

    $serializedClient = serialize($client);
    $encodedOutputs = json_encode([$authFailure, $connFailure, $capturedLogs]);

    expect($encodedOutputs)->not->toContain($secretKey);
    expect($encodedOutputs)->not->toContain($rawProviderLeak);
    expect($encodedOutputs)->not->toContain($rawExceptionLeak);
    expect($serializedClient)->not->toContain($secretKey);

    expect($capturedLogs)->toHaveCount(2);
    expect(array_keys($capturedLogs[0]['context']))->toBe([
        'provider',
        'operation',
        'http_status',
        'elapsed_ms',
        'result',
        'error_class',
    ]);
    expect($capturedLogs[0]['context']['provider'])->toBe('rajaongkir_shipping_cost');
    expect($capturedLogs[0]['context']['result'])->toBe(RajaOngkirShippingClient::ERROR_AUTHENTICATION_FAILED);
    expect($capturedLogs[1]['context']['result'])->toBe(RajaOngkirShippingClient::ERROR_CONNECTION_FAILURE);
    expect($capturedLogs[1]['context']['error_class'])->toBe(ConnectionException::class);
});

test('Group L: diagnostic logging failure never alters the sanitized failure contract', function () {
    Log::shouldReceive('info')->once()->andThrow(new RuntimeException('Simulated log sink failure'));

    Http::fake([
        COST_FAKE_URL => Http::response(['meta' => ['code' => 429, 'status' => 'error']], 429),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');

    expect($result['ok'])->toBeFalse();
    expect($result['error_code'])->toBe(RajaOngkirShippingClient::ERROR_RATE_LIMITED);
    expect($result['http_status'])->toBe(429);
    expect($result['data'])->toBe([]);
});

// ============================================================
// Group M — Scope preservation
// ============================================================

test('Group M: exposes only authorized provider methods and causes zero DB, payment event, or notification side effects', function () {
    $reflection = new ReflectionClass(RajaOngkirShippingClient::class);
    $publicMethods = array_values(array_map(
        fn (ReflectionMethod $m) => $m->getName(),
        array_filter($reflection->getMethods(ReflectionMethod::IS_PUBLIC), fn (ReflectionMethod $m) => !$m->isConstructor())
    ));

    expect($publicMethods)->toBe([
        'searchDomesticDestinations',
        'calculateDomesticCost',
        'trackWaybill',
    ]);

    Event::fake([DonationPaymentVerified::class]);
    Notification::fake();

    $queryCount = 0;
    DB::listen(function () use (&$queryCount) {
        $queryCount++;
    });

    Http::fake([
        DESTINATION_FAKE_URL => Http::response([
            'meta' => ['message' => 'Success', 'code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
        COST_FAKE_URL => Http::response([
            'meta' => ['message' => 'Success', 'code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
    ]);

    $client = new RajaOngkirShippingClient(new CourierMapper());
    $client->searchDomesticDestinations('bandung');
    $client->calculateDomesticCost(31555, 68423, 1000, 'SiCepat');

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'track') || str_contains($request->url(), 'order'));
    Event::assertNothingDispatched();
    Notification::assertNothingSent();
    expect($queryCount)->toBe(0);
});

// ============================================================
// Group N — B-01 Literal Raw JSON Object vs Array Distinction
// ============================================================

test('Group N (B-01): preserves literal JSON object vs array distinction for destination lookup', function (string $rawJson, bool $expectedOk, ?string $expectedError, int $expectedCount) {
    Http::fake([
        DESTINATION_FAKE_URL => Http::response($rawJson, 200, ['Content-Type' => 'application/json']),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->searchDomesticDestinations('jakarta');

    expect($result['ok'])->toBe($expectedOk);
    expect($result['error_code'])->toBe($expectedError);
    expect($result['data'])->toHaveCount($expectedCount);
})->with([
    'valid empty JSON array' => [
        '{"meta":{"code":200,"status":"success"},"data":[]}',
        true,
        null,
        0,
    ],
    'valid object-shaped list item' => [
        '{"meta":{"code":200,"status":"success"},"data":[{"id":31555,"label":"KEMAYORAN, JAKARTA PUSAT","province_name":"DKI JAKARTA","city_name":"JAKARTA PUSAT","district_name":"KEMAYORAN","subdistrict_name":"KEMAYORAN","zip_code":"10620"}]}',
        true,
        null,
        1,
    ],
    'empty JSON object data {} rejected' => [
        '{"meta":{"code":200,"status":"success"},"data":{}}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'numeric-keyed JSON object data {"0":...} rejected' => [
        '{"meta":{"code":200,"status":"success"},"data":{"0":{"id":31555,"label":"KEMAYORAN","province_name":"DKI JAKARTA","city_name":"JAKARTA PUSAT","district_name":"KEMAYORAN","subdistrict_name":"KEMAYORAN","zip_code":"10620"}}}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'array-shaped root rejected' => [
        '[{"meta":{"code":200,"status":"success"},"data":[]}]',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'array-shaped meta rejected' => [
        '{"meta":[200,"success"],"data":[]}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'array-shaped list item rejected' => [
        '{"meta":{"code":200,"status":"success"},"data":[[31555,"KEMAYORAN"]]}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'malformed JSON rejected' => [
        '{"meta":{"code":200,"status":"success"},"data":[',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'mixed valid and malformed items rejected atomically' => [
        '{"meta":{"code":200,"status":"success"},"data":[{"id":31555,"label":"KEMAYORAN","province_name":"DKI JAKARTA","city_name":"JAKARTA PUSAT","district_name":"KEMAYORAN","subdistrict_name":"KEMAYORAN","zip_code":"10620"},[999]]}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
]);

test('Group N (B-01): preserves literal JSON object vs array distinction for domestic cost calculation', function (string $rawJson, bool $expectedOk, ?string $expectedError, int $expectedCount) {
    Http::fake([
        COST_FAKE_URL => Http::response($rawJson, 200, ['Content-Type' => 'application/json']),
    ]);

    $client = new RajaOngkirShippingClient();
    $result = $client->calculateDomesticCost(31555, 68423, 1000, 'JNE');

    expect($result['ok'])->toBe($expectedOk);
    expect($result['error_code'])->toBe($expectedError);
    expect($result['data'])->toHaveCount($expectedCount);
})->with([
    'valid empty JSON array' => [
        '{"meta":{"code":200,"status":"success"},"data":[]}',
        true,
        null,
        0,
    ],
    'valid object-shaped list item' => [
        '{"meta":{"code":200,"status":"success"},"data":[{"name":"JNE","code":"jne","service":"REG","description":"Reguler","cost":18000,"etd":"2-3"}]}',
        true,
        null,
        1,
    ],
    'empty JSON object data {} rejected' => [
        '{"meta":{"code":200,"status":"success"},"data":{}}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'numeric-keyed JSON object data {"0":...} rejected' => [
        '{"meta":{"code":200,"status":"success"},"data":{"0":{"code":"jne","service":"REG","cost":18000}}}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'array-shaped root rejected' => [
        '[{"meta":{"code":200,"status":"success"},"data":[]}]',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'array-shaped meta rejected' => [
        '{"meta":[200,"success"],"data":[]}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'array-shaped list item rejected' => [
        '{"meta":{"code":200,"status":"success"},"data":[["jne","REG",18000]]}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'malformed JSON rejected' => [
        '{"meta":{"code":200,"status":"success"},"data":[{"code":"jne"',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
    'mixed valid and malformed items rejected atomically' => [
        '{"meta":{"code":200,"status":"success"},"data":[{"name":"JNE","code":"jne","service":"REG","description":"Reguler","cost":18000,"etd":"2-3"},{"code":"jne","service":"YES","cost":-5}]}',
        false,
        RajaOngkirShippingClient::ERROR_INVALID_RESPONSE,
        0,
    ],
]);

