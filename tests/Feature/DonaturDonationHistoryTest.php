<?php

use App\Events\DonationPaymentVerified;
use App\Http\Controllers\Donatur\RiwayatController;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.connections.mysql.database'))->toBe('wecare_testing');

    $pdoIdentity = DB::connection('mysql')->getPdo()->query(
        'SELECT DATABASE() AS database_name, @@session.time_zone AS session_timezone, CONNECTION_ID() AS connection_id'
    )->fetch(PDO::FETCH_ASSOC);

    expect($pdoIdentity['database_name'] ?? null)->toBe('wecare_testing');
    expect($pdoIdentity['session_timezone'] ?? null)->toBe('+00:00');
    expect((int) ($pdoIdentity['connection_id'] ?? 0))->toBeGreaterThan(0);

    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

function createHistoryActorsAndCampaign(array $campaignOverrides = []): array
{
    $penerima = User::factory()->penerima()->create([
        'name' => 'Mitra E74 ' . Str::random(4),
        'email' => 'mitra-e74-' . Str::random(6) . '@example.test',
    ]);
    $donaturA = User::factory()->donatur()->create([
        'name' => 'Donatur Utama E74',
        'email' => 'donatur-a-e74-' . Str::random(6) . '@example.test',
    ]);
    $donaturB = User::factory()->donatur()->create([
        'name' => 'Donatur Lain E74',
        'email' => 'donatur-b-e74-' . Str::random(6) . '@example.test',
    ]);
    $admin = User::factory()->create([
        'role' => 'admin',
        'status_verifikasi' => null,
        'email' => 'admin-e74-' . Str::random(6) . '@example.test',
    ]);

    $category = Category::create([
        'nama' => 'Kategori E74 ' . Str::random(5),
        'slug' => 'kategori-e74-' . Str::random(6),
        'icon' => 'bi-heart',
    ]);

    $itemCategory = ItemCategory::create([
        'nama' => 'Barang E74 ' . Str::random(5),
        'slug' => 'barang-e74-' . Str::random(6),
    ]);

    $campaign = Campaign::create(array_merge([
        'user_id' => $penerima->id,
        'category_id' => $category->id,
        'judul' => 'Campaign Utama E74 ' . Str::random(4),
        'slug' => 'campaign-e74-' . Str::random(8),
        'deskripsi' => 'Deskripsi campaign uji E7.4.',
        'tipe_bantuan' => 'keduanya',
        'target_nominal' => 5000000,
        'terkumpul_nominal' => 0,
        'target_barang' => 100,
        'satuan_barang' => 'paket',
        'terkumpul_barang' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDays(5)->toDateString(),
        'tanggal_selesai' => now()->addDays(25)->toDateString(),
        'status' => 'aktif',
    ], $campaignOverrides));

    return compact('penerima', 'donaturA', 'donaturB', 'admin', 'category', 'itemCategory', 'campaign');
}

function makeHistorySubscription(User $donor, Campaign $campaign, array $overrides = []): Subscription
{
    return Subscription::create(array_merge([
        'subscription_id' => 'sub-e74-' . Str::random(10),
        'user_id' => $donor->id,
        'campaign_id' => $campaign->id,
        'nominal' => 75000,
        'frequency' => 'bulanan',
        'interval' => 1,
        'interval_unit' => 'month',
        'payment_type' => 'credit_card',
        'token' => 'tok-' . Str::random(12),
        'status' => 'active',
        'is_anonim' => false,
        'idempotency_key' => 'sub-idem-' . Str::random(10),
        'next_execution_at' => null,
        'metadata' => null,
        'management_state' => null,
        'operation_guard_at' => null,
        'operation_guard_owner' => null,
    ], $overrides));
}

// =========================================================================
// AUTHORIZATION, OWNERSHIP ISOLATION, FALLBACKS, PAGINATION & N+1
// =========================================================================

test('authorization: unauthenticated guest is redirected and admin or penerima receive 403', function () {
    $actors = createHistoryActorsAndCampaign();

    $this->get(route('donatur.riwayat'))
        ->assertRedirect(route('login'));

    $this->actingAs($actors['admin'])
        ->get(route('donatur.riwayat'))
        ->assertForbidden();

    $this->actingAs($actors['penerima'])
        ->get(route('donatur.riwayat'))
        ->assertForbidden();
});

test('ownership isolation: removes user ID 1 fallback, enforces donor scope, ignores query tampering, and excludes soft-deleted donations', function () {
    $actors = createHistoryActorsAndCampaign();

    // Ensure user ID 1 exists if auto-increment is higher, or test controller directly without auth.
    $controller = app(RiwayatController::class);
    $scheduleService = app(SubscriptionScheduleService::class);

    $unauthException = null;
    try {
        $controller->index($scheduleService);
    } catch (HttpException $e) {
        $unauthException = $e;
    }
    expect($unauthException)->not->toBeNull();
    expect($unauthException->getStatusCode())->toBe(401);

    // Non-donor invocation directly against controller is rejected 403 without fallback to user 1.
    $this->actingAs($actors['admin']);
    $roleException = null;
    try {
        $controller->index($scheduleService);
    } catch (HttpException $e) {
        $roleException = $e;
    }
    expect($roleException)->not->toBeNull();
    expect($roleException->getStatusCode())->toBe(403);

    $ownDonation = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 111000,
        'status' => 'terverifikasi',
        'order_id' => 'ORD-OWN-' . Str::random(6),
    ]);

    $deletedOwnDonation = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 222000,
        'status' => 'terverifikasi',
        'order_id' => 'ORD-DEL-' . Str::random(6),
    ]);
    $deletedOwnDonation->delete();

    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturB']->id,
        'jenis' => 'uang',
        'nominal' => 999000,
        'status' => 'terverifikasi',
        'order_id' => 'ORD-OTHER-' . Str::random(6),
    ]);

    $response = $this->actingAs($actors['donaturA'])
        ->get(route('donatur.riwayat', [
            'user_id' => $actors['donaturB']->id,
            'donatur_id' => 1,
            'donor_id' => $actors['donaturB']->id,
        ]));

    $response->assertOk();
    $response->assertSee('Rp111.000');
    $response->assertDontSee('Rp222.000');
    $response->assertDontSee('Rp999.000');
    expect($ownDonation->exists)->toBeTrue();
});

test('campaign fallback: soft-deleted and inactive campaigns remain visible safely without broken public links', function () {
    $actors = createHistoryActorsAndCampaign();

    $deletedCampaign = Campaign::create([
        'user_id' => $actors['penerima']->id,
        'category_id' => $actors['category']->id,
        'judul' => 'Campaign Terhapus Rahasia E74',
        'slug' => 'campaign-terhapus-' . Str::random(6),
        'deskripsi' => 'Akan dihapus lunak.',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 1000000,
        'terkumpul_nominal' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDays(2)->toDateString(),
        'tanggal_selesai' => now()->addDays(10)->toDateString(),
        'status' => 'aktif',
    ]);
    $inactiveCampaign = Campaign::create([
        'user_id' => $actors['penerima']->id,
        'category_id' => $actors['category']->id,
        'judul' => 'Campaign Nonaktif E74',
        'slug' => 'campaign-nonaktif-' . Str::random(6),
        'deskripsi' => 'Campaign selesai.',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 1000000,
        'terkumpul_nominal' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDays(10)->toDateString(),
        'tanggal_selesai' => now()->subDay()->toDateString(),
        'status' => 'selesai',
    ]);

    Donation::create([
        'campaign_id' => $deletedCampaign->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 50000,
        'status' => 'terverifikasi',
        'order_id' => 'ORD-CAMP-DEL-' . Str::random(6),
    ]);
    $deletedCampaign->delete();

    Donation::create([
        'campaign_id' => $inactiveCampaign->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 65000,
        'status' => 'terverifikasi',
        'order_id' => 'ORD-CAMP-INACT-' . Str::random(6),
    ]);

    $response = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'));
    $response->assertOk();
    $response->assertSee('Campaign tidak tersedia');
    $response->assertDontSee('Campaign Terhapus Rahasia E74');
    $response->assertDontSee($deletedCampaign->slug);
    $response->assertSee('Campaign Nonaktif E74');
    $response->assertDontSee($inactiveCampaign->slug);
    $response->assertSee('Rp50.000');
    $response->assertSee('Rp65.000');
});

test('pagination and empty state: paginates 10 newest records per page and renders empty state when no records exist', function () {
    $actors = createHistoryActorsAndCampaign();

    $emptyResponse = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'));
    $emptyResponse->assertOk();
    $emptyResponse->assertSee('Belum ada riwayat donasi.');

    $baseTime = CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC');
    for ($i = 1; $i <= 12; $i++) {
        $d = Donation::create([
            'campaign_id' => $actors['campaign']->id,
            'user_id' => $actors['donaturA']->id,
            'jenis' => 'uang',
            'nominal' => $i * 10000,
            'status' => 'terverifikasi',
            'order_id' => 'ORD-PAGE-' . $i . '-' . Str::random(4),
        ]);
        $ts = $baseTime->addHours($i)->format('Y-m-d H:i:s');
        DB::table('donations')->where('id', $d->id)->update(['created_at' => $ts, 'updated_at' => $ts]);
    }

    $page1 = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'));
    $page1->assertOk();
    $page1->assertSee('Rp120.000');
    $page1->assertSee('Rp30.000');
    $page1->assertDontSee('Rp20.000');
    $page1->assertDontSee('Rp10.000');

    $page2 = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat', ['page' => 2]));
    $page2->assertOk();
    $page2->assertSee('Rp20.000');
    $page2->assertSee('Rp10.000');
    $page2->assertDontSee('Rp120.000');
});

test('bounded queries: eager loads subscriptions without per-row N+1 database queries', function () {
    $actors = createHistoryActorsAndCampaign();

    for ($i = 1; $i <= 10; $i++) {
        $sub = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
            'subscription_id' => 'sub-nplus1-' . $i . '-' . Str::random(5),
            'metadata' => [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-24T06:23:36Z',
                    'freshness' => 'fresh',
                ],
            ],
        ]);
        Donation::create([
            'campaign_id' => $actors['campaign']->id,
            'user_id' => $actors['donaturA']->id,
            'jenis' => 'uang',
            'nominal' => 50000 + ($i * 1000),
            'is_recurring' => true,
            'frequency' => 'bulanan',
            'subscription_id' => $sub->subscription_id,
            'status' => 'terverifikasi',
            'order_id' => 'ORD-NP1-' . $i . '-' . Str::random(5),
        ]);
    }

    $this->actingAs($actors['donaturA']);
    DB::flushQueryLog();
    DB::enableQueryLog();

    $response = $this->get(route('donatur.riwayat'));

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $response->assertOk();
    expect(count($queries))->toBeLessThanOrEqual(6);
    $subQueries = array_filter($queries, fn (array $q) => str_contains(strtolower($q['query']), 'from `subscriptions`'));
    expect(count($subQueries))->toBe(1);
});

// =========================================================================
// STATUS BADGES, MONEY VS GOODS & NO RECIPIENT ACTION
// =========================================================================

test('status presentation: renders money statuses, goods warning-not-danger, legacy finalized, unknown fallback, and omits confirmation action', function () {
    $actors = createHistoryActorsAndCampaign();

    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 150000,
        'is_recurring' => false,
        'status' => 'terverifikasi',
        'order_id' => 'ORD-M-VER-' . Str::random(5),
    ]);
    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 45000,
        'is_recurring' => false,
        'status' => 'menunggu_pembayaran',
        'order_id' => 'ORD-M-PEND-' . Str::random(5),
    ]);
    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 30000,
        'is_recurring' => false,
        'status' => 'gagal',
        'order_id' => 'ORD-M-FAIL-' . Str::random(5),
    ]);
    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Selimut Tebal',
        'jumlah_barang' => 4,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
    ]);
    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Beras Medium',
        'jumlah_barang' => 10,
        'satuan_barang' => 'kg',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'diterima',
        'tanggal_diterima' => '2026-12-06 18:30:00',
    ]);
    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Susu Kotak Legacy',
        'jumlah_barang' => 2,
        'satuan_barang' => 'karton',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'terverifikasi',
        'tanggal_diterima' => null,
    ]);
    // Contradictory cross-type status (valid DB enum for column, unknown/invalid for money type)
    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 12000,
        'is_recurring' => false,
        'status' => 'diterima',
        'order_id' => 'ORD-UNK-' . Str::random(5),
    ]);

    $response = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'));
    $response->assertOk();
    $html = $response->getContent();

    $response->assertSee('Rp150.000');
    $response->assertSee('Pembayaran terverifikasi');
    $response->assertSee('Menunggu pembayaran');
    $response->assertSee('Gagal');
    $response->assertSee('Sekali donasi');

    $response->assertSee('badge text-bg-warning" data-role="donation-status">', false);
    $response->assertSee('Menunggu konfirmasi fisik');
    $response->assertSee('Belum dikonfirmasi diterima oleh penerima.');
    $response->assertSee('Diterima secara fisik');
    $response->assertSee('Diterima: 07 Des 2026, 01.30 WIB');
    $response->assertSee('Diterima (terverifikasi)');
    $response->assertSee('Tanggal penerimaan tidak tercatat.');

    $response->assertSee('wc-riwayat-badge-neutral');
    $response->assertSee('Status tidak diketahui');

    $response->assertDontSee('Konfirmasi Diterima');
    $response->assertDontSee('mitra/donasi-masuk');
    expect(substr_count($html, 'text-bg-danger'))->toBe(1);

    // Direct controller helper also handles arbitrary unknown string safely without crashing.
    $arbitraryUnknown = new Donation([
        'jenis' => 'barang',
        'status' => 'status_tidak_dikenal',
        'nama_barang' => 'Paket Uji',
        'jumlah_barang' => 1,
        'satuan_barang' => 'box',
    ]);
    $row = RiwayatController::buildPresentationRow($arbitraryUnknown, $actors['donaturA'], app(SubscriptionScheduleService::class));
    expect($row['status_badge_class'])->toBe('wc-riwayat-badge-neutral');
    expect($row['status_label'])->toBe('Status tidak diketahui');
});

// =========================================================================
// SHIPMENT & PHYSICAL RECEIPT SEPARATION AND WIB TIMESTAMPS
// =========================================================================

test('shipment presentation: renders direct, manual, quoted, missing/nullable fallbacks, transport separation, and UTC-to-WIB conversion', function () {
    $actors = createHistoryActorsAndCampaign();

    // 1. Direct delivery
    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Handuk',
        'jumlah_barang' => 6,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
    ]);

    // 2. Manual self-shipping + tracking timestamp null despite last_tracking_attempt_at populated
    $manualDonation = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Jaket Hangat',
        'jumlah_barang' => 3,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'diterima',
        'tanggal_diterima' => '2026-12-06 19:05:00',
    ]);
    Shipment::create([
        'donation_id' => $manualDonation->id,
        'ekspedisi' => 'JNE',
        'no_resi' => 'RESI-MANUAL-001',
        'status' => 'dikirim',
        'last_tracked_at' => null,
        'last_tracking_attempt_at' => '2026-12-06 10:00:00',
    ]);

    // 3. Quoted self-shipping: carrier delivered, physical receipt still pending
    $quotedDonation = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Tenda Darurat',
        'jumlah_barang' => 2,
        'satuan_barang' => 'unit',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);
    Shipment::create([
        'donation_id' => $quotedDonation->id,
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'RESI-QUOTED-002',
        'origin_destination_id' => 17492,
        'destination_id' => 17500,
        'layanan_kurir' => 'EZ',
        'berat_gram' => 3500,
        'estimasi_ongkir' => 28000,
        'status' => 'diterima',
        'last_tracked_at' => '2026-12-05 22:15:00',
    ]);

    // 4. Dikirim sendiri with missing shipment
    Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Sepatu Sekolah',
        'jumlah_barang' => 5,
        'satuan_barang' => 'pasang',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);

    // 5. Unknown/null method + nullable courier/AWB + dalam_perjalanan status
    $nullableDonation = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Obat P3K',
        'jumlah_barang' => 2,
        'satuan_barang' => 'kotak',
        'metode_pengiriman' => null,
        'status' => 'menunggu_konfirmasi',
    ]);
    Shipment::create([
        'donation_id' => $nullableDonation->id,
        'ekspedisi' => '',
        'no_resi' => '',
        'status' => 'dalam_perjalanan',
        'last_tracked_at' => null,
    ]);

    $response = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'));
    $response->assertOk();

    // Direct delivery
    $response->assertSee('Metode: Diantar langsung');

    // Manual shipping & separation: receipt confirmed while transport status = Dikirim
    $response->assertSee('Metode: Dikirim sendiri (manual)');
    $response->assertSee('JNE');
    $response->assertSee('RESI-MANUAL-001');
    $response->assertSee('Status pengiriman: Dikirim');
    $response->assertSee('Diterima secara fisik');
    $response->assertSee('Diterima: 07 Des 2026, 02.05 WIB');
    $response->assertSee('Belum ada pembaruan tracking otomatis.');

    // Quoted shipping & separation: carrier delivered while physical receipt still pending
    $response->assertSee('Metode: Dikirim sendiri (dengan estimasi ongkir)');
    $response->assertSee('J&amp;T Express &middot; Resi: RESI-QUOTED-002', false);
    $response->assertSee('Layanan: EZ · Berat: 3.500 gram · Estimasi ongkir: Rp28.000');
    $response->assertSee('Status pengiriman: Diterima menurut ekspedisi');
    $response->assertSee('Menunggu konfirmasi fisik');
    $response->assertSee('Pembaruan tracking terakhir: 06 Des 2026, 05.15 WIB');

    // Missing shipment & nullable fallbacks
    $response->assertSee('Data pengiriman belum tersedia.');
    $response->assertSee('Metode pengiriman tidak tercatat.');
    $response->assertSee('Ekspedisi tidak tercatat &middot; Resi: Belum tersedia', false);
    $response->assertSee('Status pengiriman: Dalam perjalanan');

    // Unknown transport status and invalid historical timestamp handled safely
    $unknownShipDonation = new Donation([
        'jenis' => 'barang',
        'nama_barang' => 'Kotak Uji',
        'jumlah_barang' => 1,
        'satuan_barang' => 'box',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'diterima',
        'tanggal_diterima' => 'invalid-timestamp-value',
    ]);
    $unknownShipDonation->setRelation('Shipment', new Shipment([
        'ekspedisi' => 'Kurir Lain',
        'no_resi' => 'RESI-UNK-1',
        'status' => 'status_pengiriman_asing',
    ]));
    $unknownShipRow = RiwayatController::buildPresentationRow($unknownShipDonation, $actors['donaturA'], app(SubscriptionScheduleService::class));
    expect($unknownShipRow['delivery']['transport_status_label'])->toBe('Status pengiriman: Status pengiriman belum diketahui');
    expect($unknownShipRow['receipt_note'])->toBe('Tanggal penerimaan tidak tercatat.');
});

// =========================================================================
// RECURRING SCHEDULE CONTRACT (ALL E6 STATES, GUARDS, OWNERSHIP & INDEPENDENCE)
// =========================================================================

test('recurring schedule contract: confirmed display gate, temporal states, terminal/paused/reconciliation states, guards, ownership, and historical independence', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    $actors = createHistoryActorsAndCampaign();
    $otherCampaign = Campaign::create([
        'user_id' => $actors['penerima']->id,
        'category_id' => $actors['category']->id,
        'judul' => 'Campaign Kedua E74',
        'slug' => 'campaign-kedua-e74-' . Str::random(6),
        'deskripsi' => 'Campaign lain.',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 2000000,
        'terkumpul_nominal' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(20)->toDateString(),
        'status' => 'aktif',
    ]);

    $forbiddenFutureUtc = '2026-12-24T06:23:36Z';
    $expectedConfirmedWib = '24 Desember 2026, 13:23:36 WIB';

    $makeScenario = function (string $label, array $subOverrides, array $donOverrides = []) use ($actors): array {
        $sub = makeHistorySubscription($actors['donaturA'], $actors['campaign'], $subOverrides);
        $don = Donation::create(array_merge([
            'campaign_id' => $actors['campaign']->id,
            'user_id' => $actors['donaturA']->id,
            'jenis' => 'uang',
            'nominal' => 50000,
            'is_recurring' => true,
            'frequency' => 'bulanan',
            'subscription_id' => $sub->subscription_id,
            'status' => 'terverifikasi',
            'order_id' => 'ORD-REC-' . $label . '-' . Str::random(5),
        ], $donOverrides));

        return compact('sub', 'don');
    };

    $renderSingle = function (Donation $donation) use ($actors): string {
        $this->actingAs($actors['donaturA']);
        $res = $this->get(route('donatur.riwayat'));
        $res->assertOk();
        return $res->getContent();
    };

    // Keep test isolation per scenario via direct prepareHistoryRows + full HTTP GET on key groups.
    $scheduleService = app(SubscriptionScheduleService::class);

    // Scenario 1: Provider-confirmed future schedule (via HTTP GET!)
    $sConfirmed = $makeScenario('confirmed', [
        'status' => 'active',
        'management_state' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ], ['frequency' => 'mingguan']);

    $htmlConfirmed = $renderSingle($sConfirmed['don']);
    expect($htmlConfirmed)->toContain('Donasi rutin · Mingguan');
    expect($htmlConfirmed)->toContain('Jadwal terakhir tercatat: ' . $expectedConfirmedWib);
    expect($htmlConfirmed)->toContain('Jadwal tercatat bukan jaminan keberhasilan penagihan otomatis.');
    $sConfirmed['don']->forceDelete();

    // Helper for all remaining states tested via DB-backed Donation & Subscription + Controller/View rendering
    $assertScheduleScenario = function (
        ?Subscription $sub,
        string $expectedText,
        bool $shouldContainConfirmedWib = false,
        array $donOverrides = []
    ) use ($actors, $scheduleService, $expectedConfirmedWib): string {
        $don = Donation::create(array_merge([
            'campaign_id' => $actors['campaign']->id,
            'user_id' => $actors['donaturA']->id,
            'jenis' => 'uang',
            'nominal' => 88000,
            'is_recurring' => true,
            'frequency' => 'bulanan',
            'subscription_id' => $donOverrides['subscription_id'] ?? $sub?->subscription_id,
            'status' => 'terverifikasi',
            'order_id' => 'ORD-MAT-' . Str::random(8),
        ], $donOverrides));

        $html = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'))->getContent();
        expect($html)->toContain($expectedText);
        if ($shouldContainConfirmedWib) {
            expect($html)->toContain('Jadwal terakhir tercatat: ' . $expectedConfirmedWib);
        } else {
            expect($html)->not->toContain($expectedConfirmedWib);
            expect($html)->not->toContain('13:23:36 WIB');
        }
        $don->forceDelete();

        return $html;
    };

    // 2. Schedule exactly at or before evaluation time (2026-12-07 10:00:00Z <= now)
    $subPast = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => '2026-12-07T10:00:00Z',
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subPast, 'Jadwal menunggu pembaruan.', false);

    // 3. Paused subscription retaining a historical/future timestamp
    $subPaused = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'inactive',
        'management_state' => 'paused',
        'next_execution_at' => '2026-12-24 06:23:36',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subPaused, 'Donasi rutin sedang dijeda.', false);

    // 4. Cancelled subscription + historical verified payment independence!
    $subCancelled = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'nominal' => 250000,
        'frequency' => 'mingguan',
        'status' => 'cancelled',
        'management_state' => 'cancelled',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $htmlCancelled = $assertScheduleScenario(
        $subCancelled,
        'Donasi rutin dibatalkan. Tidak ada jadwal penagihan berikutnya.',
        false,
        ['nominal' => 125000, 'frequency' => 'bulanan', 'status' => 'terverifikasi']
    );
    expect($htmlCancelled)->toContain('Rp125.000');
    expect($htmlCancelled)->toContain('Pembayaran terverifikasi');
    expect($htmlCancelled)->toContain('Donasi rutin · Bulanan');
    expect($htmlCancelled)->not->toContain('Rp250.000');

    // 5. Completed subscription
    $subCompleted = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'inactive',
        'management_state' => 'completed',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subCompleted, 'Donasi rutin selesai. Tidak ada jadwal penagihan berikutnya.', false);

    // 6. Reconciliation state
    $subReconcile = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'management_state' => 'reconciliation',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subReconcile, 'Jadwal sedang menunggu verifikasi.', false);

    // 7. Stale-preserved future schedule
    $subStale = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'stale_preserved',
            ],
        ],
    ]);
    $assertScheduleScenario($subStale, 'Jadwal belum dapat dikonfirmasi.', false);

    // 8. Historical-unverified timestamp (legacy next_execution_at set without canonical metadata)
    $subHist = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'next_execution_at' => '2026-12-24 06:23:36',
        'metadata' => null,
    ]);
    $assertScheduleScenario($subHist, 'Jadwal berikutnya belum terverifikasi.', false);

    // 9. Ambiguous offset-free metadata
    $subAmbiguous = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'ambiguous_offset_free',
                'next_execution_utc' => null,
                'freshness' => 'unverified',
            ],
        ],
    ]);
    $assertScheduleScenario($subAmbiguous, 'Jadwal belum dapat dipastikan.', false);

    // 10. Awaiting verification (local status != active with null management_state)
    $subAwaiting = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'pending',
        'management_state' => null,
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subAwaiting, 'Jadwal menunggu verifikasi.', false);

    // 11. Missing or invalid canonical metadata
    $subInvalid = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => '2026-12-24 13:23:36', // missing offset
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subInvalid, 'Informasi jadwal belum tersedia.', false);

    // 12. Unknown management state (fail closed, must NOT receive confirmed schedule!)
    $subUnknownMgmt = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'management_state' => 'unexpected_review_hold',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subUnknownMgmt, 'Informasi jadwal belum tersedia.', false);

    // 13. Active operation lease suppresses confirmed future schedule
    $subActiveLease = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'operation_guard_at' => Carbon::now('UTC')->subMinutes(2),
        'operation_guard_owner' => 'guard-lease-active-uuid',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subActiveLease, 'Perubahan donasi rutin sedang diproses.', false);

    // 14. Expired operation lease (> 5 min) delegates to isOperationInProgress() and permits confirmed display
    $subExpiredLease = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'operation_guard_at' => Carbon::now('UTC')->subMinutes(6),
        'operation_guard_owner' => 'guard-lease-expired-uuid',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subExpiredLease, 'Jadwal terakhir tercatat: ' . $expectedConfirmedWib, true);

    // 15. Missing subscription
    $assertScheduleScenario(null, 'Informasi jadwal tidak tersedia.', false, [
        'subscription_id' => 'sub-nonexistent-' . Str::random(6),
    ]);

    // 16. Soft-deleted subscription
    $subSoftDeleted = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $deletedSubId = $subSoftDeleted->subscription_id;
    $subSoftDeleted->delete();
    $assertScheduleScenario(null, 'Informasi jadwal tidak tersedia.', false, [
        'subscription_id' => $deletedSubId,
    ]);

    // 17. Different subscription owner
    $subForeignOwner = makeHistorySubscription($actors['donaturB'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subForeignOwner, 'Informasi jadwal tidak tersedia.', false);

    // 18. Same donor but different campaign
    $subOtherCampaign = makeHistorySubscription($actors['donaturA'], $otherCampaign, [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertScheduleScenario($subOtherCampaign, 'Informasi jadwal tidak tersedia.', false);

    // 19. Non-recurring money and goods donation with stray subscription_id must NOT expose subscription schedule
    $subTrustedForStrayTest = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $nonRecMoney = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 42000,
        'is_recurring' => false,
        'subscription_id' => $subTrustedForStrayTest->subscription_id,
        'status' => 'terverifikasi',
        'order_id' => 'ORD-STRAY-M-' . Str::random(5),
    ]);
    $strayGoods = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Selimut Stray',
        'jumlah_barang' => 1,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'diantar_langsung',
        'is_recurring' => false,
        'subscription_id' => $subTrustedForStrayTest->subscription_id,
        'status' => 'menunggu_konfirmasi',
    ]);

    $htmlStray = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'))->getContent();
    expect($htmlStray)->toContain('Sekali donasi');
    expect($htmlStray)->toContain('Selimut Stray');
    expect($htmlStray)->not->toContain('Jadwal terakhir tercatat:');
    expect($htmlStray)->not->toContain($expectedConfirmedWib);
    expect($htmlStray)->not->toContain('data-role="recurring-schedule"');
    $nonRecMoney->forceDelete();
    $strayGoods->forceDelete();
});

// =========================================================================
// PRIVACY, ESCAPING & READ-ONLY FINANCIAL ISOLATION
// =========================================================================

test('privacy, escaping, and read-only financial isolation: hides sensitive sentinels, escapes HTML, and performs zero side effects', function () {
    Event::fake([DonationPaymentVerified::class]);
    $actors = createHistoryActorsAndCampaign([
        'judul' => 'Campaign XSS <script>alert("xss-camp")</script>',
    ]);

    $sub = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'subscription_id' => 'SECRET_PROVIDER_SUB_ID_E74',
        'token' => 'SECRET_SAVED_CARD_TOKEN_E74',
        'idempotency_key' => 'SECRET_SUB_IDEM_KEY_E74',
        'operation_guard_owner' => 'SECRET_GUARD_OWNER_UUID_E74',
        'operation_guard_at' => Carbon::now('UTC')->subMinutes(8),
        'metadata' => [
            'raw_provider_diagnostic' => 'SECRET_RAW_PROVIDER_DIAGNOSTIC_E74',
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => '2027-01-10T06:00:00Z',
                'freshness' => 'fresh',
            ],
        ],
    ]);

    $money = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 95000,
        'is_recurring' => true,
        'frequency' => 'bulanan',
        'subscription_id' => $sub->subscription_id,
        'status' => 'terverifikasi',
        'order_id' => 'ORD-PRIV-' . Str::random(5),
        'snap_token' => 'SECRET_SNAP_TOKEN_E74',
        'snap_redirect_url' => 'https://secret-redirect.example.test/snap/E74',
        'payment_status_detail' => 'SECRET_PAYMENT_DETAIL_E74',
        'idempotency_key' => 'SECRET_DONATION_IDEM_KEY_E74',
        'webhook_transaction_status' => 'SECRET_WEBHOOK_TX_STATUS_E74',
        'webhook_fraud_status' => 'SECRET_WEBHOOK_FRAUD_STATUS_E74',
    ]);

    $goods = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'barang',
        'item_category_id' => $actors['itemCategory']->id,
        'nama_barang' => 'Paket <script>alert("xss-item")</script>',
        'jumlah_barang' => 1,
        'satuan_barang' => 'dus',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);
    $shipment = Shipment::create([
        'donation_id' => $goods->id,
        'ekspedisi' => 'Kurir <script>alert("xss-cour")</script>',
        'no_resi' => 'AWB-<script>alert("xss-awb")</script>',
        'status' => 'dikirim',
        'recipient_phone_last5' => '98765',
        'tracking_attempt_token' => 'SECRET_TRACKING_ATTEMPT_TOKEN_E74',
    ]);

    $response = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'));
    $response->assertOk();
    $html = $response->getContent();

    foreach ([
        'SECRET_PROVIDER_SUB_ID_E74',
        'SECRET_SAVED_CARD_TOKEN_E74',
        'SECRET_SUB_IDEM_KEY_E74',
        'SECRET_GUARD_OWNER_UUID_E74',
        'SECRET_RAW_PROVIDER_DIAGNOSTIC_E74',
        'SECRET_SNAP_TOKEN_E74',
        'https://secret-redirect.example.test/snap/E74',
        'SECRET_PAYMENT_DETAIL_E74',
        'SECRET_DONATION_IDEM_KEY_E74',
        'SECRET_WEBHOOK_TX_STATUS_E74',
        'SECRET_WEBHOOK_FRAUD_STATUS_E74',
        'SECRET_TRACKING_ATTEMPT_TOKEN_E74',
        'recipient_phone_last5',
        '98765',
        '<script>alert("xss-camp")</script>',
        '<script>alert("xss-item")</script>',
        '<script>alert("xss-cour")</script>',
        '<script>alert("xss-awb")</script>',
    ] as $forbidden) {
        expect($html)->not->toContain($forbidden);
    }

    expect($html)->toContain('&lt;script&gt;alert(&quot;xss-camp&quot;)&lt;/script&gt;');
    expect($html)->toContain('&lt;script&gt;alert(&quot;xss-item&quot;)&lt;/script&gt;');
    expect($html)->toContain('&lt;script&gt;alert(&quot;xss-cour&quot;)&lt;/script&gt;');
    expect($html)->toContain('&lt;script&gt;alert(&quot;xss-awb&quot;)&lt;/script&gt;');

    // Read-only isolation: no side effects
    Http::assertNothingSent();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
    Event::assertNotDispatched(DonationPaymentVerified::class);

    $money->refresh();
    $goods->refresh();
    $sub->refresh();
    $shipment->refresh();
    expect($money->status)->toBe('terverifikasi');
    expect($goods->status)->toBe('menunggu_konfirmasi');
    expect($sub->status)->toBe('active');
    expect($shipment->status)->toBe('dikirim');
});


// =========================================================================
// E7.4-R: INITIAL RECURRING PAYMENTS (is_recurring=false + supported frequency)
// =========================================================================

test('initial recurring payments: verified linked initial weekly/monthly charges reuse confirmed schedule gate cleanly', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    Event::fake([DonationPaymentVerified::class]);
    $actors = createHistoryActorsAndCampaign();

    $subMonthly = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'subscription_id' => 'SECRET_INIT_SUB_ID_M',
        'frequency' => 'bulanan',
        'token' => 'SECRET_INIT_CARD_TOK_M',
        'status' => 'active',
        'management_state' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => '2026-12-24T06:23:36Z',
                'freshness' => 'fresh',
            ],
        ],
    ]);

    $subWeekly = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'subscription_id' => 'SECRET_INIT_SUB_ID_W',
        'frequency' => 'mingguan',
        'token' => 'SECRET_INIT_CARD_TOK_W',
        'status' => 'active',
        'management_state' => null,
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => '2026-12-14T01:15:00Z',
                'freshness' => 'fresh',
            ],
        ],
    ]);

    $initMonthly = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 120000,
        'is_recurring' => false,
        'frequency' => 'bulanan',
        'order_id' => 'INIT-SUB-1796600001-1-AAAAAA',
        'subscription_id' => $subMonthly->subscription_id,
        'status' => 'terverifikasi',
        'snap_token' => 'SECRET_INIT_SNAP_TOK',
    ]);

    $initWeekly = Donation::create([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 55000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => 'INIT-SUB-1796600002-1-BBBBBB',
        'subscription_id' => $subWeekly->subscription_id,
        'status' => 'terverifikasi',
    ]);

    $response = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'));
    $response->assertOk();
    $html = $response->getContent();

    expect($html)->toContain('Donasi rutin · Bulanan (pembayaran awal)');
    expect($html)->toContain('Donasi rutin · Mingguan (pembayaran awal)');
    expect($html)->toContain('Rp120.000');
    expect($html)->toContain('Rp55.000');
    expect($html)->toContain('Pembayaran terverifikasi');
    expect($html)->toContain('Jadwal terakhir tercatat: 24 Desember 2026, 13:23:36 WIB');
    expect($html)->toContain('Jadwal terakhir tercatat: 14 Desember 2026, 08:15:00 WIB');
    expect($html)->toContain('Jadwal tercatat bukan jaminan keberhasilan penagihan otomatis.');

    foreach (['SECRET_INIT_SUB_ID_M', 'SECRET_INIT_SUB_ID_W', 'SECRET_INIT_CARD_TOK_M', 'SECRET_INIT_CARD_TOK_W', 'SECRET_INIT_SNAP_TOK', 'INIT-SUB-1796600001'] as $secret) {
        expect($html)->not->toContain($secret);
    }

    Http::assertNothingSent();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
    Event::assertNotDispatched(DonationPaymentVerified::class);
    expect((bool) $initMonthly->fresh()->is_recurring)->toBeFalse();
    expect((bool) $initWeekly->fresh()->is_recurring)->toBeFalse();
});

test('initial recurring payments: pending, failed, cancelled independence, guards, unverified/foreign/mismatched, and invalid metadata fail closed', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
    $actors = createHistoryActorsAndCampaign();
    $otherCampaign = Campaign::create([
        'user_id' => $actors['penerima']->id,
        'category_id' => $actors['category']->id,
        'judul' => 'Campaign Lain E74R',
        'slug' => 'campaign-lain-e74r-' . Str::random(6),
        'deskripsi' => 'Campaign pembanding E7.4-R.',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 2000000,
        'terkumpul_nominal' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(20)->toDateString(),
        'status' => 'aktif',
    ]);

    $forbiddenFutureUtc = '2026-12-24T06:23:36Z';
    $forbiddenFutureWib = '24 Desember 2026, 13:23:36 WIB';

    $assertIsolatedInitial = function (
        array $donOverrides,
        ?Subscription $sub,
        string $expectedLabel,
        string $expectedStatusLabel,
        ?string $expectedScheduleText
    ) use ($actors, $forbiddenFutureWib): string {
        $don = Donation::create(array_merge([
            'campaign_id' => $actors['campaign']->id,
            'user_id' => $actors['donaturA']->id,
            'jenis' => 'uang',
            'nominal' => 70000,
            'is_recurring' => false,
            'frequency' => 'bulanan',
            'order_id' => 'INIT-SUB-' . Str::random(8),
            'subscription_id' => $sub?->subscription_id,
            'status' => 'terverifikasi',
        ], $donOverrides));

        $html = $this->actingAs($actors['donaturA'])->get(route('donatur.riwayat'))->getContent();
        expect($html)->toContain($expectedLabel);
        expect($html)->toContain($expectedStatusLabel);
        if ($expectedScheduleText !== null) {
            expect($html)->toContain($expectedScheduleText);
        } else {
            expect($html)->not->toContain('data-role="recurring-schedule"');
        }
        expect($html)->not->toContain($forbiddenFutureWib);
        expect($html)->not->toContain('13:23:36 WIB');

        $don->forceDelete();

        return $html;
    };

    // 3. Pending initial payment without linked subscription
    $assertIsolatedInitial(
        ['status' => 'menunggu_pembayaran', 'subscription_id' => null, 'frequency' => 'bulanan'],
        null,
        'Donasi rutin · Bulanan (pembayaran awal)',
        'Menunggu pembayaran',
        'Informasi jadwal tidak tersedia.'
    );

    // 4. Failed initial payment without linked subscription
    $assertIsolatedInitial(
        ['status' => 'gagal', 'subscription_id' => null, 'frequency' => 'mingguan'],
        null,
        'Donasi rutin · Mingguan (pembayaran awal)',
        'Gagal',
        'Informasi jadwal tidak tersedia.'
    );

    // 5. Cancelled subscription retaining historical verified initial payment independence
    $subCancelled = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'nominal' => 300000,
        'frequency' => 'mingguan',
        'status' => 'cancelled',
        'management_state' => 'cancelled',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $htmlCancelledInit = $assertIsolatedInitial(
        ['nominal' => 125000, 'frequency' => 'bulanan', 'status' => 'terverifikasi'],
        $subCancelled,
        'Donasi rutin · Bulanan (pembayaran awal)',
        'Pembayaran terverifikasi',
        'Donasi rutin dibatalkan. Tidak ada jadwal penagihan berikutnya.'
    );
    expect($htmlCancelledInit)->toContain('Rp125.000');
    expect($htmlCancelledInit)->not->toContain('Rp300.000');

    // 6. Active operation lease suppresses upcoming schedule on initial recurring payment
    $subActiveLease = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'operation_guard_at' => Carbon::now('UTC')->subMinutes(2),
        'operation_guard_owner' => 'guard-e74r-active-uuid',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertIsolatedInitial(
        ['frequency' => 'bulanan', 'status' => 'terverifikasi'],
        $subActiveLease,
        'Donasi rutin · Bulanan (pembayaran awal)',
        'Pembayaran terverifikasi',
        'Perubahan donasi rutin sedang diproses.'
    );

    // 7. Historical-unverified schedule suppresses upcoming date on initial recurring payment
    $subHistorical = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'next_execution_at' => '2026-12-24 06:23:36',
        'metadata' => null,
    ]);
    $assertIsolatedInitial(
        ['frequency' => 'bulanan', 'status' => 'terverifikasi'],
        $subHistorical,
        'Donasi rutin · Bulanan (pembayaran awal)',
        'Pembayaran terverifikasi',
        'Jadwal berikutnya belum terverifikasi.'
    );

    // 8. Foreign subscription owner rejected cleanly
    $subForeign = makeHistorySubscription($actors['donaturB'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertIsolatedInitial(
        ['frequency' => 'bulanan', 'status' => 'terverifikasi'],
        $subForeign,
        'Donasi rutin · Bulanan (pembayaran awal)',
        'Pembayaran terverifikasi',
        'Informasi jadwal tidak tersedia.'
    );

    // 9. Same donor but mismatched subscription campaign rejected cleanly
    $subOtherCampaign = makeHistorySubscription($actors['donaturA'], $otherCampaign, [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertIsolatedInitial(
        ['frequency' => 'bulanan', 'status' => 'terverifikasi'],
        $subOtherCampaign,
        'Donasi rutin · Bulanan (pembayaran awal)',
        'Pembayaran terverifikasi',
        'Informasi jadwal tidak tersedia.'
    );

    // 10a. INIT-SUB- prefix and confirmed subscription_id WITHOUT frequency must stay one-time (no schedule!)
    $subConfirmedStray = makeHistorySubscription($actors['donaturA'], $actors['campaign'], [
        'status' => 'active',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $forbiddenFutureUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $assertIsolatedInitial(
        ['is_recurring' => false, 'frequency' => null, 'order_id' => 'INIT-SUB-STRAY-999'],
        $subConfirmedStray,
        'Sekali donasi',
        'Pembayaran terverifikasi',
        null
    );

    // 10b. is_recurring=true with missing frequency must fail closed even when confirmed subscription linked
    $assertIsolatedInitial(
        ['is_recurring' => true, 'frequency' => null, 'order_id' => 'CYCLE-MISSING-FREQ-999'],
        $subConfirmedStray,
        'Donasi rutin (frekuensi tidak valid)',
        'Pembayaran terverifikasi',
        'Informasi jadwal belum tersedia.'
    );

    // 10c. Non-enum invalid nonempty frequency string ('tahunan') tested via controller + Blade directly
    $badFreqOneTime = new Donation([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 45000,
        'is_recurring' => false,
        'frequency' => 'tahunan',
        'subscription_id' => $subConfirmedStray->subscription_id,
        'status' => 'terverifikasi',
    ]);
    $badFreqOneTime->id = 9901;
    $badFreqOneTime->setRelation('Campaign', $actors['campaign']);
    $badFreqOneTime->setRelation('Subscription', $subConfirmedStray);

    $badFreqCycle = new Donation([
        'campaign_id' => $actors['campaign']->id,
        'user_id' => $actors['donaturA']->id,
        'jenis' => 'uang',
        'nominal' => 55000,
        'is_recurring' => true,
        'frequency' => 'tahunan',
        'subscription_id' => $subConfirmedStray->subscription_id,
        'status' => 'terverifikasi',
    ]);
    $badFreqCycle->id = 9902;
    $badFreqCycle->setRelation('Campaign', $actors['campaign']);
    $badFreqCycle->setRelation('Subscription', $subConfirmedStray);

    $rowOneTimeBad = RiwayatController::buildPresentationRow($badFreqOneTime, $actors['donaturA'], app(SubscriptionScheduleService::class));
    $rowCycleBad = RiwayatController::buildPresentationRow($badFreqCycle, $actors['donaturA'], app(SubscriptionScheduleService::class));
    expect($rowOneTimeBad['money_kind_label'])->toBe('Jenis donasi tidak diketahui');
    expect($rowOneTimeBad['recurring_schedule'])->toBeNull();
    expect($rowCycleBad['money_kind_label'])->toBe('Donasi rutin (frekuensi tidak valid)');
    expect($rowCycleBad['recurring_schedule']['text'] ?? null)->toBe('Informasi jadwal belum tersedia.');
    expect($rowCycleBad['recurring_schedule']['is_confirmed_upcoming'] ?? true)->toBeFalse();
});
