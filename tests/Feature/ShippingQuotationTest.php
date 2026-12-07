<?php

use App\Models\Campaign;
use App\Models\Category;
use App\Models\User;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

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
        'services.rajaongkir.budget.store' => 'array',
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
        'services.rajaongkir.throttle.location_per_minute' => 20,
        'services.rajaongkir.throttle.quote_per_minute' => 6,
    ]);
    Cache::store('array')->flush();
});

afterEach(function () {
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.cache.store' => null,
        'services.rajaongkir.budget.store' => null,
    ]);
});

function createGoodsCampaignForQuotation(array $overrides = []): Campaign
{
    $penerima = $overrides['user_id'] ?? User::factory()->penerima()->create([
        'status_verifikasi' => 'approved',
    ])->id;

    $cat = Category::create([
        'nama' => 'Kategori Test ' . Str::random(6),
        'slug' => 'kat-test-' . Str::random(8),
        'icon' => 'bi-box',
    ]);

    return Campaign::create(array_merge([
        'user_id' => $penerima,
        'category_id' => $cat->id,
        'judul' => 'Campaign Donasi Barang Test',
        'slug' => 'campaign-barang-test-' . Str::random(8),
        'deskripsi' => 'Deskripsi test campaign barang.',
        'tipe_bantuan' => 'barang',
        'target_barang' => 100,
        'satuan_barang' => 'paket',
        'shipping_destination_id' => 68423,
        'shipping_destination_label' => 'BANDUNG WETAN, BANDUNG, JAWA BARAT, 40115',
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(15)->toDateString(),
        'status' => 'aktif',
    ], $overrides));
}

test('Group B: wecare_testing schema has exact 6 nullable shipping columns and preserves donations/users/unique shipment constraint', function () {
    expect(Schema::hasColumns('campaigns', ['shipping_destination_id', 'shipping_destination_label']))->toBeTrue();
    expect(Schema::hasColumns('shipments', ['origin_destination_id', 'destination_id', 'berat_gram', 'layanan_kurir']))->toBeTrue();

    expect(Schema::hasColumn('donations', 'berat_gram'))->toBeFalse();
    expect(Schema::hasColumn('users', 'shipping_destination_id'))->toBeFalse();
    expect(Schema::hasColumn('shipments', 'tracking_history'))->toBeFalse();
    expect(Schema::hasColumn('shipments', 'recipient_phone_last5_encrypted'))->toBeFalse();

    $indexes = collect(DB::select('SHOW INDEXES FROM shipments'));
    $uniqueDonationIdx = $indexes->first(fn ($idx) => $idx->Column_name === 'donation_id' && (int) $idx->Non_unique === 0);
    expect($uniqueDonationIdx)->not->toBeNull();
});

test('Group D: enforces authentication, roles, campaign eligibility, ownership, and CSRF on shipping endpoints with zero provider dispatch', function () {
    Http::fake();

    $donatur = User::factory()->donatur()->create();
    $approvedMitra = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $otherMitra = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $pendingMitra = User::factory()->penerima()->create(['status_verifikasi' => 'pending']);

    $activeGoods = createGoodsCampaignForQuotation(['user_id' => $approvedMitra->id]);
    $inactiveGoods = createGoodsCampaignForQuotation(['user_id' => $approvedMitra->id, 'status' => 'selesai']);
    $moneyOnly = createGoodsCampaignForQuotation([
        'user_id' => $approvedMitra->id,
        'tipe_bantuan' => 'uang',
        'target_nominal' => 1000000,
        'target_barang' => null,
        'satuan_barang' => null,
        'shipping_destination_id' => null,
        'shipping_destination_label' => null,
    ]);
    $softDeleted = createGoodsCampaignForQuotation(['user_id' => $approvedMitra->id]);
    $softDeleted->delete();

    // Guest redirected
    $this->get(route('donatur.donasi.barang.shipping.locations', $activeGoods->slug))->assertRedirect(route('login'));
    $this->get(route('mitra.campaign.shipping.locations'))->assertRedirect(route('login'));

    // Wrong role rejected
    $this->actingAs($approvedMitra)->getJson(route('donatur.donasi.barang.shipping.locations', $activeGoods->slug))->assertStatus(403);
    $this->actingAs($donatur)->getJson(route('mitra.campaign.shipping.locations'))->assertStatus(403);

    // Unapproved recipient rejected for creation lookup
    $this->actingAs($pendingMitra)->getJson(route('mitra.campaign.shipping.locations') . '?q=bandung')->assertStatus(403);

    // Unrelated recipient rejected for edit lookup
    $this->actingAs($otherMitra)->getJson(route('mitra.campaign.edit.shipping.locations', $activeGoods->id) . '?q=bandung')->assertStatus(403);

    // Ineligible campaigns return 404 for donor lookup & quote
    $this->actingAs($donatur)->getJson(route('donatur.donasi.barang.shipping.locations', $inactiveGoods->slug) . '?q=jakarta')->assertStatus(404);
    $this->actingAs($donatur)->getJson(route('donatur.donasi.barang.shipping.locations', $moneyOnly->slug) . '?q=jakarta')->assertStatus(404);
    $this->actingAs($donatur)->getJson(route('donatur.donasi.barang.shipping.locations', $softDeleted->slug) . '?q=jakarta')->assertStatus(404);

    // Explicit CSRF middleware enforcement test on POST quotation endpoint (forcing runningUnitTests() = false)
    $csrfMiddleware = new class(app(), app(Encrypter::class)) extends ValidateCsrfToken {
        protected function runningUnitTests()
        {
            return false;
        }
    };
    app()->instance(ValidateCsrfToken::class, $csrfMiddleware);
    app()->instance(PreventRequestForgery::class, $csrfMiddleware);

    $this->actingAs($donatur)
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $activeGoods->slug), [
            'origin_selection_token' => str_repeat('a', 64),
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])
        ->assertStatus(419);

    Http::assertNothingSent();
});

test('Group A (B-02): rejects non-integer raw JSON/form inputs on shipping endpoints before provider dispatch', function (mixed $rawWeight, bool $isJson) {
    Http::fake();
    $donatur = User::factory()->donatur()->create();
    $campaign = createGoodsCampaignForQuotation();

    $endpoint = route('donatur.donasi.barang.shipping.quotes', $campaign->slug);
    $payload = [
        'origin_selection_token' => str_repeat('a', 64),
        'weight_grams' => $rawWeight,
        'courier' => 'JNE',
    ];

    $response = $isJson
        ? $this->actingAs($donatur)->postJson($endpoint, $payload)
        : $this->actingAs($donatur)->post($endpoint, $payload);

    $response->assertStatus(422)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('error_code', 'invalid_input');

    Http::assertNothingSent();
})->with([
    'JSON boolean true' => [true, true],
    'JSON boolean false' => [false, true],
    'JSON float 1.9' => [1.9, true],
    'JSON float 1.5' => [1.5, true],
    'JSON fractional string' => ['1.9', true],
    'JSON scientific notation' => ['1e3', true],
    'JSON overflow' => [500001, true],
    'JSON array' => [[1000], true],
    'Form fractional string' => ['1.9', false],
    'JSON padded whitespace' => [' 1000 ', true],
    'Form scientific string' => ['1e3', false],
]);

test('B-02 residual: rejects literal raw JSON weight_grams 1.0, scientific literal 1e3, malformed/array JSON, and query/body conflicts before provider dispatch', function (string $rawBody, string $querySuffix) {
    Http::fake();
    $donatur = User::factory()->donatur()->create();
    $campaign = createGoodsCampaignForQuotation();

    $endpoint = route('donatur.donasi.barang.shipping.quotes', $campaign->slug) . $querySuffix;

    if (str_contains($rawBody, '"weight_grams": 1.0')) {
        $decoded = json_decode($rawBody, false);
        expect(is_float($decoded->weight_grams))->toBeTrue();
    }

    $response = $this->actingAs($donatur)->call(
        'POST',
        $endpoint,
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ],
        $rawBody
    );

    $response->assertStatus(422)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('error_code', 'invalid_input');

    Http::assertNothingSent();
})->with([
    'literal JSON 1.0' => [
        '{"origin_selection_token":"' . str_repeat('a', 64) . '","weight_grams": 1.0,"courier":"JNE"}',
        '',
    ],
    'literal JSON 1e3' => [
        '{"origin_selection_token":"' . str_repeat('a', 64) . '","weight_grams": 1e3,"courier":"JNE"}',
        '',
    ],
    'non-object JSON array root' => [
        '[1000]',
        '',
    ],
    'malformed JSON body with query fallback attempt' => [
        '{malformed json',
        '?weight_grams=1000&courier=JNE',
    ],
    'valid JSON conflicting with query weight_grams' => [
        '{"origin_selection_token":"' . str_repeat('a', 64) . '","weight_grams": 1000,"courier":"JNE"}',
        '?weight_grams=2000',
    ],
]);

test('B-02 residual: applies middleware TrimStrings normalization on ordinary GET query params while rejecting non-canonical syntax and raw JSON whitespace', function () {
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
    ]);

    $donatur = User::factory()->donatur()->create();
    $campaign = createGoodsCampaignForQuotation();

    // Ordinary query string padded with spaces is trimmed by Laravel TrimStrings middleware and accepted as canonical 10
    $this->actingAs($donatur)
        ->getJson(route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?q=jakarta&limit=%2010%20&offset=%200%20')
        ->assertStatus(200)
        ->assertJsonPath('ok', true);

    Http::assertSentCount(1);

    // Non-canonical query strings after trimming are still rejected before provider dispatch
    foreach (['limit=010', 'limit=1%200', 'offset=%2B0', 'limit=1.0'] as $badParam) {
        $this->actingAs($donatur)
            ->getJson(route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?q=jakarta&' . $badParam)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'invalid_input');
    }

    Http::assertSentCount(1);
});

test('Group A (B-02): rejects invalid raw limit/offset on location search before provider dispatch', function (array $query) {
    Http::fake();
    $donatur = User::factory()->donatur()->create();
    $campaign = createGoodsCampaignForQuotation();

    $this->actingAs($donatur)
        ->getJson(route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?' . http_build_query($query))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'invalid_input');

    Http::assertNothingSent();
})->with([
    'fractional limit' => [['q' => 'jakarta', 'limit' => '1.9']],
    'scientific offset' => [['q' => 'jakarta', 'offset' => '1e2']],
    'zero limit' => [['q' => 'jakarta', 'limit' => '0']],
    'overflow limit' => [['q' => 'jakarta', 'limit' => '51']],
]);

test('Group G: quotation endpoint returns normalized quotes for all 3 couriers, ignores destination overrides, and distinguishes failures without hardcoded fallback', function () {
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
        'https://rajaongkir.komerce.id/api/v1/calculate/domestic-cost' => Http::sequence()
            ->push([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    ['name' => 'JNE', 'code' => 'jne', 'service' => 'REG', 'description' => 'Reguler', 'cost' => 18000, 'etd' => '2-3'],
                    ['name' => 'JNE', 'code' => 'jne', 'service' => 'YES', 'description' => 'Yakin Esok Sampai', 'cost' => 32000, 'etd' => '1-1'],
                ],
            ], 200)
            ->push([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    ['name' => 'J&T Express', 'code' => 'jnt', 'service' => 'EZ', 'description' => 'Reguler', 'cost' => 19000, 'etd' => '2-3'],
                ],
            ], 200)
            ->push([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    ['name' => 'SiCepat', 'code' => 'sicepat', 'service' => 'SIUNT', 'description' => 'SiUntung', 'cost' => 17000, 'etd' => '2-3'],
                ],
            ], 200)
            ->push(['meta' => ['code' => 200, 'status' => 'success'], 'data' => []], 200)
            ->push(['meta' => ['code' => 429, 'status' => 'error']], 429),
    ]);

    $donatur = User::factory()->donatur()->create();
    $campaign = createGoodsCampaignForQuotation(['shipping_destination_id' => 68423]);

    // 1. Lookup origin location
    $locResp = $this->actingAs($donatur)
        ->getJson(route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?q=kemayoran&limit=10');
    $locResp->assertStatus(200)->assertJsonPath('ok', true);
    $originToken = $locResp->json('items.0.selection_token');

    // 2. Quote JNE (with client-submitted destination override that MUST be ignored)
    $jneResp = $this->actingAs($donatur)
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $campaign->slug), [
            'origin_selection_token' => $originToken,
            'destination_id' => 999999,
            'shipping_destination_id' => 999999,
            'weight_grams' => '1000',
            'courier' => 'JNE',
        ]);
    $jneResp->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonCount(2, 'quotes')
        ->assertJsonPath('quotes.0.cost_idr', 18000)
        ->assertJsonPath('quotes.1.cost_idr', 32000);

    // 3. Quote J&T Express & SiCepat
    $this->actingAs($donatur)
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $campaign->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'J&T Express',
        ])->assertStatus(200)->assertJsonPath('quotes.0.courier_code', 'jnt');

    $this->actingAs($donatur)
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $campaign->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'SiCepat',
        ])->assertStatus(200)->assertJsonPath('quotes.0.courier_code', 'sicepat');

    // 4. Empty services result
    $this->actingAs($donatur)
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $campaign->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])
        ->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonCount(0, 'quotes');

    // 5. Rate limited (429) without hardcoded estimate
    $rateResp = $this->actingAs($donatur)
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $campaign->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ]);
    $rateResp->assertStatus(429)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('error_code', 'rate_limited')
        ->assertJsonCount(0, 'quotes');

    // Verify all cost calls actually sent server campaign destination_id 68423, never 999999
    Http::assertSent(function (\Illuminate\Http\Client\Request $req) {
        return !str_contains($req->url(), 'calculate/domestic-cost')
            || ($req->data()['destination'] ?? null) === 68423;
    });

    // 6. Missing campaign destination rejected before HTTP dispatch
    $noDestCampaign = createGoodsCampaignForQuotation([
        'shipping_destination_id' => null,
        'shipping_destination_label' => null,
    ]);
    $noDestLoc = $this->actingAs($donatur)
        ->getJson(route('donatur.donasi.barang.shipping.locations', $noDestCampaign->slug) . '?q=kemayoran');
    $noDestToken = $noDestLoc->json('items.0.selection_token');

    $this->actingAs($donatur)
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $noDestCampaign->slug), [
            'origin_selection_token' => $noDestToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'campaign_destination_missing');
});

test('Group F: enforces route throttling on authenticated shipping endpoints', function () {
    config([
        'services.rajaongkir.throttle.location_per_minute' => 2,
        'services.rajaongkir.throttle.quote_per_minute' => 2,
    ]);

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [],
        ], 200),
    ]);

    $donatur = User::factory()->donatur()->create();
    $campaign = createGoodsCampaignForQuotation();
    $url = route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?q=jakarta';

    $this->actingAs($donatur)->getJson($url)->assertStatus(200);
    $this->actingAs($donatur)->getJson($url)->assertStatus(200);
    $this->actingAs($donatur)->getJson($url)->assertStatus(429);
});
