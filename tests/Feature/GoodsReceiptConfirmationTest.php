<?php

use App\Events\DonationPaymentVerified;
use App\Http\Controllers\Penerima\DonasiMasukController;
use App\Jobs\SendWeCareNotification;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\GoodsReceiptService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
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
        'SELECT DATABASE() AS database_name, @@session.time_zone AS session_timezone'
    )->fetch(PDO::FETCH_ASSOC);

    expect($pdoIdentity['database_name'] ?? null)->toBe('wecare_testing');
    expect($pdoIdentity['session_timezone'] ?? null)->toBe('+00:00');

    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    \Illuminate\Support\Carbon::setTestNow();
});

function createGoodsReceiptFixture(array $donationOverrides = [], array $campaignOverrides = [], ?array $shipmentOverrides = null): array
{
    $penerima = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $otherPenerima = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $donatur = User::factory()->donatur()->create();
    $admin = User::factory()->create(['role' => 'admin', 'status_verifikasi' => null]);

    $category = Category::create([
        'nama' => 'Kategori Receipt ' . Str::random(6),
        'slug' => 'kategori-receipt-' . Str::random(8),
        'icon' => 'bi-box',
    ]);

    $itemCategory = ItemCategory::create([
        'nama' => 'Barang Receipt ' . Str::random(6),
        'slug' => 'barang-receipt-' . Str::random(8),
    ]);

    $campaign = Campaign::create(array_merge([
        'user_id' => $penerima->id,
        'category_id' => $category->id,
        'judul' => 'Campaign Receipt Test ' . Str::random(5),
        'slug' => 'campaign-receipt-' . Str::random(8),
        'deskripsi' => 'Campaign pengujian konfirmasi fisik barang.',
        'tipe_bantuan' => 'keduanya',
        'target_nominal' => 1000000,
        'terkumpul_nominal' => 145000,
        'target_barang' => 100,
        'satuan_barang' => 'pcs',
        'terkumpul_barang' => 20,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now('UTC')->subDays(5)->toDateString(),
        'tanggal_selesai' => now('UTC')->addDays(15)->toDateString(),
        'status' => 'aktif',
    ], $campaignOverrides));

    $donation = Donation::create(array_merge([
        'campaign_id' => $campaign->id,
        'user_id' => $donatur->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $itemCategory->id,
        'nama_barang' => 'Selimut Tebal',
        'jumlah_barang' => 7,
        'satuan_barang' => 'pcs',
        'foto_barang' => 'donations/items/test-receipt.jpg',
        'catatan' => 'Catatan pengujian.',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
        'tanggal_diterima' => null,
    ], $donationOverrides));

    $shipment = null;
    if ($shipmentOverrides !== null) {
        $shipment = Shipment::create(array_merge([
            'donation_id' => $donation->id,
            'ekspedisi' => 'JNE',
            'no_resi' => 'SYNTH-RCPT-' . strtoupper(Str::random(6)),
            'origin_destination_id' => 1001,
            'destination_id' => 2002,
            'berat_gram' => 2500,
            'layanan_kurir' => 'REG',
            'estimasi_ongkir' => 24000,
            'status' => 'dalam_perjalanan',
            'last_tracked_at' => CarbonImmutable::parse('2026-12-06 04:00:00', 'UTC'),
            'recipient_phone_last5' => '54321',
            'last_tracking_attempt_at' => CarbonImmutable::parse('2026-12-06 04:00:00', 'UTC'),
            'tracking_attempt_token' => null,
            'tracking_failure_count' => 1,
            'next_tracking_attempt_at' => CarbonImmutable::parse('2026-12-06 10:00:00', 'UTC'),
        ], $shipmentOverrides));
    }

    return compact('penerima', 'otherPenerima', 'donatur', 'admin', 'category', 'itemCategory', 'campaign', 'donation', 'shipment');
}

// ============================================================
// AUTHORIZATION
// ============================================================

test('unauthenticated request to confirm goods receipt redirects to login without database changes', function () {
    $fx = createGoodsReceiptFixture();

    $this->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertRedirect(route('login'));

    expect($fx['donation']->fresh()->status)->toBe('menunggu_konfirmasi');
    expect($fx['campaign']->fresh()->terkumpul_barang)->toBe(20);
});

test('donor and admin are forbidden from confirming goods receipt', function () {
    $fx = createGoodsReceiptFixture();

    $this->actingAs($fx['donatur'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertForbidden();

    $this->actingAs($fx['admin'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertForbidden();

    expect($fx['donation']->fresh()->status)->toBe('menunggu_konfirmasi');
    expect($fx['campaign']->fresh()->terkumpul_barang)->toBe(20);
});

test('different recipient cannot confirm another recipients campaign donation', function () {
    $fx = createGoodsReceiptFixture();

    $this->actingAs($fx['otherPenerima'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertForbidden();

    expect($fx['donation']->fresh()->status)->toBe('menunggu_konfirmasi');
    expect($fx['campaign']->fresh()->terkumpul_barang)->toBe(20);
});

test('money donation cannot be confirmed through physical goods endpoint', function () {
    $fx = createGoodsReceiptFixture([
        'jenis' => 'uang',
        'nominal' => 50000,
        'order_id' => 'WECARE-MONEY-' . Str::random(8),
        'item_category_id' => null,
        'nama_barang' => null,
        'jumlah_barang' => null,
        'satuan_barang' => null,
        'foto_barang' => null,
        'metode_pengiriman' => null,
        'status' => 'menunggu_pembayaran',
    ]);

    $this->actingAs($fx['penerima'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertForbidden();

    expect($fx['donation']->fresh()->status)->toBe('menunggu_pembayaran');
    expect($fx['campaign']->fresh()->terkumpul_barang)->toBe(20);
});

test('missing or soft-deleted donation and soft-deleted campaign reject confirmation without writes', function () {
    $fx = createGoodsReceiptFixture();

    $this->actingAs($fx['penerima'])
        ->put('/mitra/donasi-masuk/999999999/konfirmasi')
        ->assertNotFound();

    $fx['donation']->delete();
    $this->actingAs($fx['penerima'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertNotFound();

    $fx2 = createGoodsReceiptFixture();
    $fx2['campaign']->delete();
    // Policy denies when Campaign is soft-deleted (Campaign?->user_id is null), and service rejects 404 directly
    $this->actingAs($fx2['penerima'])
        ->put("/mitra/donasi-masuk/{$fx2['donation']->id}/konfirmasi")
        ->assertForbidden();

    expect(fn () => app(GoodsReceiptService::class)->confirmPhysicalReceipt($fx2['donation']->id, $fx2['penerima']))
        ->toThrow(HttpException::class);

    expect(Donation::withTrashed()->find($fx2['donation']->id)->status)->toBe('menunggu_konfirmasi');
    expect(Campaign::withTrashed()->find($fx2['campaign']->id)->terkumpul_barang)->toBe(20);
});

test('stale model ownership is revalidated against fresh locked campaign inside transaction and unauthorized actor cannot bypass on already confirmed donation', function () {
    $fx = createGoodsReceiptFixture();

    // Load a stale Donation instance that still caches original Campaign (user_id = penerima)
    $staleDonation = Donation::with('Campaign')->findOrFail($fx['donation']->id);

    // Mutate campaign ownership in DB behind the stale instance
    DB::table('campaigns')
        ->where('id', $fx['campaign']->id)
        ->update(['user_id' => $fx['otherPenerima']->id]);

    $this->actingAs($fx['penerima']);
    expect(fn () => app(DonasiMasukController::class)->konfirmasiDiterima($staleDonation))
        ->toThrow(HttpException::class);

    // Even if donation is already confirmed, unauthorized actor is still denied 403
    DB::table('donations')
        ->where('id', $fx['donation']->id)
        ->update(['status' => 'diterima', 'tanggal_diterima' => '2026-12-07 01:00:00']);

    $this->actingAs($fx['penerima'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertForbidden();
});

// ============================================================
// SUCCESSFUL CONFIRMATION & ISOLATION
// ============================================================

test('authorized owner confirms direct delivery goods atomically with UTC timestamp and zero shipment creation or side effects', function () {
    \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse('2026-12-07 02:30:45', 'UTC'));

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events) {
        $events[] = $e;
    });

    $fx = createGoodsReceiptFixture([
        'metode_pengiriman' => 'diantar_langsung',
        'jumlah_barang' => 7,
    ]);

    $initialSubCount = Subscription::count();

    $response = $this->actingAs($fx['penerima'])
        ->from('/mitra/donasi-masuk')
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi");

    $response->assertRedirect('/mitra/donasi-masuk')
        ->assertSessionHas('success', 'Donasi barang berhasil dikonfirmasi!');

    $donation = $fx['donation']->fresh();
    $campaign = $fx['campaign']->fresh();

    expect($donation->status)->toBe('diterima');
    expect($donation->getRawOriginal('tanggal_diterima'))->toBe('2026-12-07 02:30:45');
    expect($campaign->terkumpul_barang)->toBe(27);
    expect((float) $campaign->terkumpul_nominal)->toBe(145000.0);
    expect(Shipment::where('donation_id', $donation->id)->count())->toBe(0);
    expect($events)->toHaveCount(0);
    expect(DB::table('notification_dispatches')->count())->toBe(0);
    expect(DB::table('notification_preferences')->count())->toBe(0);
    expect(Subscription::count())->toBe($initialSubCount);
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});

test('manual and tracked self-shipped donations confirm physical receipt while preserving all shipment columns', function (string $initialShipmentStatus) {
    \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse('2026-12-07 03:00:00', 'UTC'));

    $fx = createGoodsReceiptFixture(
        [
            'metode_pengiriman' => 'dikirim_sendiri',
            'jumlah_barang' => 12,
        ],
        ['terkumpul_barang' => 8],
        [
            'status' => $initialShipmentStatus,
            'tracking_attempt_token' => 'tok-preserve-xyz',
        ]
    );

    $beforeShipment = DB::table('shipments')->where('id', $fx['shipment']->id)->first();

    $this->actingAs($fx['penerima'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertRedirect()
        ->assertSessionHas('success');

    $afterDonation = $fx['donation']->fresh();
    $afterCampaign = $fx['campaign']->fresh();
    $afterShipment = DB::table('shipments')->where('id', $fx['shipment']->id)->first();

    expect($afterDonation->status)->toBe('diterima');
    expect($afterDonation->getRawOriginal('tanggal_diterima'))->toBe('2026-12-07 03:00:00');
    expect($afterCampaign->terkumpul_barang)->toBe(20);
    expect((float) $afterCampaign->terkumpul_nominal)->toBe(145000.0);

    // Every single shipment column must remain byte-for-byte identical
    foreach ([
        'status', 'ekspedisi', 'no_resi', 'estimasi_ongkir', 'berat_gram',
        'layanan_kurir', 'origin_destination_id', 'destination_id',
        'last_tracked_at', 'last_tracking_attempt_at', 'tracking_attempt_token',
        'tracking_failure_count', 'next_tracking_attempt_at', 'recipient_phone_last5',
        'updated_at',
    ] as $col) {
        expect($afterShipment->{$col})->toBe($beforeShipment->{$col});
    }
})->with([
    'dikirim (manual/untracked)' => ['dikirim'],
    'dalam_perjalanan (tracked)' => ['dalam_perjalanan'],
    'diterima (already delivered by courier)' => ['diterima'],
]);

// ============================================================
// IDEMPOTENCY & LEGACY COMPATIBILITY
// ============================================================

test('duplicate sequential confirmation and stale Donation instance preserve original timestamp and never double-credit goods', function () {
    \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse('2026-12-07 04:10:00', 'UTC'));
    $fx = createGoodsReceiptFixture(['jumlah_barang' => 7], ['terkumpul_barang' => 20]);

    // Capture a stale instance BEFORE the first confirmation commits
    $staleDonation = Donation::with('Campaign')->findOrFail($fx['donation']->id);

    $this->actingAs($fx['penerima'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertRedirect()
        ->assertSessionHas('success');

    \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse('2026-12-07 05:25:00', 'UTC'));

    // Second HTTP confirmation
    $this->actingAs($fx['penerima'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertRedirect()
        ->assertSessionHas('info', 'Donasi barang ini sudah dikonfirmasi sebelumnya.');

    // Third confirmation via stale Donation instance directly
    $res = app(DonasiMasukController::class)->konfirmasiDiterima($staleDonation);
    expect($res->getSession()->get('info'))->toBe('Donasi barang ini sudah dikonfirmasi sebelumnya.');

    $fresh = $fx['donation']->fresh();
    expect($fresh->status)->toBe('diterima');
    expect($fresh->getRawOriginal('tanggal_diterima'))->toBe('2026-12-07 04:10:00');
    expect($fx['campaign']->fresh()->terkumpul_barang)->toBe(27);
});

test('existing canonical diterima and legacy terverifikasi goods (including null timestamp) are idempotent and never double-credited or backfilled', function (string $existingStatus, ?string $existingReceivedAt) {
    \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));

    $fx = createGoodsReceiptFixture([
        'status' => $existingStatus,
        'tanggal_diterima' => $existingReceivedAt,
        'jumlah_barang' => 15,
    ], ['terkumpul_barang' => 35]);

    $this->actingAs($fx['penerima'])
        ->put("/mitra/donasi-masuk/{$fx['donation']->id}/konfirmasi")
        ->assertRedirect()
        ->assertSessionHas('info', 'Donasi barang ini sudah dikonfirmasi sebelumnya.');

    $fresh = $fx['donation']->fresh();
    expect($fresh->status)->toBe($existingStatus);
    expect($fresh->getRawOriginal('tanggal_diterima'))->toBe($existingReceivedAt);
    expect($fx['campaign']->fresh()->terkumpul_barang)->toBe(35);
})->with([
    'canonical diterima with timestamp' => ['diterima', '2026-12-01 10:00:00'],
    'legacy terverifikasi with timestamp' => ['terverifikasi', '2026-12-01 10:00:00'],
    'legacy seeded terverifikasi with null timestamp' => ['terverifikasi', null],
]);

// ============================================================
// INVALID STATES, OVERFLOW & ATOMIC ROLLBACK
// ============================================================

test('ineligible status, contradictory pending timestamp, invalid quantity, and unsigned int overflow are rejected without writes', function () {
    $ineligible = createGoodsReceiptFixture(['status' => 'gagal']);
    $this->actingAs($ineligible['penerima'])
        ->put("/mitra/donasi-masuk/{$ineligible['donation']->id}/konfirmasi")
        ->assertStatus(422);
    expect($ineligible['campaign']->fresh()->terkumpul_barang)->toBe(20);

    $contradictory = createGoodsReceiptFixture([
        'status' => 'menunggu_konfirmasi',
        'tanggal_diterima' => '2026-12-01 00:00:00',
    ]);
    $this->actingAs($contradictory['penerima'])
        ->put("/mitra/donasi-masuk/{$contradictory['donation']->id}/konfirmasi")
        ->assertStatus(422);
    expect($contradictory['donation']->fresh()->status)->toBe('menunggu_konfirmasi');
    expect($contradictory['campaign']->fresh()->terkumpul_barang)->toBe(20);

    foreach ([null, 0] as $badQty) {
        $badQtyFx = createGoodsReceiptFixture(['jumlah_barang' => $badQty]);
        $this->actingAs($badQtyFx['penerima'])
            ->put("/mitra/donasi-masuk/{$badQtyFx['donation']->id}/konfirmasi")
            ->assertStatus(422);
        expect($badQtyFx['donation']->fresh()->status)->toBe('menunggu_konfirmasi');
        expect($badQtyFx['campaign']->fresh()->terkumpul_barang)->toBe(20);
    }

    $overflowFx = createGoodsReceiptFixture(
        ['jumlah_barang' => 10],
        ['terkumpul_barang' => GoodsReceiptService::MAX_UNSIGNED_INT - 5]
    );
    $this->actingAs($overflowFx['penerima'])
        ->put("/mitra/donasi-masuk/{$overflowFx['donation']->id}/konfirmasi")
        ->assertStatus(422);
    expect($overflowFx['donation']->fresh()->status)->toBe('menunggu_konfirmasi');
    expect($overflowFx['campaign']->fresh()->terkumpul_barang)->toBe(GoodsReceiptService::MAX_UNSIGNED_INT - 5);
});

test('failure between donation transition and campaign goods increment rolls back atomically with zero partial persistence', function () {
    $fx = createGoodsReceiptFixture(['jumlah_barang' => 9], ['terkumpul_barang' => 20]);

    $armed = true;
    DB::listen(function (QueryExecuted $query) use (&$armed, $fx) {
        if (!$armed) {
            return;
        }
        $normalized = strtolower($query->sql);
        if (str_contains($normalized, 'update `donations`') && in_array($fx['donation']->id, $query->bindings, false)) {
            $armed = false;
            throw new \RuntimeException('Simulated failure between donation update and campaign increment');
        }
    });

    expect(fn () => app(GoodsReceiptService::class)->confirmPhysicalReceipt($fx['donation']->id, $fx['penerima']))
        ->toThrow(\RuntimeException::class, 'Simulated failure between donation update and campaign increment');

    $freshDonation = $fx['donation']->fresh();
    $freshCampaign = $fx['campaign']->fresh();

    expect($freshDonation->status)->toBe('menunggu_konfirmasi');
    expect($freshDonation->getRawOriginal('tanggal_diterima'))->toBeNull();
    expect($freshCampaign->terkumpul_barang)->toBe(20);
});

// ============================================================
// STATUS CONSUMER COMPATIBILITY (NO NEW E7.3/E7.4 UI)
// ============================================================

test('existing recipient dashboard, donatur campaign & riwayat, and admin monitoring remain compatible with both diterima and legacy terverifikasi goods', function () {
    $fxCanonical = createGoodsReceiptFixture([
        'status' => 'diterima',
        'jumlah_barang' => 6,
        'tanggal_diterima' => '2026-12-07 01:00:00',
    ], ['terkumpul_barang' => 16]);

    // Add a legacy terverifikasi goods donation on the same campaign
    Donation::create([
        'campaign_id' => $fxCanonical['campaign']->id,
        'user_id' => $fxCanonical['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fxCanonical['itemCategory']->id,
        'nama_barang' => 'Selimut Lama',
        'jumlah_barang' => 10,
        'satuan_barang' => 'pcs',
        'foto_barang' => 'donations/items/legacy.jpg',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'terverifikasi',
        'tanggal_diterima' => null,
    ]);

    // Recipient dashboard counts sum both diterima (6) + terverifikasi (10) = 16
    $this->actingAs($fxCanonical['penerima'])
        ->get(route('mitra.dashboard'))
        ->assertOk()
        ->assertViewHas('totalBarang', 16);

    // Recipient donasi-masuk renders confirmed state without errors
    $this->actingAs($fxCanonical['penerima'])
        ->get(route('mitra.donasi-masuk'))
        ->assertOk()
        ->assertSee('Diterima')
        ->assertSee('Terkonfirmasi');

    // Donatur campaign page & riwayat page remain compatible
    $this->actingAs($fxCanonical['donatur'])
        ->get(route('donatur.campaign.show', $fxCanonical['campaign']->slug))
        ->assertOk()
        ->assertSee('Selimut Tebal')
        ->assertSee('Selimut Lama');

    $this->actingAs($fxCanonical['donatur'])
        ->get(route('donatur.riwayat'))
        ->assertOk()
        ->assertSee('Diterima secara fisik')
        ->assertSee('Diterima (terverifikasi)');

    // Admin monitoring supports filtering by status=diterima
    $this->actingAs($fxCanonical['admin'])
        ->get(route('admin.monitoring-donasi', ['jenis' => 'barang', 'status' => 'diterima']))
        ->assertOk()
        ->assertSee($fxCanonical['campaign']->judul)
        ->assertSee('Diterima');
});
