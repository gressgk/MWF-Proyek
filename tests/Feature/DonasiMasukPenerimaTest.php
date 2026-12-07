<?php

use App\Events\DonationPaymentVerified;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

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
    \Illuminate\Support\Carbon::setTestNow();
});

function createDonasiMasukActorsAndCampaign(array $campaignOverrides = []): array
{
    $penerimaA = User::factory()->penerima()->create([
        'name' => 'Penerima Utama E73',
        'email' => 'penerima-a-' . Str::random(6) . '@example.test',
        'phone' => '081111110001',
    ]);
    $penerimaB = User::factory()->penerima()->create([
        'name' => 'Penerima Lain E73',
        'email' => 'penerima-b-' . Str::random(6) . '@example.test',
        'phone' => '081111110002',
    ]);
    $donatur = User::factory()->donatur()->create([
        'name' => 'Donatur Terang E73',
        'email' => 'SECRET_DONOR_EMAIL_DO_NOT_EXPOSE@example.test',
        'phone' => '089988776655',
    ]);
    $admin = User::factory()->create([
        'role' => 'admin',
        'status_verifikasi' => null,
        'email' => 'admin-' . Str::random(6) . '@example.test',
    ]);

    $category = Category::create([
        'nama' => 'Kategori E73 ' . Str::random(5),
        'slug' => 'kategori-e73-' . Str::random(6),
        'icon' => 'bi-box',
    ]);

    $itemCategory = ItemCategory::create([
        'nama' => 'Barang E73 ' . Str::random(5),
        'slug' => 'barang-e73-' . Str::random(6),
    ]);

    $campaign = Campaign::create(array_merge([
        'user_id' => $penerimaA->id,
        'category_id' => $category->id,
        'judul' => 'Campaign Penerima A ' . Str::random(4),
        'slug' => 'campaign-e73-' . Str::random(8),
        'deskripsi' => 'Deskripsi campaign E73.',
        'tipe_bantuan' => 'keduanya',
        'target_nominal' => 5000000,
        'terkumpul_nominal' => 145000,
        'target_barang' => 200,
        'satuan_barang' => 'pcs',
        'terkumpul_barang' => 10,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now('UTC')->subDays(7)->toDateString(),
        'tanggal_selesai' => now('UTC')->addDays(20)->toDateString(),
        'status' => 'aktif',
    ], $campaignOverrides));

    return compact('penerimaA', 'penerimaB', 'donatur', 'admin', 'category', 'itemCategory', 'campaign');
}

// ============================================================
// AUTHORIZATION, OWNERSHIP & SOFT DELETES
// ============================================================

test('unauthenticated user, donatur, and admin are blocked while authorized recipient sees only own campaigns', function () {
    $fx = createDonasiMasukActorsAndCampaign();

    $otherCampaign = Campaign::create([
        'user_id' => $fx['penerimaB']->id,
        'category_id' => $fx['category']->id,
        'judul' => 'Campaign Rahasia Penerima B',
        'slug' => 'campaign-b-' . Str::random(8),
        'deskripsi' => 'Campaign milik penerima B.',
        'tipe_bantuan' => 'keduanya',
        'target_nominal' => 1000000,
        'terkumpul_nominal' => 0,
        'target_barang' => 50,
        'satuan_barang' => 'pcs',
        'terkumpul_barang' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now('UTC')->subDays(3)->toDateString(),
        'tanggal_selesai' => now('UTC')->addDays(10)->toDateString(),
        'status' => 'aktif',
    ]);

    $ownDonation = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Selimut Milik A',
        'jumlah_barang' => 5,
        'satuan_barang' => 'pcs',
        'foto_barang' => 'donations/items/a.jpg',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
    ]);

    $otherDonation = Donation::create([
        'campaign_id' => $otherCampaign->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Tenda Rahasia Milik B',
        'jumlah_barang' => 9,
        'satuan_barang' => 'unit',
        'foto_barang' => 'donations/items/b.jpg',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
    ]);

    $this->get(route('mitra.donasi-masuk'))->assertRedirect(route('login'));
    $this->actingAs($fx['donatur'])->get(route('mitra.donasi-masuk'))->assertForbidden();
    $this->actingAs($fx['admin'])->get(route('mitra.donasi-masuk'))->assertForbidden();

    // Query parameter tampering cannot expand listing scope
    $res = $this->actingAs($fx['penerimaA'])->get(route('mitra.donasi-masuk', [
        'user_id' => $fx['penerimaB']->id,
        'campaign_id' => $otherCampaign->id,
        'donation_id' => $otherDonation->id,
    ]));

    $res->assertOk()
        ->assertSee('Selimut Milik A')
        ->assertDontSee('Campaign Rahasia Penerima B')
        ->assertDontSee('Tenda Rahasia Milik B');
});

test('soft-deleted donations and soft-deleted campaigns are excluded from donasi masuk listing', function () {
    $fx = createDonasiMasukActorsAndCampaign();

    $visibleDonation = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'uang',
        'is_anonim' => false,
        'nominal' => 50000,
        'order_id' => 'WECARE-VISIBLE-' . Str::random(6),
        'status' => 'terverifikasi',
    ]);

    $deletedDonation = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Barang Soft Deleted',
        'jumlah_barang' => 3,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
    ]);
    $deletedDonation->delete();

    $deletedCampaign = Campaign::create([
        'user_id' => $fx['penerimaA']->id,
        'category_id' => $fx['category']->id,
        'judul' => 'Campaign Terhapus E73',
        'slug' => 'campaign-del-' . Str::random(6),
        'deskripsi' => 'Campaign terhapus.',
        'tipe_bantuan' => 'barang',
        'target_barang' => 10,
        'satuan_barang' => 'pcs',
        'terkumpul_barang' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now('UTC')->subDays(2)->toDateString(),
        'tanggal_selesai' => now('UTC')->addDays(10)->toDateString(),
        'status' => 'aktif',
    ]);
    Donation::create([
        'campaign_id' => $deletedCampaign->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Barang Dari Campaign Terhapus',
        'jumlah_barang' => 4,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
    ]);
    $deletedCampaign->delete();

    $this->actingAs($fx['penerimaA'])
        ->get(route('mitra.donasi-masuk'))
        ->assertOk()
        ->assertSee('Rp50.000')
        ->assertDontSee('Barang Soft Deleted')
        ->assertDontSee('Campaign Terhapus E73')
        ->assertDontSee('Barang Dari Campaign Terhapus');
});

// ============================================================
// DONOR IDENTITY, PRIVACY & XSS ESCAPING
// ============================================================

test('displays internal donor identity with public anonymity label on recipient page while keeping public campaign anonymous and sensitive fields absent', function () {
    $fx = createDonasiMasukActorsAndCampaign([
        'judul' => 'Campaign <script>alert("xss-camp")</script>',
    ]);

    $anonDonatur = User::factory()->donatur()->create([
        'name' => 'Rina Internal Anonim',
        'email' => 'SECRET_ANON_EMAIL_SENTINEL@example.test',
        'phone' => '087700112233',
    ]);

    $softDeletedDonatur = User::factory()->donatur()->create([
        'name' => 'Donatur Terhapus',
        'email' => 'deleted-donor@example.test',
    ]);
    $softDeletedDonatur->delete();

    $moneyDonation = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $anonDonatur->id,
        'jenis' => 'uang',
        'is_anonim' => true,
        'nominal' => 75000,
        'order_id' => 'SENSITIVE_ORDER_ID_XYZ',
        'snap_token' => 'SENSITIVE_SNAP_TOKEN_XYZ',
        'snap_redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/SENSITIVE_URL',
        'idempotency_key' => 'SENSITIVE_IDEM_KEY_XYZ',
        'status' => 'terverifikasi',
    ]);

    $goodsDonation = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => '<b>Jaket Hangat</b>',
        'jumlah_barang' => 4,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);

    Shipment::create([
        'donation_id' => $goodsDonation->id,
        'ekspedisi' => '<img src=x onerror=alert(1)>JNE',
        'no_resi' => 'SYNTH-RESI-001',
        'status' => 'dikirim',
        'recipient_phone_last5' => '98765',
        'tracking_attempt_token' => 'SENSITIVE_TRACKING_ATTEMPT_TOKEN_999',
    ]);

    // Soft-deleted donor relation returns null cleanly
    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $softDeletedDonatur->id,
        'jenis' => 'uang',
        'is_anonim' => false,
        'nominal' => 25000,
        'order_id' => 'ORDER_DELETED_DONOR_1',
        'status' => 'menunggu_pembayaran',
    ]);

    $res = $this->actingAs($fx['penerimaA'])->get(route('mitra.donasi-masuk'));
    $res->assertOk();
    $html = $res->getContent();

    // Internal recipient identity per #203 + PDF §6.1
    expect($html)->toContain('Rina Internal Anonim');
    expect($html)->toContain('Anonim untuk publik');
    expect($html)->toContain('Donatur Terang E73');

    // Escaped HTML payloads (never rendered raw)
    expect($html)->not->toContain('<script>alert("xss-camp")</script>');
    expect($html)->toContain('&lt;script&gt;alert(&quot;xss-camp&quot;)&lt;/script&gt;');
    expect($html)->not->toContain('<b>Jaket Hangat</b>');
    expect($html)->toContain('&lt;b&gt;Jaket Hangat&lt;/b&gt;');
    expect($html)->not->toContain('<img src=x onerror=alert(1)>');

    // Sensitive personal/payment/tracking secrets strictly absent
    foreach ([
        'SECRET_ANON_EMAIL_SENTINEL@example.test',
        'SECRET_DONOR_EMAIL_DO_NOT_EXPOSE@example.test',
        '087700112233',
        '089988776655',
        '98765',
        'SENSITIVE_TRACKING_ATTEMPT_TOKEN_999',
        'SENSITIVE_SNAP_TOKEN_XYZ',
        'SENSITIVE_URL',
        'SENSITIVE_IDEM_KEY_XYZ',
        'SENSITIVE_ORDER_ID_XYZ',
    ] as $forbidden) {
        expect($html)->not->toContain($forbidden);
    }

    // Public campaign page still preserves public anonymity ('Donatur Anonim')
    $publicHtml = $this->get(route('donatur.campaign.show', $fx['campaign']->slug))
        ->assertOk()
        ->getContent();
    expect($publicHtml)->toContain('Donatur Anonim');
    expect($publicHtml)->not->toContain('Rina Internal Anonim');
});

// ============================================================
// LISTING, EMPTY STATE & PAGINATION
// ============================================================

test('renders empty state when recipient has no incoming donations', function () {
    $fx = createDonasiMasukActorsAndCampaign();

    $this->actingAs($fx['penerimaA'])
        ->get(route('mitra.donasi-masuk'))
        ->assertOk()
        ->assertSee('Belum ada donasi masuk.');
});

test('paginates more than ten recipient-owned donations in latest order without leaking other recipients on later pages', function () {
    $fx = createDonasiMasukActorsAndCampaign();

    $otherCampaign = Campaign::create([
        'user_id' => $fx['penerimaB']->id,
        'category_id' => $fx['category']->id,
        'judul' => 'Campaign Milik B Pagination',
        'slug' => 'camp-b-pag-' . Str::random(6),
        'deskripsi' => 'Campaign B',
        'tipe_bantuan' => 'barang',
        'target_barang' => 10,
        'satuan_barang' => 'pcs',
        'terkumpul_barang' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now('UTC')->subDays(2)->toDateString(),
        'tanggal_selesai' => now('UTC')->addDays(10)->toDateString(),
        'status' => 'aktif',
    ]);
    Donation::create([
        'campaign_id' => $otherCampaign->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Barang Rahasia B Halaman 2',
        'jumlah_barang' => 1,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
    ]);

    for ($i = 1; $i <= 12; $i++) {
        $d = Donation::create([
            'campaign_id' => $fx['campaign']->id,
            'user_id' => $fx['donatur']->id,
            'jenis' => 'barang',
            'is_anonim' => false,
            'item_category_id' => $fx['itemCategory']->id,
            'nama_barang' => sprintf('ItemUrut-%02d', $i),
            'jumlah_barang' => $i,
            'satuan_barang' => 'pcs',
            'metode_pengiriman' => 'diantar_langsung',
            'status' => 'menunggu_konfirmasi',
        ]);
        DB::table('donations')
            ->where('id', $d->id)
            ->update(['created_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')->addMinutes($i)]);
    }

    $page1 = $this->actingAs($fx['penerimaA'])
        ->get(route('mitra.donasi-masuk'))
        ->assertOk()
        ->getContent();

    expect($page1)->toContain('ItemUrut-12');
    expect($page1)->toContain('ItemUrut-03');
    expect($page1)->not->toContain('ItemUrut-02');
    expect($page1)->not->toContain('Barang Rahasia B Halaman 2');

    $page2 = $this->actingAs($fx['penerimaA'])
        ->get(route('mitra.donasi-masuk', ['page' => 2]))
        ->assertOk()
        ->getContent();

    expect($page2)->toContain('ItemUrut-02');
    expect($page2)->toContain('ItemUrut-01');
    expect($page2)->not->toContain('ItemUrut-12');
    expect($page2)->not->toContain('Barang Rahasia B Halaman 2');
});

// ============================================================
// SHIPMENT & RECEIPT PRESENTATION + WIB TIMESTAMPS
// ============================================================

test('renders money, direct delivery, manual and quoted self-shipping, missing shipment fallback, and WIB timestamps accurately', function () {
    $fx = createDonasiMasukActorsAndCampaign();

    // 1. Money verified + recurring, pending, failed
    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'uang',
        'is_anonim' => false,
        'nominal' => 150000,
        'is_recurring' => true,
        'frequency' => 'bulanan',
        'order_id' => 'ORD-M1',
        'status' => 'terverifikasi',
    ]);
    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'uang',
        'is_anonim' => false,
        'nominal' => 50000,
        'order_id' => 'ORD-M2',
        'status' => 'menunggu_pembayaran',
    ]);
    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'uang',
        'is_anonim' => false,
        'nominal' => 25000,
        'order_id' => 'ORD-M3',
        'status' => 'gagal',
    ]);

    // 2. Direct delivery pending
    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Paket Langsung',
        'jumlah_barang' => 3,
        'satuan_barang' => 'dus',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
    ]);

    // 3. Manual self-shipped pending with carrier 'diterima' (receipt still pending!) and no last_tracked_at
    $manualCarrierDelivered = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Alat Sekolah Manual',
        'jumlah_barang' => 5,
        'satuan_barang' => 'paket',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);
    Shipment::create([
        'donation_id' => $manualCarrierDelivered->id,
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'SYNTH-MANUAL-001',
        'status' => 'diterima',
        'last_tracked_at' => null,
        'last_tracking_attempt_at' => CarbonImmutable::parse('2026-12-06 01:00:00', 'UTC'),
    ]);

    // 4. Quoted self-shipped confirmed 'diterima' with shipment still 'dikirim' + UTC timestamps -> WIB
    $quotedConfirmed = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Obat P3K Quoted',
        'jumlah_barang' => 8,
        'satuan_barang' => 'kotak',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'diterima',
        'tanggal_diterima' => '2026-12-07 03:15:00',
    ]);
    Shipment::create([
        'donation_id' => $quotedConfirmed->id,
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-QUOTED-002',
        'origin_destination_id' => 101,
        'destination_id' => 202,
        'berat_gram' => 1500,
        'layanan_kurir' => 'REG',
        'estimasi_ongkir' => 22000,
        'status' => 'dikirim',
        'last_tracked_at' => CarbonImmutable::parse('2026-12-07 01:30:00', 'UTC'),
    ]);

    // 5. Legacy terverifikasi goods with null tanggal_diterima
    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Selimut Legacy NullTs',
        'jumlah_barang' => 10,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'terverifikasi',
        'tanggal_diterima' => null,
    ]);

    // 6. Self-shipped with missing Shipment row + unknown/null legacy method
    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Barang Tanpa Shipment',
        'jumlah_barang' => 2,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);
    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Barang Metode Null',
        'jumlah_barang' => 1,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => null,
        'status' => 'menunggu_konfirmasi',
    ]);

    $html = $this->actingAs($fx['penerimaA'])
        ->get(route('mitra.donasi-masuk'))
        ->assertOk()
        ->getContent();

    // Money checks
    expect($html)->toContain('Rp150.000');
    expect($html)->toContain('Donasi rutin · Bulanan');
    expect($html)->toContain('Pembayaran terverifikasi');
    expect($html)->toContain('Menunggu pembayaran');
    expect($html)->toContain('Pembayaran gagal');

    // Direct / Manual / Quoted / Fallback checks
    expect($html)->toContain('Metode: Diantar langsung');
    expect($html)->toContain('Metode: Dikirim sendiri (manual)');
    expect($html)->toContain('SYNTH-MANUAL-001');
    expect($html)->toContain('Diterima menurut ekspedisi');
    expect($html)->toContain('Belum ada pembaruan tracking otomatis.');

    expect($html)->toContain('Metode: Dikirim sendiri (dengan estimasi ongkir)');
    expect($html)->toContain('Layanan: REG');
    expect($html)->toContain('Berat: 1.500 gram');
    expect($html)->toContain('Estimasi ongkir: Rp22.000');
    expect($html)->toContain('Status pengiriman: Dikirim');
    expect($html)->toContain('Pembaruan tracking terakhir: 07 Des 2026, 08.30 WIB');
    expect($html)->toContain('Diterima: 07 Des 2026, 10.15 WIB');

    expect($html)->toContain('Tanggal penerimaan tidak tercatat.');
    expect($html)->toContain('Data pengiriman belum tersedia.');
    expect($html)->toContain('Metode pengiriman tidak tercatat.');

    // Does NOT substitute last_tracking_attempt_at (06 Des 2026, 08.00 WIB) for last_tracked_at
    expect($html)->not->toContain('06 Des 2026, 08.00 WIB');
});

test('contradictory pending goods with timestamp hides confirmation button and money donations never show confirm button', function () {
    $fx = createDonasiMasukActorsAndCampaign();

    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'uang',
        'is_anonim' => false,
        'nominal' => 100000,
        'order_id' => 'ORD-NO-BTN',
        'status' => 'terverifikasi',
    ]);

    Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Barang Kontradiktif',
        'jumlah_barang' => 3,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'diantar_langsung',
        'status' => 'menunggu_konfirmasi',
        'tanggal_diterima' => '2026-12-06 05:00:00',
    ]);

    $html = $this->actingAs($fx['penerimaA'])
        ->get(route('mitra.donasi-masuk'))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('Data konfirmasi perlu diperiksa.');
    expect($html)->toContain('Tidak dapat dikonfirmasi');
    expect($html)->not->toContain('Konfirmasi Diterima');
    expect($html)->not->toContain('Terkonfirmasi');
});

// ============================================================
// CONFIRMATION FORM, FLASH FEEDBACK & E7.2 INTEGRATION
// ============================================================

test('confirmation form submits PUT to exact endpoint, renders success and info feedback, updates WIB view, and preserves shipment, timestamp, and financial isolation', function () {
    \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse('2026-12-07 04:20:00', 'UTC'));

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events) {
        $events[] = $e;
    });

    $fx = createDonasiMasukActorsAndCampaign(['terkumpul_barang' => 10, 'terkumpul_nominal' => 145000]);

    $goods = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $fx['itemCategory']->id,
        'nama_barang' => 'Matras Darurat',
        'jumlah_barang' => 6,
        'satuan_barang' => 'pcs',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);
    $shipment = Shipment::create([
        'donation_id' => $goods->id,
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-E73-FEEDBACK',
        'status' => 'dalam_perjalanan',
    ]);

    $initialPage = $this->actingAs($fx['penerimaA'])
        ->get(route('mitra.donasi-masuk'))
        ->assertOk()
        ->getContent();

    expect($initialPage)->toContain('action="' . url('mitra/donasi-masuk/' . $goods->id . '/konfirmasi') . '"');
    expect($initialPage)->toContain('<input type="hidden" name="_method" value="PUT">');
    expect($initialPage)->toContain('Konfirmasi Diterima');

    // First confirmation
    $res1 = $this->actingAs($fx['penerimaA'])
        ->from(route('mitra.donasi-masuk'))
        ->followingRedirects()
        ->put("/mitra/donasi-masuk/{$goods->id}/konfirmasi");

    $res1->assertOk();
    $html1 = $res1->getContent();
    expect($html1)->toContain('Donasi barang berhasil dikonfirmasi!');
    expect($html1)->toContain('Diterima: 07 Des 2026, 11.20 WIB');
    expect($html1)->toContain('Terkonfirmasi');
    expect($html1)->toContain('Dalam perjalanan');
    expect($html1)->not->toContain('Konfirmasi Diterima');

    // Duplicate confirmation at later time
    \Illuminate\Support\Carbon::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $res2 = $this->actingAs($fx['penerimaA'])
        ->from(route('mitra.donasi-masuk'))
        ->followingRedirects()
        ->put("/mitra/donasi-masuk/{$goods->id}/konfirmasi");

    $res2->assertOk();
    $html2 = $res2->getContent();
    expect($html2)->toContain('Donasi barang ini sudah dikonfirmasi sebelumnya.');
    expect($html2)->toContain('Diterima: 07 Des 2026, 11.20 WIB');
    expect($html2)->not->toContain('13.00 WIB');

    expect($fx['campaign']->fresh()->terkumpul_barang)->toBe(16);
    expect((float) $fx['campaign']->fresh()->terkumpul_nominal)->toBe(145000.0);
    expect($goods->fresh()->getRawOriginal('tanggal_diterima'))->toBe('2026-12-07 04:20:00');
    expect($shipment->fresh()->status)->toBe('dalam_perjalanan');
    expect($events)->toHaveCount(0);
    Queue::assertNothingPushed();
    Mail::assertNothingSent();
    Notification::assertNothingSent();
    Http::assertNothingSent();
});
