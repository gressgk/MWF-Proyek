<?php

use App\Events\DonationPaymentVerified;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.connections.mysql.database'))->toBe('wecare_testing');
    Http::preventStrayRequests();
    Log::spy();
    Storage::fake('public');

    config([
        'services.rajaongkir.enabled' => true,
        'services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY',
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.cache.store' => 'array',
        'services.rajaongkir.budget.store' => 'array',
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
    ]);
    Cache::store('array')->flush();
});

afterEach(function () {
    \App\Models\Shipment::encryptUsing(null);
    Carbon::setTestNow();
    Storage::swap(new \Illuminate\Filesystem\FilesystemManager(app()));
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.tracking.enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.cache.store' => null,
        'services.rajaongkir.budget.store' => null,
    ]);
});

function createGoodsFixture(): array
{
    $penerima = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $donatur = User::factory()->donatur()->create();
    $otherDonatur = User::factory()->donatur()->create();

    $cat = Category::create([
        'nama' => 'Bantuan Barang ' . Str::random(5),
        'slug' => 'bantuan-barang-' . Str::random(6),
        'icon' => 'bi-box',
    ]);

    $nonFood = ItemCategory::create([
        'nama' => 'Pakaian ' . Str::random(4),
        'slug' => 'pakaian-' . Str::random(6),
    ]);

    $food = ItemCategory::firstOrCreate(
        ['slug' => 'makanan'],
        ['nama' => 'Makanan']
    );

    $campaign = Campaign::create([
        'user_id' => $penerima->id,
        'category_id' => $cat->id,
        'judul' => 'Campaign Selimut Hangat',
        'slug' => 'campaign-selimut-' . Str::random(8),
        'deskripsi' => 'Campaign bantuan barang untuk pengujian.',
        'tipe_bantuan' => 'barang',
        'target_barang' => 100,
        'satuan_barang' => 'pcs',
        'terkumpul_nominal' => 145000,
        'terkumpul_barang' => 0,
        'shipping_destination_id' => 68423,
        'shipping_destination_label' => 'BANDUNG WETAN, BANDUNG',
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(20)->toDateString(),
        'status' => 'aktif',
    ]);

    return compact('penerima', 'donatur', 'otherDonatur', 'cat', 'nonFood', 'food', 'campaign');
}

function fakeValidQuoteFlow(int $costIdr = 24000, string $courierCode = 'jne', string $service = 'REG'): void
{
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
                'name' => strtoupper($courierCode),
                'code' => $courierCode,
                'service' => $service,
                'description' => 'Layanan Test',
                'cost' => $costIdr,
                'etd' => '2-3',
            ]],
        ], 200),
    ]);
}

function makeFakePhoto(): UploadedFile
{
    return UploadedFile::fake()->image('selimut.jpg', 200, 200);
}

test('Group I: quoted self-shipped donation persists server-authoritative estimate, ignores tampered cost, and preserves SiCepat/anonim/quantity separation', function () {
    fakeValidQuoteFlow(24000, 'sicepat', 'SIUNT');
    $fx = createGoodsFixture();

    $originToken = $this->actingAs($fx['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $fx['campaign']->slug) . '?q=kemayoran')
        ->json('items.0.selection_token');

    $quoteResp = $this->actingAs($fx['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $fx['campaign']->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1500,
            'courier' => 'SiCepat',
        ]);
    $quoteToken = $quoteResp->json('quotes.0.quote_token');

    // Submit donation with client-tampered estimasi_ongkir & cost_idr that MUST be ignored
    $resp = $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Selimut Tebal',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 5,
        'foto_barang' => makeFakePhoto(),
        'catatan' => 'Masih baru',
        'is_anonim' => '1',
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'SiCepat',
        'no_resi' => 'SC-RESI-001',
        'berat_gram' => '1500',
        'origin_selection_token' => $originToken,
        'shipping_quote_token' => $quoteToken,
        'layanan_kurir' => 'SIUNT',
        'estimasi_ongkir' => 1,
        'cost_idr' => 1,
    ]);

    $resp->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));

    $donation = Donation::where('campaign_id', $fx['campaign']->id)->latest('id')->firstOrFail();
    expect($donation->jenis)->toBe('barang');
    expect($donation->status)->toBe('menunggu_konfirmasi');
    expect((bool) $donation->is_anonim)->toBeTrue();
    expect((int) $donation->jumlah_barang)->toBe(5);
    expect($donation->metode_pengiriman)->toBe('dikirim_sendiri');

    $shipment = $donation->Shipment()->firstOrFail();
    expect($shipment->ekspedisi)->toBe('SiCepat');
    expect($shipment->no_resi)->toBe('SC-RESI-001');
    expect($shipment->origin_destination_id)->toBe(31555);
    expect($shipment->destination_id)->toBe(68423);
    expect($shipment->berat_gram)->toBe(1500);
    expect($shipment->layanan_kurir)->toBe('SIUNT');
    expect($shipment->estimasi_ongkir)->toBe('24000.00');
    expect($shipment->status)->toBe('dikirim');
    expect($shipment->last_tracked_at)->toBeNull();

    Storage::disk('public')->assertExists($donation->foto_barang);
});

test('Group I: manual self-shipping succeeds without quote when enabled, disabled, or destination missing; invalid/expired/tampered supplied token rejects submission', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 11:00:00', 'UTC'));
    fakeValidQuoteFlow(18000, 'jne', 'REG');
    $fx = createGoodsFixture();

    // 1. Manual without quote succeeds
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Buku Tulis',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 10,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'JNE-MANUAL-01',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));

    $manualDonation = Donation::where('nama_barang', 'Buku Tulis')->firstOrFail();
    $manualShipment = $manualDonation->Shipment()->firstOrFail();
    expect($manualShipment->estimasi_ongkir)->toBeNull();
    expect($manualShipment->layanan_kurir)->toBeNull();

    // 2. Disabled integration without quote succeeds
    config(['services.rajaongkir.enabled' => false]);
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Jaket Hangat',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 3,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'JNT-MANUAL-02',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));
    config(['services.rajaongkir.enabled' => true]);

    // 3. Food category still blocked
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Nasi Kotak',
        'item_category_id' => $fx['food']->id,
        'jumlah_barang' => 20,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'JNE-FOOD-01',
    ])->assertSessionHasErrors('item_category_id');

    // 4. Invalid / expired / cross-user supplied quote token MUST reject submission (never downgrade to no-quote)
    $originToken = $this->actingAs($fx['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $fx['campaign']->slug) . '?q=kemayoran')
        ->json('items.0.selection_token');
    $quoteToken = $this->actingAs($fx['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $fx['campaign']->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])->json('quotes.0.quote_token');

    $beforeCount = Donation::count();

    // Invalid token format
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Barang Invalid Token',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 2,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'JNE-BAD-01',
        'shipping_quote_token' => 'bad-token',
    ])->assertSessionHasErrors('shipping_quote_token');

    // Cross-user token
    $this->actingAs($fx['otherDonatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Barang Cross User',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 2,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'JNE-BAD-02',
        'shipping_quote_token' => $quoteToken,
    ])->assertSessionHasErrors('shipping_quote_token');

    // Expired token
    Carbon::setTestNow(Carbon::parse('2026-12-02 11:16:00', 'UTC'));
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Barang Expired Token',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 2,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'JNE-BAD-03',
        'shipping_quote_token' => $quoteToken,
    ])->assertSessionHasErrors('shipping_quote_token');

    expect(Donation::count())->toBe($beforeCount);
});

test('Group J: direct delivery succeeds without courier, AWB, or quote, creates zero Shipment, and ignores stale shipping fields', function () {
    Http::fake();
    $fx = createGoodsFixture();

    $beforeShipments = Shipment::count();

    $resp = $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Peralatan Sekolah',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 4,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'diantar_langsung',
        // Stale fields MUST NOT trigger shipment creation
        'ekspedisi' => 'JNE',
        'no_resi' => 'STALE-RESI',
        'berat_gram' => '1000',
        'shipping_quote_token' => 'stale-token',
    ]);

    $resp->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));

    $donation = Donation::where('nama_barang', 'Peralatan Sekolah')->firstOrFail();
    expect($donation->status)->toBe('menunggu_konfirmasi');
    expect($donation->metode_pengiriman)->toBe('diantar_langsung');
    expect($donation->Shipment()->count())->toBe(0);
    expect(Shipment::count())->toBe($beforeShipments);
    expect((int) $fx['campaign']->fresh()->terkumpul_barang)->toBe(0);
    Http::assertNothingSent();
});

test('Group K: photo storage false return and exception create zero DB records', function () {
    $fx = createGoodsFixture();
    $beforeDonations = Donation::count();
    $beforeShipments = Shipment::count();

    // 1. Storage returns false
    $falseDisk = Mockery::mock(FilesystemAdapter::class);
    $falseDisk->shouldReceive('putFileAs')->once()->andReturn(false);
    Storage::shouldReceive('disk')->with('public')->once()->andReturn($falseDisk);

    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Foto Gagal False',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'RESI-FALSE',
    ])->assertSessionHasErrors('foto_barang');

    expect(Donation::count())->toBe($beforeDonations);
    expect(Shipment::count())->toBe($beforeShipments);

    // 2. Storage throws exception
    $throwDisk = Mockery::mock(FilesystemAdapter::class);
    $throwDisk->shouldReceive('putFileAs')->once()->andThrow(new RuntimeException('Disk write failed'));
    Storage::shouldReceive('disk')->with('public')->once()->andReturn($throwDisk);

    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Foto Gagal Throw',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'RESI-THROW',
    ])->assertSessionHasErrors('foto_barang');

    expect(Donation::count())->toBe($beforeDonations);
    expect(Shipment::count())->toBe($beforeShipments);
});

test('Group K: transaction failure rolls back Donation and Shipment atomically, deletes uploaded photo, and does not mask error if cleanup fails', function () {
    $fx = createGoodsFixture();
    $beforeDonations = Donation::count();
    $beforeShipments = Shipment::count();

    // Force Shipment::creating to fail after Donation is created inside DB::transaction
    Shipment::creating(function () {
        throw new RuntimeException('Simulated shipment insert failure');
    });

    try {
        expect(fn () => $this->withoutExceptionHandling()->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
            'nama_barang' => 'Barang Rollback Atomik',
            'item_category_id' => $fx['nonFood']->id,
            'jumlah_barang' => 2,
            'foto_barang' => makeFakePhoto(),
            'metode_pengiriman' => 'dikirim_sendiri',
            'ekspedisi' => 'JNE',
            'no_resi' => 'RESI-ROLLBACK',
        ]))->toThrow(RuntimeException::class, 'Simulated shipment insert failure');

        expect(Donation::count())->toBe($beforeDonations);
        expect(Shipment::count())->toBe($beforeShipments);
        expect(Storage::disk('public')->allFiles('donations/items'))->toBe([]);
    } finally {
        Shipment::flushEventListeners();
    }

    // Verify cleanup failure does not replace the original persistence exception
    $failCleanupDisk = Mockery::mock(FilesystemAdapter::class);
    $failCleanupDisk->shouldReceive('putFileAs')->once()->andReturn('donations/items/mock-cleanup.jpg');
    $failCleanupDisk->shouldReceive('delete')->once()->andThrow(new RuntimeException('Cleanup delete error'));
    Storage::shouldReceive('disk')->with('public')->andReturn($failCleanupDisk);

    Shipment::creating(function () {
        throw new RuntimeException('Original shipment DB failure');
    });

    try {
        expect(fn () => $this->withoutExceptionHandling()->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
            'nama_barang' => 'Barang Cleanup Failure',
            'item_category_id' => $fx['nonFood']->id,
            'jumlah_barang' => 2,
            'foto_barang' => makeFakePhoto(),
            'metode_pengiriman' => 'dikirim_sendiri',
            'ekspedisi' => 'JNE',
            'no_resi' => 'RESI-CLEANUP',
        ]))->toThrow(RuntimeException::class, 'Original shipment DB failure');
    } finally {
        Shipment::flushEventListeners();
    }
});

test('Group K: rejects submission if campaign destination changes between quotation and persistence', function () {
    fakeValidQuoteFlow(18000, 'jne', 'REG');
    $fx = createGoodsFixture();

    $originToken = $this->actingAs($fx['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $fx['campaign']->slug) . '?q=kemayoran')
        ->json('items.0.selection_token');

    $quoteToken = $this->actingAs($fx['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $fx['campaign']->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])->json('quotes.0.quote_token');

    // Campaign destination changes before submit
    $fx['campaign']->update([
        'shipping_destination_id' => 77001,
        'shipping_destination_label' => 'SURABAYA',
    ]);

    $beforeCount = Donation::count();
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Barang Tujuan Berubah',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 2,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'RESI-CHANGED',
        'shipping_quote_token' => $quoteToken,
    ])->assertSessionHasErrors('shipping_quote_token');

    expect(Donation::count())->toBe($beforeCount);
});

test('Group L: shipping quotation and physical donation isolate financial donations, subscriptions, campaign totals, Midtrans, and notifications', function () {
    fakeValidQuoteFlow(21000, 'jnt', 'EZ');
    $fx = createGoodsFixture();

    $moneyDonation = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'uang',
        'nominal' => 145000,
        'status' => 'terverifikasi',
    ]);

    Event::fake([DonationPaymentVerified::class]);
    Notification::fake();

    $observedQueries = [];
    DB::listen(function ($query) use (&$observedQueries) {
        $observedQueries[] = $query->sql;
    });

    $originToken = $this->actingAs($fx['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $fx['campaign']->slug) . '?q=kemayoran')
        ->json('items.0.selection_token');
    $quoteToken = $this->actingAs($fx['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $fx['campaign']->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'J&T Express',
        ])->json('quotes.0.quote_token');

    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Selimut Isolasi',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 2,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'JNT-ISOLATE-01',
        'berat_gram' => '1000',
        'origin_selection_token' => $originToken,
        'shipping_quote_token' => $quoteToken,
        'layanan_kurir' => 'EZ',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));

    // Positive control: DB::listen observed our synthetic goods donation & shipment inserts
    $hasDonationInsert = collect($observedQueries)->contains(fn ($sql) => str_contains(strtolower($sql), 'insert into `donations`'));
    $hasShipmentInsert = collect($observedQueries)->contains(fn ($sql) => str_contains(strtolower($sql), 'insert into `shipments`'));
    expect($hasDonationInsert)->toBeTrue();
    expect($hasShipmentInsert)->toBeTrue();

    // No updates to subscriptions or existing money donations or campaign contributions
    $touchesSubscriptions = collect($observedQueries)->contains(fn ($sql) => preg_match('/\b(insert|update|delete)\b.*\bsubscriptions\b/i', $sql) === 1);
    $updatesCampaigns = collect($observedQueries)->contains(fn ($sql) => preg_match('/\bupdate\b.*\bcampaigns\b/i', $sql) === 1);
    expect($touchesSubscriptions)->toBeFalse();
    expect($updatesCampaigns)->toBeFalse();

    $fx['campaign']->refresh();
    expect($fx['campaign']->terkumpul_nominal)->toBe('145000.00');
    expect((int) $fx['campaign']->terkumpul_barang)->toBe(0);
    expect($moneyDonation->fresh()->status)->toBe('terverifikasi');
    expect(Subscription::count())->toBe(0);

    Event::assertNotDispatched(DonationPaymentVerified::class);
    Notification::assertNothingSent();
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'midtrans'));
});

test('C-03 persistence: rejects quoted submissions with missing, mismatched, expired, cross-scope, conflicting raw origin, same-ID label change, or malformed cached records without creating DB rows', function (string $scenario) {
    Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
    fakeValidQuoteFlow(21500, 'jne', 'REG');
    $fx = createGoodsFixture();
    $otherCampaign = createGoodsFixture()['campaign'];

    $originToken = $this->actingAs($fx['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $fx['campaign']->slug) . '?q=kemayoran')
        ->json('items.0.selection_token');

    $otherCampaignOrigin = $this->actingAs($fx['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $otherCampaign->slug) . '?q=kemayoran')
        ->json('items.0.selection_token');

    $wrongPurposeOrigin = $this->actingAs($fx['penerima'])
        ->getJson(route('mitra.campaign.shipping.locations') . '?q=kemayoran')
        ->json('items.0.selection_token');

    $quoteToken = $this->actingAs($fx['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $fx['campaign']->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1500,
            'courier' => 'JNE',
        ])->json('quotes.0.quote_token');

    Http::assertSentCount(2); // 1 location lookup (next 2 served from cache) + 1 quote lookup; submission below must make 0 HTTP calls

    $payload = [
        'nama_barang' => 'Selimut C-03 ' . $scenario,
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 2,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'RESI-C03-' . Str::random(5),
        'berat_gram' => '1500',
        'origin_selection_token' => $originToken,
        'shipping_quote_token' => $quoteToken,
        'layanan_kurir' => 'REG',
    ];

    $actingUser = $fx['donatur'];

    switch ($scenario) {
        case 'missing_origin_token':
            unset($payload['origin_selection_token']);
            break;
        case 'invalid_origin_token':
            $payload['origin_selection_token'] = 'invalid-origin-token';
            break;
        case 'expired_origin_token':
            $selKey = \App\Services\ShippingQuoteService::SELECTION_TOKEN_PREFIX . hash('sha256', $originToken);
            $rec = Cache::store('array')->get($selKey);
            $rec['expires_at'] = now('UTC')->timestamp - 1;
            Cache::store('array')->put($selKey, $rec, 900);
            break;
        case 'other_donor_origin_token':
            $originOtherDonor = $this->actingAs($fx['otherDonatur'])
                ->getJson(route('donatur.donasi.barang.shipping.locations', $fx['campaign']->slug) . '?q=kemayoran')
                ->json('items.0.selection_token');
            $payload['origin_selection_token'] = $originOtherDonor;
            break;
        case 'other_campaign_origin_token':
            $payload['origin_selection_token'] = $otherCampaignOrigin;
            break;
        case 'wrong_purpose_origin_token':
            $payload['origin_selection_token'] = $wrongPurposeOrigin;
            break;
        case 'contradictory_raw_origin_id':
            $payload['origin_destination_id'] = 99999;
            break;
        case 'raw_origin_id_without_token':
            unset($payload['origin_selection_token']);
            $payload['origin_destination_id'] = 31555;
            break;
        case 'missing_weight':
            unset($payload['berat_gram']);
            break;
        case 'changed_weight':
            $payload['berat_gram'] = '2500';
            break;
        case 'missing_service':
            unset($payload['layanan_kurir']);
            break;
        case 'changed_service':
            $payload['layanan_kurir'] = 'YES';
            break;
        case 'changed_courier':
            $payload['ekspedisi'] = 'SiCepat';
            break;
        case 'changed_destination_id':
            $fx['campaign']->update(['shipping_destination_id' => 77001, 'shipping_destination_label' => 'SURABAYA']);
            break;
        case 'same_destination_id_changed_label':
            $fx['campaign']->update(['shipping_destination_id' => 68423, 'shipping_destination_label' => 'COBLONG, BANDUNG']);
            break;
        case 'malformed_cached_location':
            $selKey = \App\Services\ShippingQuoteService::SELECTION_TOKEN_PREFIX . hash('sha256', $originToken);
            $rec = Cache::store('array')->get($selKey);
            $rec['destination_id'] = 0;
            Cache::store('array')->put($selKey, $rec, 900);
            break;
        case 'malformed_cached_quote':
            $qKey = \App\Services\ShippingQuoteService::QUOTE_TOKEN_PREFIX . hash('sha256', $quoteToken);
            $qRec = Cache::store('array')->get($qKey);
            $qRec['courier_code'] = 'sicepat';
            Cache::store('array')->put($qKey, $qRec, 900);
            break;
    }

    $beforeDonations = Donation::count();
    $beforeShipments = Shipment::count();

    $resp = $this->actingAs($actingUser)->post(route('donatur.donasi.barang', $fx['campaign']->slug), $payload);
    $resp->assertSessionHasErrors('shipping_quote_token');

    expect(Donation::count())->toBe($beforeDonations);
    expect(Shipment::count())->toBe($beforeShipments);
    expect(Storage::disk('public')->allFiles('donations/items'))->toBe([]);
    Http::assertSentCount(2); // zero provider calls during submission
})->with([
    'missing_origin_token',
    'invalid_origin_token',
    'expired_origin_token',
    'other_donor_origin_token',
    'other_campaign_origin_token',
    'wrong_purpose_origin_token',
    'contradictory_raw_origin_id',
    'raw_origin_id_without_token',
    'missing_weight',
    'changed_weight',
    'missing_service',
    'changed_service',
    'changed_courier',
    'changed_destination_id',
    'same_destination_id_changed_label',
    'malformed_cached_location',
    'malformed_cached_quote',
]);

test('C-03 between-validation-and-lock: rejects transaction, rolls back DB, deletes uploaded photo, and preserves campaign counts when campaign destination mutates AFTER initial quote validation and BEFORE lockForUpdate', function (array $mutation) {
    fakeValidQuoteFlow(23000, 'jne', 'REG');
    $fx = createGoodsFixture();

    $originToken = $this->actingAs($fx['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $fx['campaign']->slug) . '?q=kemayoran')
        ->json('items.0.selection_token');

    $quoteToken = $this->actingAs($fx['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $fx['campaign']->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])->json('quotes.0.quote_token');

    $realFakeDisk = Storage::disk('public');
    $mutatedAfterInitialValidation = false;

    $raceDisk = Mockery::mock(FilesystemAdapter::class);
    $raceDisk->shouldReceive('putFileAs')->once()->andReturnUsing(
        function (...$args) use ($realFakeDisk, $fx, $mutation, &$mutatedAfterInitialValidation) {
            $storedPath = $realFakeDisk->putFileAs(...$args);
            // Executed strictly AFTER initial validateQuoteToken() succeeded and BEFORE DB::transaction() -> lockForUpdate().
            DB::table('campaigns')->where('id', $fx['campaign']->id)->update($mutation);
            $mutatedAfterInitialValidation = true;

            return $storedPath;
        }
    );
    $raceDisk->shouldReceive('delete')->once()->andReturnUsing(function ($paths) use ($realFakeDisk) {
        return $realFakeDisk->delete($paths);
    });

    Storage::shouldReceive('disk')->with('public')->twice()->andReturn($raceDisk);

    $beforeDonations = Donation::count();
    $beforeShipments = Shipment::count();

    $resp = $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Barang Race Boundary',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 3,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'RESI-RACE-01',
        'berat_gram' => '1000',
        'origin_selection_token' => $originToken,
        'shipping_quote_token' => $quoteToken,
        'layanan_kurir' => 'REG',
    ]);

    expect($mutatedAfterInitialValidation)->toBeTrue();
    if (($mutation['status'] ?? 'aktif') !== 'aktif') {
        $resp->assertStatus(404);
    } else {
        $resp->assertSessionHasErrors('shipping_quote_token');
    }
    expect(Donation::count())->toBe($beforeDonations);
    expect(Shipment::count())->toBe($beforeShipments);
    expect((int) $fx['campaign']->fresh()->terkumpul_barang)->toBe(0);
    expect($realFakeDisk->allFiles('donations/items'))->toBe([]);
})->with([
    'destination_id_changed' => [['shipping_destination_id' => 77001, 'shipping_destination_label' => 'SURABAYA']],
    'same_id_label_changed' => [['shipping_destination_label' => 'SUKAJADI, BANDUNG']],
    'campaign_deactivated' => [['status' => 'selesai']],
]);

test('B-02 residual form POST: accepts trimmed form berat_gram via TrimStrings and rejects conflicting query parameter on POST', function () {
    $fx = createGoodsFixture();
    $beforeDonations = Donation::count();

    // Form POST with spaces trimmed by middleware -> accepted canonical 1200
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Jaket TrimStrings',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'JNE-TRIM-01',
        'berat_gram' => ' 1200 ',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));

    $saved = Donation::where('nama_barang', 'Jaket TrimStrings')->firstOrFail()->Shipment()->firstOrFail();
    expect($saved->berat_gram)->toBe(1200);

    // Conflicting query param (?berat_gram=1000) must NEVER overwrite POST body berat_gram
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug) . '?berat_gram=1000', [
        'nama_barang' => 'Jaket Conflict Query',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'JNE-CONFLICT-01',
        'berat_gram' => '1500',
    ])->assertSessionHasErrors('berat_gram');

    expect(Donation::count())->toBe($beforeDonations + 1);
});

test('Group F: JNE verification preserves leading zero encrypted at rest, hides from serialization, and supports both manual and quoted JNE', function () {
    config(['services.rajaongkir.tracking.enabled' => true]);
    fakeValidQuoteFlow(22000, 'jne', 'REG');
    $fx = createGoodsFixture();

    // 1. Manual JNE self-shipping with "01234"
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Selimut JNE Manual',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-JNE-MAN-01',
        'recipient_phone_last5' => '01234',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));

    $manualDonation = Donation::where('nama_barang', 'Selimut JNE Manual')->firstOrFail();
    $manualShipment = $manualDonation->Shipment()->firstOrFail();
    expect($manualShipment->recipient_phone_last5)->toBe('01234');

    $rawColumn = DB::table('shipments')->where('id', $manualShipment->id)->value('recipient_phone_last5');
    expect($rawColumn)->toBeString();
    expect($rawColumn)->not->toBe('01234');
    expect(strlen($rawColumn))->toBeGreaterThan(5);

    expect(array_key_exists('recipient_phone_last5', $manualShipment->toArray()))->toBeFalse();
    expect(array_key_exists('tracking_attempt_token', $manualShipment->toArray()))->toBeFalse();
    expect($manualShipment->toJson())->not->toContain('01234');

    // 2. Quoted JNE self-shipping with "00789"
    $originToken = $this->actingAs($fx['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $fx['campaign']->slug) . '?q=kemayoran')
        ->json('items.0.selection_token');

    $quoteToken = $this->actingAs($fx['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $fx['campaign']->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])->json('quotes.0.quote_token');

    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Selimut JNE Quoted',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 2,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-JNE-QUO-01',
        'berat_gram' => '1000',
        'origin_selection_token' => $originToken,
        'shipping_quote_token' => $quoteToken,
        'layanan_kurir' => 'REG',
        'recipient_phone_last5' => '00789',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));

    $quotedShipment = Donation::where('nama_barang', 'Selimut JNE Quoted')->firstOrFail()->Shipment()->firstOrFail();
    expect($quotedShipment->recipient_phone_last5)->toBe('00789');
    expect($quotedShipment->estimasi_ongkir)->toBe('22000.00');
});

test('Group F: JNE without phone remains valid, J&T/SiCepat ignore phone, direct delivery creates no shipment, and disabled tracking preserves manual flow', function () {
    config(['services.rajaongkir.tracking.enabled' => true]);
    $fx = createGoodsFixture();

    // 1. JNE without phone remains valid
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'JNE Tanpa HP',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-JNE-NOPHONE',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));
    expect(Donation::where('nama_barang', 'JNE Tanpa HP')->firstOrFail()->Shipment()->firstOrFail()->recipient_phone_last5)->toBeNull();

    // 2. J&T and SiCepat never store forged phone digits
    foreach (['J&T Express', 'SiCepat'] as $courier) {
        $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
            'nama_barang' => 'NonJNE ' . $courier,
            'item_category_id' => $fx['nonFood']->id,
            'jumlah_barang' => 1,
            'foto_barang' => makeFakePhoto(),
            'metode_pengiriman' => 'dikirim_sendiri',
            'ekspedisi' => $courier,
            'no_resi' => 'SYNTH-' . strtoupper(substr($courier, 0, 3)),
            'recipient_phone_last5' => '09876',
        ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));

        $raw = DB::table('shipments')
            ->join('donations', 'donations.id', '=', 'shipments.donation_id')
            ->where('donations.nama_barang', 'NonJNE ' . $courier)
            ->value('shipments.recipient_phone_last5');
        expect($raw)->toBeNull();
    }

    // 3. Direct delivery creates no shipment
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Diantar Langsung',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'diantar_langsung',
        'recipient_phone_last5' => '01234',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));
    expect(Donation::where('nama_barang', 'Diantar Langsung')->firstOrFail()->Shipment()->first())->toBeNull();

    // 4. Disabled tracking rejects unexpected phone input safely while manual donation without it succeeds
    config(['services.rajaongkir.tracking.enabled' => false]);
    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'JNE Disabled Rejects Phone',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-JNE-DIS-1',
        'recipient_phone_last5' => '01234',
    ])->assertSessionHasErrors('recipient_phone_last5');

    $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'JNE Disabled Manual OK',
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-JNE-DIS-2',
    ])->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug));
});

test('Group F: sensitive shipping input is never flashed by automatic validation or explicit redirects', function () {
    config(['services.rajaongkir.tracking.enabled' => true]);
    $fx = createGoodsFixture();
    Notification::fake();
    Event::fake([DonationPaymentVerified::class]);

    // 1. Invalid phone values
    foreach (['123', '123456', '0123a', ['01234']] as $badPhone) {
        $resp = $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
            'nama_barang' => 'JNE Bad Phone',
            'item_category_id' => $fx['nonFood']->id,
            'jumlah_barang' => 1,
            'foto_barang' => makeFakePhoto(),
            'metode_pengiriman' => 'dikirim_sendiri',
            'ekspedisi' => 'JNE',
            'no_resi' => 'SYNTH-BAD-01',
            'recipient_phone_last5' => $badPhone,
        ]);
        $resp->assertSessionHasErrors('recipient_phone_last5');
        expect(session()->getOldInput('recipient_phone_last5'))->toBeNull();
        expect(json_encode(session('errors')?->get('recipient_phone_last5')))->not->toContain('0123a');
    }

    // 2. Query conflict
    $conflictResp = $this->actingAs($fx['donatur'])->post(
        route('donatur.donasi.barang', $fx['campaign']->slug) . '?recipient_phone_last5=99999',
        [
            'nama_barang' => 'JNE Query Conflict',
            'item_category_id' => $fx['nonFood']->id,
            'jumlah_barang' => 1,
            'foto_barang' => makeFakePhoto(),
            'metode_pengiriman' => 'dikirim_sendiri',
            'ekspedisi' => 'JNE',
            'no_resi' => 'SYNTH-CONF-01',
            'recipient_phone_last5' => '01234',
        ]
    );
    $conflictResp->assertSessionHasErrors('recipient_phone_last5');
    expect(session()->getOldInput('recipient_phone_last5'))->toBeNull();

    // 3. Automatic ValidationException (missing nama_barang) via bootstrap/app.php dontFlash
    $beforeAutoDonations = Donation::count();
    $beforeAutoShipments = Shipment::count();
    $beforeAutoFiles = Storage::disk('public')->allFiles('donations/items');
    $beforeAutoCampaign = $fx['campaign']->fresh();
    $autoValResp = $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'item_category_id' => $fx['nonFood']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-AUTOVAL-01',
        'recipient_phone_last5' => 'SYNTH-LAST5-AUTO-01',
        'shipping_quote_token' => 'SYNTH-QUOTE-AUTO-01',
        'origin_selection_token' => 'SYNTH-ORIGIN-AUTO-01',
        'catatan' => 'ordinary validation input retained',
    ])->assertSessionHasErrors('nama_barang')->assertStatus(302);
    $autoOldInput = session()->get('_old_input', []);
    expect(array_key_exists('recipient_phone_last5', $autoOldInput))->toBeFalse();
    expect(array_key_exists('shipping_quote_token', $autoOldInput))->toBeFalse();
    expect(array_key_exists('origin_selection_token', $autoOldInput))->toBeFalse();
    expect($autoOldInput['catatan'] ?? null)->toBe('ordinary validation input retained');
    expect(Donation::count())->toBe($beforeAutoDonations);
    expect(Shipment::count())->toBe($beforeAutoShipments);
    expect(Storage::disk('public')->allFiles('donations/items'))->toBe($beforeAutoFiles);
    expect((int) $fx['campaign']->fresh()->terkumpul_barang)
        ->toBe((int) $beforeAutoCampaign->terkumpul_barang);
    expect((string) $fx['campaign']->fresh()->terkumpul_nominal)
        ->toBe((string) $beforeAutoCampaign->terkumpul_nominal);

    // 4. Explicit controller redirect (makanan category)
    $makananResp = $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
        'nama_barang' => 'Makanan Ditolak',
        'item_category_id' => $fx['food']->id,
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-FOOD-01',
        'recipient_phone_last5' => 'SYNTH-LAST5-FOOD-01',
        'shipping_quote_token' => 'SYNTH-QUOTE-FOOD-01',
        'origin_selection_token' => 'SYNTH-ORIGIN-FOOD-01',
        'catatan' => 'ordinary explicit-redirect input retained',
    ]);
    $makananResp->assertSessionHasErrors('item_category_id');
    $foodOldInput = session()->get('_old_input', []);
    expect(array_key_exists('recipient_phone_last5', $foodOldInput))->toBeFalse();
    expect(array_key_exists('shipping_quote_token', $foodOldInput))->toBeFalse();
    expect(array_key_exists('origin_selection_token', $foodOldInput))->toBeFalse();
    expect($foodOldInput['catatan'] ?? null)->toBe('ordinary explicit-redirect input retained');

    Event::assertNotDispatched(DonationPaymentVerified::class);
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

test('Group F: encryption failure rolls back Donation and Shipment atomically, deletes uploaded photo, and does not flash digits', function () {
    config(['services.rajaongkir.tracking.enabled' => true]);
    $fx = createGoodsFixture();

    $beforeDonations = Donation::count();
    $beforeShipments = Shipment::count();

    $failingEncrypter = Mockery::mock(\Illuminate\Contracts\Encryption\Encrypter::class);
    $failingEncrypter->shouldReceive('encrypt')->andThrow(new \Illuminate\Contracts\Encryption\EncryptException('Simulated encrypt failure'));
    Shipment::encryptUsing($failingEncrypter);

    try {
        $resp = $this->actingAs($fx['donatur'])->post(route('donatur.donasi.barang', $fx['campaign']->slug), [
            'nama_barang' => 'Encrypt Fail Barang',
            'item_category_id' => $fx['nonFood']->id,
            'jumlah_barang' => 2,
            'foto_barang' => makeFakePhoto(),
            'metode_pengiriman' => 'dikirim_sendiri',
            'ekspedisi' => 'JNE',
            'no_resi' => 'SYNTH-ENC-FAIL',
            'recipient_phone_last5' => '01234',
        ]);
    } finally {
        Shipment::encryptUsing(null);
    }

    $resp->assertSessionHasErrors('recipient_phone_last5');
    expect(session()->getOldInput('recipient_phone_last5'))->toBeNull();
    expect(Donation::count())->toBe($beforeDonations);
    expect(Shipment::count())->toBe($beforeShipments);
    expect(Storage::disk('public')->allFiles('donations/items'))->toBe([]);
});

test('goods quantity validation enforces the unsigned integer persistence boundary before side effects', function ($value, bool $hasValue, bool $accepted, bool $persist) {
    $fx = createGoodsFixture();
    Http::fake();
    Notification::fake();
    Event::fake([DonationPaymentVerified::class]);

    $name = 'Boundary ' . ($value ?? 'missing') . '-' . Str::random(6);
    $beforeDonations = Donation::count();
    $beforeShipments = Shipment::count();
    $beforeFiles = Storage::disk('public')->allFiles('donations/items');
    $beforeCampaign = $fx['campaign']->fresh();
    $payload = [
        'nama_barang' => $name,
        'item_category_id' => $fx['nonFood']->id,
        'metode_pengiriman' => 'diantar_langsung',
    ];
    if ($hasValue) {
        $payload['jumlah_barang'] = $value;
    }
    if ($persist || !$accepted) {
        $payload['foto_barang'] = makeFakePhoto();
    }

    $response = $this->actingAs($fx['donatur'])->post(
        route('donatur.donasi.barang', $fx['campaign']->slug),
        $payload
    );

    if ($accepted && $persist) {
        $response->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug))
            ->assertSessionHasNoErrors();

        $donation = Donation::query()
            ->where('campaign_id', $fx['campaign']->id)
            ->where('nama_barang', $name)
            ->firstOrFail();

        expect((string) $donation->jumlah_barang)->toBe($value);
        expect($donation->status)->toBe('menunggu_konfirmasi');
        expect($donation->Shipment()->exists())->toBeFalse();
        expect((int) $fx['campaign']->fresh()->terkumpul_barang)
            ->toBe((int) $beforeCampaign->terkumpul_barang);
        expect((string) $fx['campaign']->fresh()->terkumpul_nominal)
            ->toBe((string) $beforeCampaign->terkumpul_nominal);
        expect(Donation::count())->toBe($beforeDonations + 1);
    } elseif ($accepted) {
        $response->assertSessionHasErrors('foto_barang');
        expect(session('errors')->has('jumlah_barang'))->toBeFalse();
        expect(Donation::count())->toBe($beforeDonations);
        expect(Shipment::count())->toBe($beforeShipments);
        expect(Storage::disk('public')->allFiles('donations/items'))->toBe($beforeFiles);
        expect((int) $fx['campaign']->fresh()->terkumpul_barang)
            ->toBe((int) $beforeCampaign->terkumpul_barang);
        expect((string) $fx['campaign']->fresh()->terkumpul_nominal)
            ->toBe((string) $beforeCampaign->terkumpul_nominal);
    } else {
        $response->assertSessionHasErrors('jumlah_barang');
        expect(Donation::count())->toBe($beforeDonations);
        expect(Shipment::count())->toBe($beforeShipments);
        expect(Storage::disk('public')->allFiles('donations/items'))->toBe($beforeFiles);
        expect((int) $fx['campaign']->fresh()->terkumpul_barang)
            ->toBe((int) $beforeCampaign->terkumpul_barang);
        expect((string) $fx['campaign']->fresh()->terkumpul_nominal)
            ->toBe((string) $beforeCampaign->terkumpul_nominal);
    }

    Event::assertNotDispatched(DonationPaymentVerified::class);
    Notification::assertNothingSent();
    Http::assertNothingSent();
})->with([
    'one' => ['1', true, true, true],
    'ordinary' => ['27', true, true, true],
    'near maximum' => ['4294967294', true, true, false],
    'maximum' => ['4294967295', true, true, false],
    'above maximum' => ['4294967296', true, false, false],
    'zero' => ['0', true, false, false],
    'negative' => ['-1', true, false, false],
    'fractional' => ['1.5', true, false, false],
    'nonnumeric' => ['not-a-number', true, false, false],
    'missing' => [null, false, false, false],
]);

test('excessive goods quantity validation never flashes sensitive shipping input or causes side effects', function () {
    $fx = createGoodsFixture();
    Http::fake();
    Notification::fake();
    Event::fake([DonationPaymentVerified::class]);

    $beforeDonations = Donation::count();
    $beforeShipments = Shipment::count();
    $beforeFiles = Storage::disk('public')->allFiles('donations/items');
    $beforeCampaign = $fx['campaign']->fresh();

    $response = $this->actingAs($fx['donatur'])->post(
        route('donatur.donasi.barang', $fx['campaign']->slug),
        [
            'nama_barang' => 'Quantity Rejected With Synthetic Tokens',
            'item_category_id' => $fx['nonFood']->id,
            'jumlah_barang' => '4294967296',
            'foto_barang' => makeFakePhoto(),
            'catatan' => 'ordinary quantity input retained',
            'metode_pengiriman' => 'diantar_langsung',
            'recipient_phone_last5' => 'SYNTH-LAST5-QUANTITY-01',
            'shipping_quote_token' => 'SYNTH-QUOTE-QUANTITY-01',
            'origin_selection_token' => 'SYNTH-ORIGIN-QUANTITY-01',
        ]
    );

    $response->assertSessionHasErrors('jumlah_barang')->assertStatus(302);
    $oldInput = session()->get('_old_input', []);
    expect(array_key_exists('recipient_phone_last5', $oldInput))->toBeFalse();
    expect(array_key_exists('shipping_quote_token', $oldInput))->toBeFalse();
    expect(array_key_exists('origin_selection_token', $oldInput))->toBeFalse();
    expect($oldInput['catatan'] ?? null)->toBe('ordinary quantity input retained');
    expect(Donation::count())->toBe($beforeDonations);
    expect(Shipment::count())->toBe($beforeShipments);
    expect(Storage::disk('public')->allFiles('donations/items'))->toBe($beforeFiles);
    expect((int) $fx['campaign']->fresh()->terkumpul_barang)
        ->toBe((int) $beforeCampaign->terkumpul_barang);
    expect((string) $fx['campaign']->fresh()->terkumpul_nominal)
        ->toBe((string) $beforeCampaign->terkumpul_nominal);

    Event::assertNotDispatched(DonationPaymentVerified::class);
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

test('missing and soft-deleted item categories fail validation and preserve historical associations', function () {
    $fx = createGoodsFixture();
    $historicalDonation = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'item_category_id' => $fx['nonFood']->id,
        'nama_barang' => 'Kategori Historis',
        'jumlah_barang' => 1,
        'satuan_barang' => 'pcs',
        'status' => 'menunggu_konfirmasi',
        'metode_pengiriman' => 'diantar_langsung',
    ]);
    $deletedCategoryId = (int) $fx['nonFood']->id;
    $fx['nonFood']->delete();

    Http::fake();
    Notification::fake();
    Event::fake([DonationPaymentVerified::class]);

    $beforeDonations = Donation::count();
    $beforeShipments = Shipment::count();
    $beforeFiles = Storage::disk('public')->allFiles('donations/items');
    $beforeCampaign = $fx['campaign']->fresh();
    $payload = [
        'nama_barang' => 'Kategori Ditolak',
        'jumlah_barang' => 1,
        'foto_barang' => makeFakePhoto(),
        'metode_pengiriman' => 'diantar_langsung',
        'catatan' => 'ordinary category input retained',
        'recipient_phone_last5' => 'SYNTH-LAST5-CATEGORY-01',
        'shipping_quote_token' => 'SYNTH-QUOTE-CATEGORY-01',
        'origin_selection_token' => 'SYNTH-ORIGIN-CATEGORY-01',
    ];

    $missingCategoryId = (int) ItemCategory::withTrashed()->max('id') + 1;
    foreach ([$deletedCategoryId, $missingCategoryId] as $categoryId) {
        $response = $this->actingAs($fx['donatur'])->post(
            route('donatur.donasi.barang', $fx['campaign']->slug),
            $payload + ['item_category_id' => $categoryId]
        );

        $response->assertSessionHasErrors('item_category_id')
            ->assertStatus(302);
        $oldInput = session()->get('_old_input', []);
        expect(array_key_exists('recipient_phone_last5', $oldInput))->toBeFalse();
        expect(array_key_exists('shipping_quote_token', $oldInput))->toBeFalse();
        expect(array_key_exists('origin_selection_token', $oldInput))->toBeFalse();
        expect($oldInput['catatan'] ?? null)->toBe('ordinary category input retained');
        expect(Donation::count())->toBe($beforeDonations);
        expect(Shipment::count())->toBe($beforeShipments);
        expect(Storage::disk('public')->allFiles('donations/items'))->toBe($beforeFiles);
        expect((int) $fx['campaign']->fresh()->terkumpul_barang)
            ->toBe((int) $beforeCampaign->terkumpul_barang);
        expect((string) $fx['campaign']->fresh()->terkumpul_nominal)
            ->toBe((string) $beforeCampaign->terkumpul_nominal);
    }

    $categoryPage = $this->actingAs($fx['donatur'])
        ->get(route('donatur.donasi.barang', $fx['campaign']->slug))
        ->assertOk();
    expect($categoryPage->viewData('itemKategori')->pluck('id')->all())
        ->not->toContain($deletedCategoryId);
    expect((int) $historicalDonation->fresh()->item_category_id)->toBe($deletedCategoryId);
    expect(ItemCategory::withTrashed()->findOrFail($deletedCategoryId)->trashed())->toBeTrue();

    Event::assertNotDispatched(DonationPaymentVerified::class);
    Notification::assertNothingSent();
    Http::assertNothingSent();
});
