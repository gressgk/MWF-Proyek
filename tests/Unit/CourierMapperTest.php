<?php

use App\Services\CourierMapper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.connections.mysql.database'))->toBe('wecare_testing');
    Http::preventStrayRequests();
});

// ============================================================
// Group A — Canonical values
// ============================================================

test('Group A: preserves exact canonical local display courier strings and maps exact cost codes', function (string $canonical, string $expectedCostCode) {
    $mapper = new CourierMapper();

    expect($mapper->supportedLocalCouriers())->toBe(['JNE', 'J&T Express', 'SiCepat']);
    expect($mapper->isRecognized($canonical))->toBeTrue();
    expect($mapper->normalizeLocalName($canonical))->toBe($canonical);
    expect($mapper->toCostCode($canonical))->toBe($expectedCostCode);
})->with([
    'JNE' => ['JNE', 'jne'],
    'J&T Express' => ['J&T Express', 'jnt'],
    'SiCepat' => ['SiCepat', 'sicepat'],
]);

// ============================================================
// Group B — Aliases and normalization
// ============================================================

test('Group B: normalizes explicit case and whitespace aliases deterministically to canonical local names', function (string $input, string $expectedCanonical, string $expectedCostCode) {
    $mapper = new CourierMapper();

    expect($mapper->isRecognized($input))->toBeTrue();
    expect($mapper->tryNormalizeLocalName($input))->toBe($expectedCanonical);
    expect($mapper->normalizeLocalName($input))->toBe($expectedCanonical);
    expect($mapper->toCostCode($input))->toBe($expectedCostCode);
    // Idempotent / stable canonical re-normalization
    expect($mapper->normalizeLocalName($mapper->normalizeLocalName($input)))->toBe($expectedCanonical);
})->with([
    'jne lowercase' => ['jne', 'JNE', 'jne'],
    'jne padded whitespace' => ['  JNE  ', 'JNE', 'jne'],
    'jne full name alias' => ['  Jalur   Nugraha Ekakurir ', 'JNE', 'jne'],
    'jnt lowercase code' => [' jnt ', 'J&T Express', 'jnt'],
    'jnt uppercase code' => ['JNT', 'J&T Express', 'jnt'],
    'j&t short alias' => ['j&t', 'J&T Express', 'jnt'],
    'j&t express internal spaces' => [' j&t   express ', 'J&T Express', 'jnt'],
    'sicepat lowercase' => ['sicepat', 'SiCepat', 'sicepat'],
    'sicepat uppercase padded' => [' SICEPAT ', 'SiCepat', 'sicepat'],
    'sicepat ekspres alias' => ['SiCepat   Ekspres', 'SiCepat', 'sicepat'],
    'sicepat express alias' => ['sicepat express', 'SiCepat', 'sicepat'],
]);

// ============================================================
// Group C — Unsupported values
// ============================================================

test('Group C: rejects empty, unknown, and similar unsupported courier names fail-closed without silent default', function (string $invalidInput) {
    $mapper = new CourierMapper();

    expect($mapper->isRecognized($invalidInput))->toBeFalse();
    expect($mapper->tryNormalizeLocalName($invalidInput))->toBeNull();
    expect($mapper->supportsCost($invalidInput))->toBeFalse();
    expect($mapper->supportsTracking($invalidInput))->toBeFalse();
    expect($mapper->toTrackingCode($invalidInput))->toBeNull();
    expect($mapper->recognizedProviderTrackingCode($invalidInput))->toBeNull();
    expect($mapper->requiresRecipientPhoneLast5($invalidInput))->toBeFalse();
    expect($mapper->describeCapabilities($invalidInput))->toBeNull();

    expect(fn () => $mapper->normalizeLocalName($invalidInput))->toThrow(InvalidArgumentException::class);
    expect(fn () => $mapper->toCostCode($invalidInput))->toThrow(InvalidArgumentException::class);
})->with([
    'empty string' => [''],
    'whitespace only' => ["   \t\n  "],
    'unknown courier' => ['POS Indonesia'],
    'unsupported tiki' => ['TIKI'],
    'similar jne typo' => ['JNE Express'],
    'similar jnt typo' => ['J and T'],
    'similar sicepat typo' => ['SiCepat Cargo'],
    'substring injection' => ['jne:jnt'],
]);

// ============================================================
// Group D — Capability separation
// ============================================================

test('Group D: separates cost capability, tracking capability, dispatch code, phone requirement, and account entitlement', function () {
    $mapper = new CourierMapper();

    // JNE: cost yes, tracking yes, extra phone requirement yes
    expect($mapper->supportsCost('JNE'))->toBeTrue();
    expect($mapper->supportsTracking('JNE'))->toBeTrue();
    expect($mapper->toTrackingCode('JNE'))->toBe('jne');
    expect($mapper->recognizedProviderTrackingCode('JNE'))->toBe('jne');
    expect($mapper->requiresRecipientPhoneLast5('JNE'))->toBeTrue();

    // J&T Express: cost yes, tracking yes, extra phone requirement no
    expect($mapper->supportsCost('J&T Express'))->toBeTrue();
    expect($mapper->supportsTracking('J&T Express'))->toBeTrue();
    expect($mapper->toTrackingCode('J&T Express'))->toBe('jnt');
    expect($mapper->recognizedProviderTrackingCode('J&T Express'))->toBe('jnt');
    expect($mapper->requiresRecipientPhoneLast5('J&T Express'))->toBeFalse();

    // SiCepat: cost yes, automatic tracking temporarily disabled, dispatch code null despite recognized provider code
    expect($mapper->supportsCost('SiCepat'))->toBeTrue();
    expect($mapper->toCostCode('SiCepat'))->toBe('sicepat');
    expect($mapper->supportsTracking('SiCepat'))->toBeFalse();
    expect($mapper->toTrackingCode('SiCepat'))->toBeNull();
    expect($mapper->recognizedProviderTrackingCode('SiCepat'))->toBe('sicepat');
    expect($mapper->requiresRecipientPhoneLast5('SiCepat'))->toBeFalse();

    // Recognized capability metadata never claims runtime account entitlement is verified
    $sicepatSummary = $mapper->describeCapabilities('sicepat');
    expect($sicepatSummary)->toBe([
        'canonical_name' => 'SiCepat',
        'cost_code' => 'sicepat',
        'tracking_code' => null,
        'recognized_provider_tracking_code' => 'sicepat',
        'supports_cost' => true,
        'supports_tracking' => false,
        'requires_recipient_phone_last5' => false,
        'tracking_restriction_reason' => 'temporarily_disabled_provider_3pl_unavailable',
        'account_entitlement_verified' => false,
    ]);

    expect($mapper->describeCapabilities('JNE')['account_entitlement_verified'])->toBeFalse();
    expect($mapper->describeCapabilities('jnt')['account_entitlement_verified'])->toBeFalse();
});

// ============================================================
// Group E — Side-effect isolation
// ============================================================

test('Group E: performs zero HTTP requests, zero DB queries, and zero config or display mutations', function () {
    $queryCount = 0;
    DB::listen(function () use (&$queryCount) {
        $queryCount++;
    });

    $beforeRajaOngkirConfig = config('services.rajaongkir');
    $mapper = new CourierMapper();

    $storedDisplayValues = ['JNE', 'J&T Express', 'SiCepat'];
    foreach ($storedDisplayValues as $value) {
        $mapper->normalizeLocalName($value);
        $mapper->toCostCode($value);
        $mapper->toTrackingCode($value);
        $mapper->supportsCost($value);
        $mapper->supportsTracking($value);
        $mapper->requiresRecipientPhoneLast5($value);
        $mapper->describeCapabilities($value);
    }

    Http::assertNothingSent();
    expect($queryCount)->toBe(0);
    expect(config('services.rajaongkir'))->toBe($beforeRajaOngkirConfig);
    expect($storedDisplayValues)->toBe(['JNE', 'J&T Express', 'SiCepat']);
});
