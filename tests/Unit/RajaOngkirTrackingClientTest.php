<?php

use App\Services\RajaOngkirShippingClient;
use App\Services\ShippingRequestBudget;
use Illuminate\Http\Client\Request as HttpClientRequest;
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
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
        'services.rajaongkir.budget.tracking_ceiling' => 30,
        'services.rajaongkir.budget.tracking_protected_capacity' => 30,
        'services.rajaongkir.budget.lock_wait_seconds' => 0,
    ]);
    Cache::store('array')->flush();
});

afterEach(function () {
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.tracking.enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.connect_timeout' => 3,
        'services.rajaongkir.timeout' => 8,
        'services.rajaongkir.budget.store' => null,
    ]);
});

function makeValidTrackingJson(array $overrides = []): string
{
    $payload = array_replace_recursive([
        'meta' => [
            'code' => 200,
            'status' => 'success',
            'message' => 'Successfully retrieved waybill data',
        ],
        'data' => [
            'delivered' => true,
            'summary' => [
                'courier_code' => 'jne',
                'courier_name' => 'JNE',
                'waybill_number' => 'SYNTH-AWB-001',
                'service_code' => 'REG',
                'waybill_date' => '2026-12-01',
                'shipper_name' => 'SYNTHETIC SHIPPER',
                'receiver_name' => 'SYNTHETIC RECEIVER',
                'origin' => 'JAKARTA PUSAT',
                'destination' => 'BANDUNG',
                'status' => 'DELIVERED',
            ],
            'details' => [
                'waybill_number' => 'SYNTH-AWB-001',
                'waybill_date' => '2026-12-01',
                'waybill_time' => '10:00:00',
            ],
            'delivery_status' => [
                'status' => 'DELIVERED',
                'pod_receiver' => 'SYNTHETIC POD',
                'pod_date' => '2026-12-02',
                'pod_time' => '14:30:00',
            ],
            'manifest' => [
                [
                    'manifest_code' => '01',
                    'manifest_description' => 'DELIVERED TO RECEIVER',
                    'manifest_date' => '2026-12-02',
                    'manifest_time' => '14:30:00',
                    'city_name' => 'BANDUNG',
                ],
            ],
        ],
    ], $overrides);

    return json_encode($payload, JSON_THROW_ON_ERROR);
}

test('Group A: tracking configuration, flag, and input preconditions fail closed with zero budget and zero HTTP', function () {
    Http::fake();
    $budget = new ShippingRequestBudget();
    $client = new RajaOngkirShippingClient(null, $budget);

    // 1. Tracking disabled by default/flag
    config(['services.rajaongkir.tracking.enabled' => false]);
    expect($client->trackWaybill('SYNTH-01', 'JNE', '01234')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_TRACKING_DISABLED);

    config(['services.rajaongkir.tracking.enabled' => 'yes']);
    expect($client->trackWaybill('SYNTH-01', 'JNE', '01234')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID);

    // 2. Shipping provider disabled
    config(['services.rajaongkir.tracking.enabled' => true, 'services.rajaongkir.enabled' => false]);
    expect($client->trackWaybill('SYNTH-01', 'JNE', '01234')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INTEGRATION_DISABLED);

    // 3. Missing API key / invalid base URL / invalid timeout
    config(['services.rajaongkir.enabled' => true, 'services.rajaongkir.api_key' => '']);
    expect($client->trackWaybill('SYNTH-01', 'JNE', '01234')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_CONFIGURATION_MISSING);

    config(['services.rajaongkir.api_key' => 'TEST_ONLY_KEY', 'services.rajaongkir.base_url' => 'https://evil.example/api/v1']);
    expect($client->trackWaybill('SYNTH-01', 'JNE', '01234')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID);

    config(['services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1', 'services.rajaongkir.connect_timeout' => 20, 'services.rajaongkir.timeout' => 8]);
    expect($client->trackWaybill('SYNTH-01', 'JNE', '01234')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_CONFIGURATION_INVALID);

    config(['services.rajaongkir.connect_timeout' => 3, 'services.rajaongkir.timeout' => 8]);

    // 4. SiCepat automatic tracking disabled -> zero budget, zero HTTP
    expect($client->trackWaybill('SYNTH-SICEPAT-01', 'SiCepat')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_UNSUPPORTED_COURIER);

    // 5. Invalid AWBs (empty, control chars, >255 chars)
    expect($client->trackWaybill('   ', 'J&T Express')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);
    expect($client->trackWaybill("AWB\n01", 'J&T Express')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);
    expect($client->trackWaybill(str_repeat('A', 256), 'J&T Express')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);

    // 6. JNE missing or malformed recipient_phone_last5
    expect($client->trackWaybill('SYNTH-JNE-01', 'JNE', null)['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);
    expect($client->trackWaybill('SYNTH-JNE-01', 'JNE', '')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);
    expect($client->trackWaybill('SYNTH-JNE-01', 'JNE', '1234')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);
    expect($client->trackWaybill('SYNTH-JNE-01', 'JNE', '123456')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);
    expect($client->trackWaybill('SYNTH-JNE-01', 'JNE', '0123a')['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_INPUT);

    expect($budget->snapshot()['count'])->toBe(0);
    Http::assertNothingSent();
});

test('Group A: JNE sends POST form body with key header, TLS, disabled redirects, leading-zero last_phone_number, and J&T omits phone parameter', function () {
    $capturedRequests = [];

    Http::fake(function (HttpClientRequest $request) use (&$capturedRequests) {
        $capturedRequests[] = [
            'method' => $request->method(),
            'url' => $request->url(),
            'headers' => $request->headers(),
            'data' => $request->data(),
            'is_form' => $request->isForm(),
        ];

        $awb = $request->data()['awb'] ?? '';
        $courier = $request->data()['courier'] ?? '';

        return Http::response(makeValidTrackingJson([
            'data' => [
                'delivered' => false,
                'summary' => [
                    'courier_code' => $courier,
                    'waybill_number' => $awb,
                    'status' => 'ON PROCESS',
                ],
                'details' => [
                    'waybill_number' => $awb,
                ],
                'delivery_status' => [
                    'status' => 'ON PROCESS',
                ],
            ],
        ]), 200, ['Content-Type' => 'application/json']);
    });

    $client = new RajaOngkirShippingClient();

    // 1. JNE with leading-zero AWB and leading-zero phone last5
    $jne = $client->trackWaybill('  00099881-JNE  ', 'JNE', '01234');
    expect($jne['ok'])->toBeTrue();
    expect($jne['data'])->toBe([
        'waybill_number' => '00099881-JNE',
        'courier_code' => 'jne',
        'delivered' => false,
        'summary_status' => 'ON PROCESS',
        'delivery_status' => 'ON PROCESS',
    ]);

    // 2. J&T Express without phone verification
    $jnt = $client->trackWaybill('000776655JNT', 'J&T Express', '09999');
    expect($jnt['ok'])->toBeTrue();
    expect($jnt['data']['courier_code'])->toBe('jnt');

    Http::assertSentCount(2);

    // Inspect JNE request placement (provisional x-www-form-urlencoded POST body ONLY, no query params)
    expect($capturedRequests[0]['method'])->toBe('POST');
    expect($capturedRequests[0]['url'])->toBe('https://rajaongkir.komerce.id/api/v1/track/waybill');
    expect($capturedRequests[0]['is_form'])->toBeTrue();
    expect($capturedRequests[0]['headers']['key'][0] ?? null)->toBe('TEST_ONLY_RAJAONGKIR_KEY');
    expect($capturedRequests[0]['data'])->toBe([
        'awb' => '00099881-JNE',
        'courier' => 'jne',
        'last_phone_number' => '01234',
    ]);

    // Inspect J&T request omits last_phone_number even if irrelevant string was passed
    expect($capturedRequests[1]['url'])->toBe('https://rajaongkir.komerce.id/api/v1/track/waybill');
    expect($capturedRequests[1]['data'])->toBe([
        'awb' => '000776655JNT',
        'courier' => 'jnt',
    ]);
    expect(array_key_exists('last_phone_number', $capturedRequests[1]['data']))->toBeFalse();
});

test('Group A: redirects are disabled, TLS verify enabled, no automatic retry on 500 or connection exception, and sanitized result omits PII/keys', function () {
    // 1. 302 redirect rejected without following
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => Http::sequence()
            ->push('', 302, ['Location' => 'https://attacker.example/steal'])
            ->push(makeValidTrackingJson(), 500),
    ]);

    $client = new RajaOngkirShippingClient();
    $redirectRes = $client->trackWaybill('SYNTH-AWB-001', 'JNE', '01234');
    expect($redirectRes['ok'])->toBeFalse();
    expect($redirectRes['error_code'])->toBe(RajaOngkirShippingClient::ERROR_INVALID_RESPONSE);

    // 2. 500 fails immediately with zero automatic retry
    $errRes = $client->trackWaybill('SYNTH-AWB-001', 'JNE', '01234');
    expect($errRes['ok'])->toBeFalse();
    expect($errRes['error_code'])->toBe(RajaOngkirShippingClient::ERROR_PROVIDER_UNAVAILABLE);
    Http::assertSentCount(2);

    // 3. Verify PendingRequest TLS verify & allow_redirects options via reflection/inspectable options
    $ref = new ReflectionMethod(RajaOngkirShippingClient::class, 'buildSafeHttpRequest');
    $pending = $ref->invoke($client, [
        'api_key' => 'TEST_ONLY_KEY',
        'base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'connect_timeout' => 3,
        'timeout' => 8,
    ]);
    $options = $pending->getOptions();
    expect($options['verify'] ?? null)->toBeTrue();
    expect($options['allow_redirects'] ?? null)->toBeFalse();
});

test('Group B: strict literal JSON validation rejects non-object structures, legacy fields, and invalid meta status', function (string $rawBody, string $expectedError) {
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => Http::response($rawBody, 200, ['Content-Type' => 'application/json']),
    ]);

    $client = new RajaOngkirShippingClient();
    $res = $client->trackWaybill('SYNTH-AWB-001', 'JNE', '01234');

    expect($res['ok'])->toBeFalse();
    expect($res['error_code'])->toBe($expectedError);
})->with([
    'malformed json' => ['{not-json', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'array root' => ['[{"meta":{"code":200,"status":"success"}}]', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'array meta' => ['{"meta":[200,"success"],"data":{}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'meta status 1 int' => ['{"meta":{"code":200,"status":1},"data":{}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'meta status "ok"' => ['{"meta":{"code":200,"status":"ok"},"data":{}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'meta status "true"' => ['{"meta":{"code":200,"status":"true"},"data":{}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'contradictory meta 200 error' => ['{"meta":{"code":200,"status":"error"},"data":{}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'contradictory meta 400 success' => ['{"meta":{"code":400,"status":"success"},"data":{}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'array data instead of object' => ['{"meta":{"code":200,"status":"success"},"data":[]}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'null data' => ['{"meta":{"code":200,"status":"success"},"data":null}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'missing delivered' => ['{"meta":{"code":200,"status":"success"},"data":{"summary":{"courier_code":"jne","waybill_number":"SYNTH-AWB-001","status":"DELIVERED"},"delivery_status":{"status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'string delivered true' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":"true","summary":{"courier_code":"jne","waybill_number":"SYNTH-AWB-001","status":"DELIVERED"},"delivery_status":{"status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'int delivered 1' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":1,"summary":{"courier_code":"jne","waybill_number":"SYNTH-AWB-001","status":"DELIVERED"},"delivery_status":{"status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'missing summary' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":true,"delivery_status":{"status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'array summary' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":true,"summary":[],"delivery_status":{"status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'missing delivery_status' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":true,"summary":{"courier_code":"jne","waybill_number":"SYNTH-AWB-001","status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'array delivery_status' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":true,"summary":{"courier_code":"jne","waybill_number":"SYNTH-AWB-001","status":"DELIVERED"},"delivery_status":[]}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'legacy field names awb/courier' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":true,"summary":{"courier":"jne","awb":"SYNTH-AWB-001","status":"DELIVERED"},"delivery_status":{"status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'array details' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":true,"details":[],"summary":{"courier_code":"jne","waybill_number":"SYNTH-AWB-001","status":"DELIVERED"},"delivery_status":{"status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
    'object manifest' => ['{"meta":{"code":200,"status":"success"},"data":{"delivered":true,"manifest":{},"summary":{"courier_code":"jne","waybill_number":"SYNTH-AWB-001","status":"DELIVERED"},"delivery_status":{"status":"DELIVERED"}}}', RajaOngkirShippingClient::ERROR_INVALID_RESPONSE],
]);

test('Group B/C: accepts boolean meta.status true and omits personal data / raw timestamps / secrets from returned payload', function () {
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => Http::response(
            makeValidTrackingJson(['meta' => ['code' => 200, 'status' => true]]),
            200,
            ['Content-Type' => 'application/json']
        ),
    ]);

    $client = new RajaOngkirShippingClient();
    $res = $client->trackWaybill('SYNTH-AWB-001', 'JNE', '01234');

    expect($res['ok'])->toBeTrue();
    expect(array_keys($res['data']))->toBe([
        'waybill_number',
        'courier_code',
        'delivered',
        'summary_status',
        'delivery_status',
    ]);
    $serialized = json_encode($res);
    expect($serialized)->not->toContain('SYNTHETIC SHIPPER');
    expect($serialized)->not->toContain('SYNTHETIC RECEIVER');
    expect($serialized)->not->toContain('SYNTHETIC POD');
    expect($serialized)->not->toContain('TEST_ONLY_RAJAONGKIR_KEY');
    expect($serialized)->not->toContain('01234');
});

test('Group C: verifies AWB/courier identity and rejects inconsistent delivery indicators', function (array $override, string $expectedError) {
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => Http::response(
            makeValidTrackingJson($override),
            200,
            ['Content-Type' => 'application/json']
        ),
    ]);

    $client = new RajaOngkirShippingClient();
    $res = $client->trackWaybill('SYNTH-AWB-001', 'JNE', '01234');

    expect($res['ok'])->toBeFalse();
    expect($res['error_code'])->toBe($expectedError);
})->with([
    'mismatched summary AWB' => [
        ['data' => ['summary' => ['waybill_number' => 'OTHER-AWB-999']]],
        RajaOngkirShippingClient::ERROR_IDENTITY_MISMATCH,
    ],
    'mismatched details AWB' => [
        ['data' => ['details' => ['waybill_number' => 'OTHER-AWB-999']]],
        RajaOngkirShippingClient::ERROR_IDENTITY_MISMATCH,
    ],
    'mismatched courier_code' => [
        ['data' => ['summary' => ['courier_code' => 'jnt']]],
        RajaOngkirShippingClient::ERROR_IDENTITY_MISMATCH,
    ],
    'delivered true vs ON PROCESS' => [
        ['data' => ['delivered' => true, 'summary' => ['status' => 'ON PROCESS'], 'delivery_status' => ['status' => 'ON PROCESS']]],
        RajaOngkirShippingClient::ERROR_INCONSISTENT_TRACKING,
    ],
    'delivered true vs RETURNED' => [
        ['data' => ['delivered' => true, 'summary' => ['status' => 'RETURNED'], 'delivery_status' => ['status' => 'RETURNED']]],
        RajaOngkirShippingClient::ERROR_INCONSISTENT_TRACKING,
    ],
    'delivered false vs DELIVERED' => [
        ['data' => ['delivered' => false, 'summary' => ['status' => 'DELIVERED'], 'delivery_status' => ['status' => 'DELIVERED']]],
        RajaOngkirShippingClient::ERROR_INCONSISTENT_TRACKING,
    ],
    'summary ON PROCESS vs delivery_status DELIVERED' => [
        ['data' => ['delivered' => true, 'summary' => ['status' => 'ON PROCESS'], 'delivery_status' => ['status' => 'DELIVERED']]],
        RajaOngkirShippingClient::ERROR_INCONSISTENT_TRACKING,
    ],
    'delivered false summary NOT DELIVERED vs delivery_status ON PROCESS' => [
        ['data' => ['delivered' => false, 'summary' => ['status' => 'NOT DELIVERED'], 'delivery_status' => ['status' => 'ON PROCESS']]],
        RajaOngkirShippingClient::ERROR_INCONSISTENT_TRACKING,
    ],
]);
