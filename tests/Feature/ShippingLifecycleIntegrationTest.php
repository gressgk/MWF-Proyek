<?php

use App\Events\DonationPaymentVerified;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShippingRequestBudget;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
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
        'services.rajaongkir.tracking.enabled' => true,
        'services.rajaongkir.tracking.scheduler_enabled' => false,
        'services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY',
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.connect_timeout' => 3,
        'services.rajaongkir.timeout' => 8,
        'services.rajaongkir.cache.store' => 'array',
        'services.rajaongkir.budget.store' => 'array',
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
        'services.rajaongkir.budget.tracking_ceiling' => 30,
        'services.rajaongkir.budget.tracking_protected_capacity' => 30,
        'services.rajaongkir.budget.lock_seconds' => 5,
        'services.rajaongkir.budget.lock_wait_seconds' => 2,
        'services.rajaongkir.tracking.overlap_store' => 'array',
        'services.rajaongkir.tracking.cooldown_hours' => 6,
        'services.rajaongkir.tracking.claim_timeout_seconds' => 120,
        'services.rajaongkir.tracking.max_attempts_per_run' => 10,
        'services.rajaongkir.tracking.max_candidates_per_run' => 100,
        'services.rajaongkir.tracking.max_run_seconds' => 120,
        'services.rajaongkir.tracking.overlap_lock_seconds' => 300,
    ]);
    Cache::store('array')->flush();
});

afterEach(function () {
    Carbon::setTestNow();
    Storage::swap(new \Illuminate\Filesystem\FilesystemManager(app()));
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.tracking.enabled' => false,
        'services.rajaongkir.tracking.scheduler_enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.cache.store' => null,
        'services.rajaongkir.budget.store' => null,
        'services.rajaongkir.tracking.overlap_store' => null,
    ]);
});

function createLifecycleActors(): array
{
    $penerima = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $donatur = User::factory()->donatur()->create();
    $cat = Category::create([
        'nama' => 'Kategori Lifecycle ' . Str::random(5),
        'slug' => 'kategori-life-' . Str::random(6),
        'icon' => 'bi-box',
    ]);
    $itemCat = ItemCategory::create([
        'nama' => 'Selimut Lifecycle ' . Str::random(5),
        'slug' => 'selimut-life-' . Str::random(6),
    ]);

    return compact('penerima', 'donatur', 'cat', 'itemCat');
}

function createActivatedCampaignForActors(array $actors, int $destId = 68423, string $destLabel = 'BANDUNG WETAN, BANDUNG, JAWA BARAT'): Campaign
{
    return Campaign::create([
        'user_id' => $actors['penerima']->id,
        'category_id' => $actors['cat']->id,
        'judul' => 'Campaign Lifecycle Sintetis ' . Str::random(4),
        'slug' => 'campaign-life-' . Str::random(8),
        'deskripsi' => 'Campaign lifecycle terpadu.',
        'tipe_bantuan' => 'barang',
        'target_barang' => 100,
        'satuan_barang' => 'pcs',
        'terkumpul_nominal' => 145000,
        'terkumpul_barang' => 0,
        'shipping_destination_id' => $destId,
        'shipping_destination_label' => $destLabel,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now('UTC')->subDay()->toDateString(),
        'tanggal_selesai' => now('UTC')->addDays(20)->toDateString(),
        'status' => 'aktif',
    ]);
}

test('Scenario A: complete JNE quoted shipment lifecycle from campaign destination through delivered polling and history compatibility', function () {
    Event::fake([DonationPaymentVerified::class]);
    Mail::fake();
    Notification::fake();

    $t0 = Carbon::parse('2026-12-02 08:00:00', 'UTC');
    Carbon::setTestNow($t0);
    $actors = createLifecycleActors();

    $trackingPhase = 'ON PROCESS';
    $trackingCalls = [];

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => function (HttpClientRequest $req) {
            $search = strtolower((string) ($req->data()['search'] ?? ''));
            if (str_contains($search, 'bandung')) {
                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => [[
                        'id' => 68423,
                        'label' => 'BANDUNG WETAN, BANDUNG, JAWA BARAT',
                        'province_name' => 'JAWA BARAT',
                        'city_name' => 'BANDUNG',
                        'district_name' => 'BANDUNG WETAN',
                        'subdistrict_name' => 'CITARUM',
                        'zip_code' => '40115',
                    ]],
                ], 200);
            }

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [[
                    'id' => 31555,
                    'label' => 'KEMAYORAN, JAKARTA PUSAT, DKI JAKARTA',
                    'province_name' => 'DKI JAKARTA',
                    'city_name' => 'JAKARTA PUSAT',
                    'district_name' => 'KEMAYORAN',
                    'subdistrict_name' => 'KEMAYORAN',
                    'zip_code' => '10620',
                ]],
            ], 200);
        },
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
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) use (&$trackingPhase, &$trackingCalls) {
            $trackingCalls[] = $req->data();
            $delivered = ($trackingPhase === 'DELIVERED');

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => $delivered,
                    'summary' => [
                        'courier_code' => 'jne',
                        'waybill_number' => $req->data()['awb'],
                        'status' => $trackingPhase,
                    ],
                    'delivery_status' => [
                        'status' => $trackingPhase,
                    ],
                ],
            ], 200);
        },
    ]);

    // Step 1: Recipient destination selection & campaign creation
    $destToken = $this->actingAs($actors['penerima'])
        ->getJson(route('mitra.campaign.shipping.locations') . '?q=bandung')
        ->assertOk()
        ->json('items.0.selection_token');

    $this->actingAs($actors['penerima'])
        ->post(route('mitra.campaign.store'), [
            'judul' => 'Campaign Lifecycle Lengkap',
            'deskripsi' => 'Bantuan selimut untuk korban banjir.',
            'category_id' => $actors['cat']->id,
            'tipe_bantuan' => 'barang',
            'target_barang' => 50,
            'satuan_barang' => 'pcs',
            'urgensi' => 'mendesak',
            'tanggal_mulai' => $t0->toDateString(),
            'tanggal_selesai' => $t0->copy()->addDays(15)->toDateString(),
            'shipping_destination_token' => $destToken,
        ])
        ->assertRedirect();

    $campaign = Campaign::where('judul', 'Campaign Lifecycle Lengkap')->firstOrFail();
    expect($campaign->shipping_destination_id)->toBe(68423);
    expect($campaign->shipping_destination_label)->toBe('BANDUNG WETAN, BANDUNG, JAWA BARAT');
    $campaign->update(['status' => 'aktif', 'terkumpul_nominal' => 145000, 'terkumpul_barang' => 0]);

    // Step 2: Donor origin selection
    $originToken = $this->actingAs($actors['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?q=kemayoran')
        ->assertOk()
        ->json('items.0.selection_token');

    // Step 3: Quotation for JNE 1000g
    $quoteResp = $this->actingAs($actors['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $campaign->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])
        ->assertOk();
    expect($quoteResp->json('quotes.0.cost_idr'))->toBe(18000);
    expect($quoteResp->json('quotes.0.courier'))->toBe('JNE');
    expect($quoteResp->json('quotes.0.service'))->toBe('REG');
    $quoteToken = $quoteResp->json('quotes.0.quote_token');

    // Step 4: Physical donation submission with encrypted leading-zero phone (0 tracking HTTP)
    $this->actingAs($actors['donatur'])
        ->post(route('donatur.donasi.barang', $campaign->slug), [
            'nama_barang' => 'Selimut Hangat Lifecycle',
            'item_category_id' => $actors['itemCat']->id,
            'jumlah_barang' => 4,
            'foto_barang' => UploadedFile::fake()->image('selimut.jpg', 200, 200),
            'metode_pengiriman' => 'dikirim_sendiri',
            'ekspedisi' => 'JNE',
            'no_resi' => 'SYNTH-AWB-E71E',
            'berat_gram' => '1000',
            'origin_selection_token' => $originToken,
            'shipping_quote_token' => $quoteToken,
            'layanan_kurir' => 'REG',
            'recipient_phone_last5' => '01234',
        ])
        ->assertRedirect(route('donatur.campaign.show', $campaign->slug));

    $donation = Donation::where('campaign_id', $campaign->id)->firstOrFail();
    $shipment = $donation->Shipment()->firstOrFail();
    expect($donation->jenis)->toBe('barang');
    expect($donation->status)->toBe('menunggu_konfirmasi');
    expect($shipment->status)->toBe('dikirim');
    expect($shipment->origin_destination_id)->toBe(31555);
    expect($shipment->destination_id)->toBe(68423);
    expect($shipment->berat_gram)->toBe(1000);
    expect($shipment->layanan_kurir)->toBe('REG');
    expect($shipment->estimasi_ongkir)->toBe('18000.00');
    expect($shipment->recipient_phone_last5)->toBe('01234');
    expect(DB::table('shipments')->where('id', $shipment->id)->value('recipient_phone_last5'))->not->toBe('01234');
    expect(array_key_exists('recipient_phone_last5', $shipment->toArray()))->toBeFalse();
    expect($trackingCalls)->toBe([]);
    expect((int) $campaign->fresh()->terkumpul_barang)->toBe(0);

    // Step 5: First mocked polling attempt -> dalam_perjalanan
    Queue::fake();
    $tPoll1 = Carbon::parse('2026-12-02 09:00:00', 'UTC');
    Carbon::setTestNow($tPoll1);
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($trackingCalls)->toHaveCount(1);
    expect($trackingCalls[0])->toBe([
        'awb' => 'SYNTH-AWB-E71E',
        'courier' => 'jne',
        'last_phone_number' => '01234',
    ]);
    $s1 = $shipment->fresh();
    expect($s1->status)->toBe('dalam_perjalanan');
    expect($s1->last_tracked_at->toIso8601ZuluString())->toBe('2026-12-02T09:00:00Z');
    expect($s1->tracking_failure_count)->toBe(0);
    expect($s1->tracking_attempt_token)->toBeNull();
    expect($s1->next_tracking_attempt_at->toIso8601ZuluString())->toBe('2026-12-02T15:00:00Z');

    // Step 6: Premature cooldown poll -> 0 tracking requests, 0 budget consumption
    $budgetCountBeforeCooldown = app(ShippingRequestBudget::class)->snapshot()['count'];
    Carbon::setTestNow($tPoll1->copy()->addHours(3));
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($trackingCalls)->toHaveCount(1);
    expect(app(ShippingRequestBudget::class)->snapshot()['count'])->toBe($budgetCountBeforeCooldown);

    // Step 7: Delivered observation -> shipment diterima, donation/campaign untouched!
    $tPoll2 = $tPoll1->copy()->addHours(6)->addMinute();
    Carbon::setTestNow($tPoll2);
    $trackingPhase = 'DELIVERED';
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($trackingCalls)->toHaveCount(2);

    $s2 = $shipment->fresh();
    $d2 = $donation->fresh();
    $c2 = $campaign->fresh();
    expect($s2->id)->toBe($shipment->id)->and($s2->status)->toBe('diterima');
    expect($s2->next_tracking_attempt_at)->toBeNull();
    expect($d2->id)->toBe($donation->id)->and($d2->status)->toBe('menunggu_konfirmasi')->and($d2->tanggal_diterima)->toBeNull();
    expect((int) $c2->terkumpul_barang)->toBe(0)->and($c2->terkumpul_nominal)->toBe('145000.00');
    Event::assertNotDispatched(DonationPaymentVerified::class);
    Mail::assertNothingSent();
    Notification::assertNothingSent();

    // Step 8: Subsequent poll after terminal delivery -> 0 requests, 0 budget
    $budgetBeforeTerminal = app(ShippingRequestBudget::class)->snapshot()['count'];
    Carbon::setTestNow($tPoll2->copy()->addHours(8));
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($trackingCalls)->toHaveCount(2);
    expect(app(ShippingRequestBudget::class)->snapshot()['count'])->toBe($budgetBeforeTerminal);
    expect($shipment->fresh()->status)->toBe('diterima');
    expect($donation->fresh()->status)->toBe('menunggu_konfirmasi');
    Queue::assertNothingPushed();

    // Step 9: Existing presentation compatibility (/donatur/riwayat & /mitra/donasi-masuk)
    $this->actingAs($actors['donatur'])->get(route('donatur.riwayat'))
        ->assertOk()
        ->assertSee('Campaign Lifecycle Lengkap')
        ->assertDontSee('01234');
    $this->actingAs($actors['penerima'])->get(route('mitra.donasi-masuk'))
        ->assertOk()
        ->assertSee('Selimut Hangat Lifecycle')
        ->assertDontSee('01234');
});

test('Scenarios B, C, D, E: manual J&T direct delivery transition, SiCepat skip, JNE without verification skip, and direct delivery no-shipment flow', function () {
    $actors = createLifecycleActors();
    $campaign = createActivatedCampaignForActors($actors);

    $trackCalls = [];
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) use (&$trackCalls) {
            $trackCalls[] = $req->data();

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => true,
                    'summary' => ['courier_code' => 'jnt', 'waybill_number' => $req->data()['awb'], 'status' => 'DELIVERED'],
                    'delivery_status' => ['status' => 'DELIVERED'],
                ],
            ], 200);
        },
    ]);

    // Scenario B: Manual J&T (no quote, no phone)
    $this->actingAs($actors['donatur'])->post(route('donatur.donasi.barang', $campaign->slug), [
        'nama_barang' => 'Barang JNT Manual',
        'item_category_id' => $actors['itemCat']->id,
        'jumlah_barang' => 2,
        'foto_barang' => UploadedFile::fake()->image('jnt.jpg', 100, 100),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'SYNTH-JNT-LIFE-01',
    ])->assertRedirect();

    // Scenario C: SiCepat manual
    $this->actingAs($actors['donatur'])->post(route('donatur.donasi.barang', $campaign->slug), [
        'nama_barang' => 'Barang SiCepat Manual',
        'item_category_id' => $actors['itemCat']->id,
        'jumlah_barang' => 1,
        'foto_barang' => UploadedFile::fake()->image('sic.jpg', 100, 100),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'SiCepat',
        'no_resi' => 'SYNTH-SIC-LIFE-01',
    ])->assertRedirect();

    // Scenario D: JNE without verification
    $this->actingAs($actors['donatur'])->post(route('donatur.donasi.barang', $campaign->slug), [
        'nama_barang' => 'Barang JNE Tanpa HP',
        'item_category_id' => $actors['itemCat']->id,
        'jumlah_barang' => 1,
        'foto_barang' => UploadedFile::fake()->image('jne-nohp.jpg', 100, 100),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-JNE-NOHP-01',
    ])->assertRedirect();

    // Scenario E: Direct delivery (diantar_langsung) creates no Shipment
    $this->actingAs($actors['donatur'])->post(route('donatur.donasi.barang', $campaign->slug), [
        'nama_barang' => 'Barang Antar Langsung',
        'item_category_id' => $actors['itemCat']->id,
        'jumlah_barang' => 3,
        'foto_barang' => UploadedFile::fake()->image('direct.jpg', 100, 100),
        'metode_pengiriman' => 'diantar_langsung',
    ])->assertRedirect();

    expect(Donation::where('nama_barang', 'Barang Antar Langsung')->firstOrFail()->Shipment()->first())->toBeNull();

    // Poll: ONLY J&T dispatches; SiCepat and JNE-without-phone skip with 0 HTTP & 0 failure increments
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($trackCalls)->toHaveCount(1);
    expect($trackCalls[0])->toBe(['awb' => 'SYNTH-JNT-LIFE-01', 'courier' => 'jnt']);
    expect(array_key_exists('last_phone_number', $trackCalls[0]))->toBeFalse();

    $jntDonation = Donation::where('nama_barang', 'Barang JNT Manual')->firstOrFail();
    expect($jntDonation->Shipment()->firstOrFail()->status)->toBe('diterima');
    expect($jntDonation->fresh()->status)->toBe('menunggu_konfirmasi');

    $sicShipment = Donation::where('nama_barang', 'Barang SiCepat Manual')->firstOrFail()->Shipment()->firstOrFail();
    $jneNoHpShipment = Donation::where('nama_barang', 'Barang JNE Tanpa HP')->firstOrFail()->Shipment()->firstOrFail();
    expect($sicShipment->status)->toBe('dikirim')->and($sicShipment->tracking_failure_count)->toBeNull();
    expect($jneNoHpShipment->status)->toBe('dikirim')->and($jneNoHpShipment->tracking_failure_count)->toBeNull();
    expect((int) $campaign->fresh()->terkumpul_barang)->toBe(0);
});

test('Scenario F: shared budget unifies location lookup (with cache hit), quotation, tracking ceiling, and protected interactive capacity', function () {
    config([
        'services.rajaongkir.budget.max_attempts_per_24h' => 4,
        'services.rajaongkir.budget.tracking_ceiling' => 2,
        'services.rajaongkir.budget.tracking_protected_capacity' => 2,
    ]);

    $actors = createLifecycleActors();
    $campaign = createActivatedCampaignForActors($actors);
    $budget = app(ShippingRequestBudget::class);

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'id' => 31555,
                'label' => 'KEMAYORAN, JAKARTA PUSAT, DKI JAKARTA',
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
                'description' => 'Reguler',
                'cost' => 15000,
                'etd' => '2-3',
            ]],
        ], 200),
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [
                'delivered' => false,
                'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-BUDG-1', 'status' => 'ON PROCESS'],
                'delivery_status' => ['status' => 'ON PROCESS'],
            ],
        ], 200),
    ]);

    // 1. Location lookup consumes 1/4
    $originToken = $this->actingAs($actors['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?q=kemayoran')
        ->assertOk()
        ->json('items.0.selection_token');
    expect($budget->snapshot()['count'])->toBe(1);

    // 2. Cached location hit consumes 0 additional budget (stays 1/4)
    $this->actingAs($actors['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?q=kemayoran')
        ->assertOk();
    expect($budget->snapshot()['count'])->toBe(1);

    // 3. Quotation consumes 2/4 (hits tracking ceiling = 2!)
    $this->actingAs($actors['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $campaign->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1000,
            'courier' => 'JNE',
        ])
        ->assertOk();
    expect($budget->snapshot()['count'])->toBe(2);

    // 4. Create valid J&T shipment + invalid SiCepat shipment -> poll stops at tracking ceiling without consuming protected slots
    $dValid = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $actors['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $actors['itemCat']->id,
        'nama_barang' => 'Budget Track Item',
        'jumlah_barang' => 1,
        'satuan_barang' => 'pcs',
        'foto_barang' => 'donations/items/b.jpg',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);
    $sValid = Shipment::create([
        'donation_id' => $dValid->id,
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'SYNTH-BUDG-1',
        'status' => 'dikirim',
    ]);

    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $pollOut = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($pollOut['stop_reason'])->toBe('tracking_budget_blocked');
    expect($pollOut['provider_attempts'])->toBe(0);
    expect($budget->snapshot()['count'])->toBe(2);
    expect($sValid->fresh()->tracking_failure_count)->toBeNull();

    // 5. Interactive location/cost can still use protected capacity 3/4 and 4/4!
    $this->actingAs($actors['donatur'])
        ->getJson(route('donatur.donasi.barang.shipping.locations', $campaign->slug) . '?q=surabaya')
        ->assertOk();
    expect($budget->snapshot()['count'])->toBe(3);

    $this->actingAs($actors['donatur'])
        ->postJson(route('donatur.donasi.barang.shipping.quotes', $campaign->slug), [
            'origin_selection_token' => $originToken,
            'weight_grams' => 1200,
            'courier' => 'JNE',
        ])
        ->assertOk();
    expect($budget->snapshot()['count'])->toBe(4);
});

test('Scenarios G, H, I: donation-created shipment resists invalid/regressive/in-flight mutations, defers on invalid local config, and preserves manual flow when disabled or schema unready', function () {
    $t0 = Carbon::parse('2026-12-02 10:00:00', 'UTC');
    Carbon::setTestNow($t0);
    $actors = createLifecycleActors();
    $campaign = createActivatedCampaignForActors($actors);

    $this->actingAs($actors['donatur'])->post(route('donatur.donasi.barang', $campaign->slug), [
        'nama_barang' => 'Barang Guarded Life',
        'item_category_id' => $actors['itemCat']->id,
        'jumlah_barang' => 1,
        'foto_barang' => UploadedFile::fake()->image('g.jpg', 100, 100),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'SYNTH-GRD-01',
    ])->assertRedirect();

    $shipment = Donation::where('nama_barang', 'Barang Guarded Life')->firstOrFail()->Shipment()->firstOrFail();

    // First valid observation moves to dalam_perjalanan
    $scenarioMode = 'on_process';
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use (&$scenarioMode, $shipment) {
            if ($scenarioMode === 'on_process') {
                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => ['delivered' => false, 'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-GRD-01', 'status' => 'ON PROCESS'], 'delivery_status' => ['status' => 'ON PROCESS']],
                ], 200);
            }
            if ($scenarioMode === 'awb_mismatch') {
                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => ['delivered' => true, 'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'WRONG-AWB', 'status' => 'DELIVERED'], 'delivery_status' => ['status' => 'DELIVERED']],
                ], 200);
            }
            if ($scenarioMode === 'regressive') {
                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => ['delivered' => false, 'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-GRD-01', 'status' => 'MANIFESTED'], 'delivery_status' => ['status' => 'MANIFESTED']],
                ], 200);
            }
            if ($scenarioMode === 'in_flight_awb_edit') {
                DB::table('shipments')->where('id', $shipment->id)->update(['no_resi' => 'SYNTH-GRD-EDITED']);

                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => ['delivered' => true, 'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-GRD-01', 'status' => 'DELIVERED'], 'delivery_status' => ['status' => 'DELIVERED']],
                ], 200);
            }

            return Http::response(['meta' => ['code' => 500, 'status' => 'error']], 500);
        },
    ]);

    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($shipment->fresh()->status)->toBe('dalam_perjalanan');

    // Mismatched AWB & regressive observation preserve dalam_perjalanan
    $scenarioMode = 'awb_mismatch';
    Carbon::setTestNow($t0->copy()->addHours(7));
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($shipment->fresh()->status)->toBe('dalam_perjalanan');

    $scenarioMode = 'regressive';
    Carbon::setTestNow($t0->copy()->addHours(14));
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($shipment->fresh()->status)->toBe('dalam_perjalanan');
    expect($shipment->fresh()->last_tracked_at->toIso8601ZuluString())->toBe('2026-12-02T10:00:00Z');

    // Scenario H: Invalid local api_key defers cleanly without incrementing failure count & stops run
    $prevFailures = $shipment->fresh()->tracking_failure_count;
    config(['services.rajaongkir.api_key' => '']);
    Carbon::setTestNow($t0->copy()->addHours(21));
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $cfgStopOut = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($cfgStopOut['stop_reason'])->toBe('configuration_missing');
    expect($cfgStopOut['provider_attempts'])->toBe(0);
    expect($shipment->fresh()->tracking_failure_count)->toBe($prevFailures);

    // In-flight AWB mutation rejects stale delivered response
    config(['services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY']);
    $scenarioMode = 'in_flight_awb_edit';
    Carbon::setTestNow($t0->copy()->addHours(22));
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($shipment->fresh()->status)->toBe('dalam_perjalanan');

    // Scenario I: Tracking disabled & simulated schema unavailable preserve manual donation
    config(['services.rajaongkir.tracking.enabled' => false]);
    $this->actingAs($actors['donatur'])->post(route('donatur.donasi.barang', $campaign->slug), [
        'nama_barang' => 'Manual Saat Disabled',
        'item_category_id' => $actors['itemCat']->id,
        'jumlah_barang' => 1,
        'foto_barang' => UploadedFile::fake()->image('man-dis.jpg', 100, 100),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-MAN-DIS',
    ])->assertRedirect();

    Schema::shouldReceive('hasColumns')->andReturn(false);
    $this->actingAs($actors['donatur'])->post(route('donatur.donasi.barang', $campaign->slug), [
        'nama_barang' => 'Manual Saat Unmigrated',
        'item_category_id' => $actors['itemCat']->id,
        'jumlah_barang' => 1,
        'foto_barang' => UploadedFile::fake()->image('man-unmig.jpg', 100, 100),
        'metode_pengiriman' => 'dikirim_sendiri',
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-MAN-UNMIG',
    ])->assertRedirect();
    expect(Donation::where('nama_barang', 'Manual Saat Unmigrated')->exists())->toBeTrue();
});
