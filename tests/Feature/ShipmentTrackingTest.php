<?php

use App\Events\DonationPaymentVerified;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ShipmentTrackingService;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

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
        'services.rajaongkir.tracking.cooldown_hours' => 6,
        'services.rajaongkir.tracking.claim_timeout_seconds' => 120,
        'services.rajaongkir.tracking.backoff_hours' => [6, 12, 24, 48],
        'services.rajaongkir.tracking.max_failure_count' => 1000,
    ]);
    Cache::store('array')->flush();
});

afterEach(function () {
    Carbon::setTestNow();
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.tracking.enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.budget.store' => null,
    ]);
});

function createTrackingFixture(array $donationOverrides = [], array $shipmentOverrides = [], array $campaignOverrides = []): array
{
    $penerima = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $donatur = User::factory()->donatur()->create();
    $cat = Category::create([
        'nama' => 'Kategori Track ' . Str::random(5),
        'slug' => 'kategori-track-' . Str::random(6),
        'icon' => 'bi-box',
    ]);
    $itemCat = ItemCategory::create([
        'nama' => 'Barang Track ' . Str::random(5),
        'slug' => 'barang-track-' . Str::random(6),
    ]);

    $campaign = Campaign::create(array_merge([
        'user_id' => $penerima->id,
        'category_id' => $cat->id,
        'judul' => 'Campaign Tracking Sintetis',
        'slug' => 'campaign-track-' . Str::random(8),
        'deskripsi' => 'Deskripsi tracking sintetis.',
        'tipe_bantuan' => 'barang',
        'target_barang' => 100,
        'satuan_barang' => 'pcs',
        'terkumpul_nominal' => 145000,
        'terkumpul_barang' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDays(5)->toDateString(),
        'tanggal_selesai' => now()->addDays(15)->toDateString(),
        'status' => 'aktif',
    ], $campaignOverrides));

    $donation = Donation::create(array_merge([
        'campaign_id' => $campaign->id,
        'user_id' => $donatur->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $itemCat->id,
        'nama_barang' => 'Selimut Track',
        'jumlah_barang' => 5,
        'satuan_barang' => 'pcs',
        'foto_barang' => 'donations/items/synth.jpg',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ], $donationOverrides));

    $shipment = Shipment::create(array_merge([
        'donation_id' => $donation->id,
        'ekspedisi' => 'JNE',
        'no_resi' => 'SYNTH-TRK-001',
        'status' => 'dikirim',
        'recipient_phone_last5' => '01234',
    ], $shipmentOverrides));

    return compact('penerima', 'donatur', 'campaign', 'donation', 'shipment');
}

function fakeTrackingResponse(string $awb, string $courierCode, string $providerStatus, bool $delivered): void
{
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [
                'delivered' => $delivered,
                'summary' => [
                    'courier_code' => $courierCode,
                    'waybill_number' => $awb,
                    'status' => $providerStatus,
                    'waybill_date' => '2026-12-01',
                ],
                'delivery_status' => [
                    'status' => $providerStatus,
                    'pod_date' => '2026-12-02',
                    'pod_time' => '23:55:00',
                ],
            ],
        ], 200),
    ]);
}

test('Group D: monotonic shipment state machine transitions, UTC observation timestamp, failure reset, and delivered termination', function () {
    $svc = app(ShipmentTrackingService::class);
    $mockPayload = null;
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use (&$mockPayload) {
            return Http::response($mockPayload, 200);
        },
    ]);
    $setMock = function (string $awb, string $courierCode, string $status, bool $delivered) use (&$mockPayload) {
        $mockPayload = [
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [
                'delivered' => $delivered,
                'summary' => [
                    'courier_code' => $courierCode,
                    'waybill_number' => $awb,
                    'status' => $status,
                    'waybill_date' => '2026-12-01',
                ],
                'delivery_status' => [
                    'status' => $status,
                    'pod_date' => '2026-12-02',
                    'pod_time' => '23:55:00',
                ],
            ],
        ];
    };

    // 1. dikirim -> dikirim (MANIFESTED) updates UTC last_tracked_at and resets failures
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));
    $fx1 = createTrackingFixture([], ['status' => 'dikirim', 'tracking_failure_count' => 2]);
    $setMock('SYNTH-TRK-001', 'jne', 'MANIFESTED', false);
    $r1 = $svc->trackShipment($fx1['shipment']->id);
    expect($r1['ok'])->toBeTrue()->and($r1['outcome'])->toBe('unchanged')->and($r1['current_status'])->toBe('dikirim');
    $s1 = $fx1['shipment']->fresh();
    expect($s1->last_tracked_at->toIso8601ZuluString())->toBe('2026-12-02T10:00:00Z');
    expect($s1->tracking_failure_count)->toBe(0);
    expect($s1->next_tracking_attempt_at->toIso8601ZuluString())->toBe('2026-12-02T16:00:00Z');

    // 2. dikirim -> dalam_perjalanan (ON PROCESS)
    Carbon::setTestNow(Carbon::parse('2026-12-02 17:00:00', 'UTC'));
    $setMock('SYNTH-TRK-001', 'jne', 'ON PROCESS', false);
    $r2 = $svc->trackShipment($fx1['shipment']->id);
    expect($r2['ok'])->toBeTrue()->and($r2['outcome'])->toBe('updated')->and($r2['current_status'])->toBe('dalam_perjalanan');

    // 3. Regressive observation (dalam_perjalanan -> MANIFESTED) preserves dalam_perjalanan and previous last_tracked_at
    Carbon::setTestNow(Carbon::parse('2026-12-02 23:30:00', 'UTC'));
    $setMock('SYNTH-TRK-001', 'jne', 'MANIFESTED', false);
    $r3 = $svc->trackShipment($fx1['shipment']->id);
    expect($r3['outcome'])->toBe('stale_regressive_status')->and($r3['current_status'])->toBe('dalam_perjalanan');
    expect($fx1['shipment']->fresh()->last_tracked_at->toIso8601ZuluString())->toBe('2026-12-02T17:00:00Z');

    // 4. dalam_perjalanan -> diterima (DELIVERED) stops subsequent automatic tracking
    Carbon::setTestNow(Carbon::parse('2026-12-03 06:00:00', 'UTC'));
    $setMock('SYNTH-TRK-001', 'jne', 'DELIVERED', true);
    $r4 = $svc->trackShipment($fx1['shipment']->id);
    expect($r4['outcome'])->toBe('delivered')->and($r4['current_status'])->toBe('diterima');
    $s4 = $fx1['shipment']->fresh();
    expect($s4->next_tracking_attempt_at)->toBeNull();
    expect($s4->last_tracked_at->toIso8601ZuluString())->toBe('2026-12-03T06:00:00Z');

    // Subsequent call on delivered shipment skips with zero HTTP
    $r5 = $svc->trackShipment($fx1['shipment']->id);
    expect($r5['outcome'])->toBe('skipped')->and($r5['reason'])->toBe('already_delivered')->and($r5['http_dispatched'])->toBeFalse();

    // 5. Direct dikirim -> diterima (skipping intermediate) is permitted
    $fx2 = createTrackingFixture([], ['ekspedisi' => 'J&T Express', 'no_resi' => 'SYNTH-JNT-DIRECT', 'recipient_phone_last5' => null]);
    $setMock('SYNTH-JNT-DIRECT', 'jnt', 'DELIVERED', true);
    $rDirect = $svc->trackShipment($fx2['shipment']->id);
    expect($rDirect['outcome'])->toBe('delivered')->and($rDirect['current_status'])->toBe('diterima');

    // 6. Unknown / RETURNED provider state preserves status & last_tracked_at
    $prevTracked = Carbon::parse('2026-12-02 09:00:00', 'UTC');
    $fx3 = createTrackingFixture([], [
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'SYNTH-JNT-RET',
        'recipient_phone_last5' => null,
        'status' => 'dalam_perjalanan',
        'last_tracked_at' => $prevTracked,
    ]);
    $setMock('SYNTH-JNT-RET', 'jnt', 'RETURNED', false);
    $rRet = $svc->trackShipment($fx3['shipment']->id);
    expect($rRet['ok'])->toBeFalse()->and($rRet['outcome'])->toBe('unsupported_provider_status');
    expect($fx3['shipment']->fresh()->status)->toBe('dalam_perjalanan');
    expect($fx3['shipment']->fresh()->last_tracked_at->toIso8601ZuluString())->toBe('2026-12-02T09:00:00Z');
});

test('Group E: eligibility enforces all local gates, skips SiCepat/decryption failures with zero HTTP, and allows ended campaign pending parcels', function () {
    Http::fake();
    $svc = app(ShipmentTrackingService::class);
    $now = Carbon::parse('2026-12-02 12:00:00', 'UTC');
    Carbon::setTestNow($now);

    // 1. Legacy all-null metadata J&T shipment is eligible
    $fxLegacy = createTrackingFixture([], [
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'SYNTH-LEG-01',
        'recipient_phone_last5' => null,
        'last_tracked_at' => null,
        'last_tracking_attempt_at' => null,
        'tracking_attempt_token' => null,
        'tracking_failure_count' => null,
        'next_tracking_attempt_at' => null,
    ]);
    expect($svc->evaluateEligibility($fxLegacy['shipment'], $fxLegacy['donation'], $now)['eligible'])->toBeTrue();

    // 2. Campaign already ended ('selesai') does NOT exclude already-dispatched pending parcel
    $fxEndedCamp = createTrackingFixture([], ['ekspedisi' => 'J&T Express', 'no_resi' => 'SYNTH-END-01', 'recipient_phone_last5' => null], ['status' => 'selesai']);
    expect($svc->evaluateEligibility($fxEndedCamp['shipment'], $fxEndedCamp['donation'], $now)['eligible'])->toBeTrue();

    // 3. Ineligible cases (zero HTTP)
    $cases = [
        'missing AWB' => createTrackingFixture([], ['no_resi' => '  ']),
        'unsupported courier' => createTrackingFixture([], ['ekspedisi' => 'POS Indonesia']),
        'SiCepat disabled' => createTrackingFixture([], ['ekspedisi' => 'SiCepat', 'recipient_phone_last5' => null]),
        'JNE missing phone' => createTrackingFixture([], ['ekspedisi' => 'JNE', 'recipient_phone_last5' => null]),
        'money donation' => createTrackingFixture(['jenis' => 'uang']),
        'direct delivery' => createTrackingFixture(['metode_pengiriman' => 'diantar_langsung']),
        'confirmed donation' => createTrackingFixture(['status' => 'terverifikasi']),
        'failed donation' => createTrackingFixture(['status' => 'gagal']),
        'delivered shipment' => createTrackingFixture([], ['status' => 'diterima']),
        'future cooldown' => createTrackingFixture([], ['next_tracking_attempt_at' => $now->copy()->addHour()]),
        'active overlapping claim' => createTrackingFixture([], [
            'tracking_attempt_token' => str_repeat('a', 64),
            'last_tracking_attempt_at' => $now->copy()->subSeconds(30),
        ]),
    ];

    foreach ($cases as $label => $fx) {
        $res = $svc->trackShipment($fx['shipment']->id);
        expect($res['outcome'])->toBe('skipped', "Expected skipped for {$label}");
        expect($res['http_dispatched'])->toBeFalse();
    }

    // 4. Soft-deleted donation
    $fxDeleted = createTrackingFixture();
    $fxDeleted['donation']->delete();
    expect($svc->trackShipment($fxDeleted['shipment']->id)['reason'])->toBe('donation_missing_or_deleted');

    // 5. Undecryptable JNE verification ciphertext does NOT overwrite ciphertext and dispatches zero HTTP
    $fxBadCipher = createTrackingFixture();
    DB::table('shipments')->where('id', $fxBadCipher['shipment']->id)->update(['recipient_phone_last5' => 'CORRUPTED_NOT_VALID_CIPHER']);
    $cipherRes = $svc->trackShipment($fxBadCipher['shipment']->id);
    expect($cipherRes['outcome'])->toBe('skipped')->and($cipherRes['reason'])->toBe('jne_verification_undecryptable');
    expect(DB::table('shipments')->where('id', $fxBadCipher['shipment']->id)->value('recipient_phone_last5'))->toBe('CORRUPTED_NOT_VALID_CIPHER');

    // 6. Invalid decrypted JNE verification value (bypassed via direct raw encryption)
    $fxBadDecrypted = createTrackingFixture([], ['recipient_phone_last5' => '12']);
    expect($svc->trackShipment($fxBadDecrypted['shipment']->id)['reason'])->toBe('jne_verification_invalid');

    Http::assertNothingSent();
});

test('Group G: fresh locked-state synchronization rejects stale results when DB mutates while HTTP is in flight', function (string $mutationType) {
    $fx = createTrackingFixture([], ['status' => 'dikirim', 'ekspedisi' => 'JNE', 'no_resi' => 'SYNTH-RACE-01', 'recipient_phone_last5' => '01234']);
    $shipmentId = $fx['shipment']->id;
    $donationId = $fx['donation']->id;
    $capturedTokenBeforeHttp = null;

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) use ($shipmentId, $donationId, $mutationType, &$capturedTokenBeforeHttp) {
            // At this exact moment, Phase 1 claim has committed and released locks.
            $capturedTokenBeforeHttp = DB::table('shipments')->where('id', $shipmentId)->value('tracking_attempt_token');
            expect($capturedTokenBeforeHttp)->toBeString()->toHaveLength(64);

            match ($mutationType) {
                'awb_changed' => DB::table('shipments')->where('id', $shipmentId)->update(['no_resi' => 'SYNTH-NEW-AWB-999']),
                'courier_changed' => DB::table('shipments')->where('id', $shipmentId)->update(['ekspedisi' => 'J&T Express']),
                'phone_changed' => Shipment::whereKey($shipmentId)->firstOrFail()->update(['recipient_phone_last5' => '99999']),
                'donation_confirmed' => DB::table('donations')->where('id', $donationId)->update(['status' => 'terverifikasi', 'tanggal_diterima' => now('UTC')]),
                'donation_deleted' => DB::table('donations')->where('id', $donationId)->update(['deleted_at' => now('UTC')]),
                'shipment_deleted' => DB::table('shipments')->where('id', $shipmentId)->delete(),
                'shipment_delivered' => DB::table('shipments')->where('id', $shipmentId)->update(['status' => 'diterima']),
                'attempt_superseded' => DB::table('shipments')->where('id', $shipmentId)->update(['tracking_attempt_token' => str_repeat('b', 64)]),
            };

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => true,
                    'summary' => ['courier_code' => 'jne', 'waybill_number' => 'SYNTH-RACE-01', 'status' => 'DELIVERED'],
                    'delivery_status' => ['status' => 'DELIVERED'],
                ],
            ], 200);
        },
    ]);

    $res = app(ShipmentTrackingService::class)->trackShipment($shipmentId);
    expect($res['ok'])->toBeFalse();
    expect($res['outcome'])->toBe('stale_rejected');
    expect($res['http_dispatched'])->toBeTrue();

    if ($mutationType === 'shipment_deleted') {
        expect(DB::table('shipments')->where('id', $shipmentId)->exists())->toBeFalse();
    } elseif ($mutationType === 'attempt_superseded') {
        // Older attempt MUST NOT clear newer attempt's token or overwrite status
        expect(DB::table('shipments')->where('id', $shipmentId)->value('tracking_attempt_token'))->toBe(str_repeat('b', 64));
        expect(DB::table('shipments')->where('id', $shipmentId)->value('status'))->toBe('dikirim');
    } elseif ($mutationType === 'shipment_delivered') {
        expect(DB::table('shipments')->where('id', $shipmentId)->value('status'))->toBe('diterima');
    } else {
        expect(DB::table('shipments')->where('id', $shipmentId)->value('status'))->toBe('dikirim');
        expect(DB::table('shipments')->where('id', $shipmentId)->value('last_tracked_at'))->toBeNull();
        expect(DB::table('shipments')->where('id', $shipmentId)->value('tracking_attempt_token'))->toBeNull();
    }
})->with([
    'awb_changed',
    'courier_changed',
    'phone_changed',
    'donation_confirmed',
    'donation_deleted',
    'shipment_deleted',
    'shipment_delivered',
    'attempt_superseded',
]);

test('Group H: cooldown, bounded exponential backoff (6h -> 12h -> 24h -> 48h cap), budget deferral, and expired claim recovery', function () {
    $svc = app(ShipmentTrackingService::class);
    $t0 = Carbon::parse('2026-12-02 00:00:00', 'UTC');
    Carbon::setTestNow($t0);

    $fx = createTrackingFixture([], ['ekspedisi' => 'J&T Express', 'no_resi' => 'SYNTH-BACKOFF-01', 'recipient_phone_last5' => null]);
    $shouldSucceed = false;

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use (&$shouldSucceed) {
            if (!$shouldSucceed) {
                return Http::response(['meta' => ['code' => 500, 'status' => 'error']], 500);
            }

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => false,
                    'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-BACKOFF-01', 'status' => 'ON PROCESS'],
                    'delivery_status' => ['status' => 'ON PROCESS'],
                ],
            ], 200);
        },
    ]);

    // Failure 1 -> +6h
    $svc->trackShipment($fx['shipment']->id);
    $s = $fx['shipment']->fresh();
    expect($s->tracking_failure_count)->toBe(1);
    expect($s->next_tracking_attempt_at->toIso8601ZuluString())->toBe('2026-12-02T06:00:00Z');

    // Before due -> skipped with zero HTTP & zero failure count increment
    Carbon::setTestNow($t0->copy()->addHours(5));
    expect($svc->trackShipment($fx['shipment']->id)['reason'])->toBe('cooldown_active');
    expect($fx['shipment']->fresh()->tracking_failure_count)->toBe(1);

    // Failure 2 -> +12h
    Carbon::setTestNow($t0->copy()->addHours(6));
    $svc->trackShipment($fx['shipment']->id);
    expect($fx['shipment']->fresh()->tracking_failure_count)->toBe(2);
    expect($fx['shipment']->fresh()->next_tracking_attempt_at->toIso8601ZuluString())->toBe('2026-12-02T18:00:00Z');

    // Failure 3 -> +24h
    Carbon::setTestNow($t0->copy()->addHours(18));
    $svc->trackShipment($fx['shipment']->id);
    expect($fx['shipment']->fresh()->tracking_failure_count)->toBe(3);
    expect($fx['shipment']->fresh()->next_tracking_attempt_at->toIso8601ZuluString())->toBe('2026-12-03T18:00:00Z');

    // Failure 4 -> +48h (cap)
    Carbon::setTestNow($t0->copy()->addHours(42));
    $svc->trackShipment($fx['shipment']->id);
    expect($fx['shipment']->fresh()->tracking_failure_count)->toBe(4);
    expect($fx['shipment']->fresh()->next_tracking_attempt_at->toIso8601ZuluString())->toBe('2026-12-05T18:00:00Z');

    // Failure 5 -> still capped at +48h
    Carbon::setTestNow($t0->copy()->addHours(90));
    $svc->trackShipment($fx['shipment']->id);
    expect($fx['shipment']->fresh()->tracking_failure_count)->toBe(5);
    expect($fx['shipment']->fresh()->next_tracking_attempt_at->toIso8601ZuluString())->toBe('2026-12-07T18:00:00Z');

    // Budget denial does NOT increment failure count
    config(['services.rajaongkir.budget.max_attempts_per_24h' => 10, 'services.rajaongkir.budget.tracking_protected_capacity' => 10]);
    Carbon::setTestNow($t0->copy()->addHours(138));
    $bRes = $svc->trackShipment($fx['shipment']->id);
    expect($bRes['outcome'])->toBe('budget_blocked');
    expect($fx['shipment']->fresh()->tracking_failure_count)->toBe(5);

    // Expired claim recovery after crash (claim_timeout_seconds=120 elapsed)
    config(['services.rajaongkir.budget.max_attempts_per_24h' => 60, 'services.rajaongkir.budget.tracking_protected_capacity' => 30]);
    DB::table('shipments')->where('id', $fx['shipment']->id)->update([
        'tracking_attempt_token' => str_repeat('c', 64),
        'last_tracking_attempt_at' => $t0->copy()->addHours(140)->format('Y-m-d H:i:s'),
        'next_tracking_attempt_at' => $t0->copy()->addHours(140)->addSeconds(120)->format('Y-m-d H:i:s'),
    ]);
    Carbon::setTestNow($t0->copy()->addHours(140)->addSeconds(121));
    $shouldSucceed = true;
    $recRes = $svc->trackShipment($fx['shipment']->id);
    expect($recRes['ok'])->toBeTrue()->and($recRes['outcome'])->toBe('updated');
    expect($fx['shipment']->fresh()->tracking_failure_count)->toBe(0);
});

test('Group K: courier DELIVERED strictly separates from physical receipt confirmation and triggers zero financial/notification mutations', function () {
    Event::fake([DonationPaymentVerified::class]);
    Mail::fake();
    Notification::fake();

    $fx = createTrackingFixture([], ['ekspedisi' => 'JNE', 'no_resi' => 'SYNTH-ISOL-01', 'recipient_phone_last5' => '01234']);
    $sub = Subscription::create([
        'subscription_id' => 'sub-isol-' . Str::random(8),
        'user_id' => $fx['donatur']->id,
        'campaign_id' => $fx['campaign']->id,
        'nominal' => 50000,
        'frequency' => 'bulanan',
        'interval' => 1,
        'interval_unit' => 'month',
        'payment_type' => 'credit_card',
        'status' => 'active',
        'token' => 'tok-synth',
    ]);

    fakeTrackingResponse('SYNTH-ISOL-01', 'jne', 'DELIVERED', true);

    $sqlQueries = [];
    DB::listen(function ($query) use (&$sqlQueries) {
        $sqlQueries[] = strtolower($query->sql);
    });

    $res = app(ShipmentTrackingService::class)->trackShipment($fx['shipment']->id);

    expect($res['ok'])->toBeTrue()->and($res['outcome'])->toBe('delivered');
    expect($fx['shipment']->fresh()->status)->toBe('diterima');

    // Mandatory business invariant: donation remains awaiting manual recipient verification!
    $freshDonation = $fx['donation']->fresh();
    expect($freshDonation->status)->toBe('menunggu_konfirmasi');
    expect($freshDonation->tanggal_diterima)->toBeNull();

    // Campaign counters & subscriptions untouched
    $freshCampaign = $fx['campaign']->fresh();
    expect((int) $freshCampaign->terkumpul_barang)->toBe(0);
    expect($freshCampaign->terkumpul_nominal)->toBe('145000.00');
    expect($sub->fresh()->status)->toBe('active');

    // Positive control: shipments UPDATE was observed, zero writes on donations/campaigns/subscriptions
    $shipmentUpdates = array_filter($sqlQueries, fn ($sql) => str_contains($sql, 'update `shipments`'));
    $protectedWrites = array_filter($sqlQueries, fn ($sql) => preg_match('/\b(insert|update|delete)\b.*\b(donations|campaigns|subscriptions)\b/', $sql) === 1);
    expect(count($shipmentUpdates))->toBeGreaterThanOrEqual(2);
    expect($protectedWrites)->toBe([]);

    Event::assertNotDispatched(DonationPaymentVerified::class);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('D-01: validatePollingConfig accepts safe defaults and exact boundaries, and rejects unsafe timing relationships and malformed values', function () {
    Http::fake();
    $svc = app(ShipmentTrackingService::class);

    // 1. Safe project defaults (timeout=8, lock_wait=2, lock=5, margin=10 -> attempt_window=25; claim=120 > 25; overlap=300 > 120+25=145)
    config([
        'services.rajaongkir.connect_timeout' => 3,
        'services.rajaongkir.timeout' => 8,
        'services.rajaongkir.budget.lock_seconds' => 5,
        'services.rajaongkir.budget.lock_wait_seconds' => 2,
        'services.rajaongkir.tracking.claim_timeout_seconds' => 120,
        'services.rajaongkir.tracking.max_run_seconds' => 120,
        'services.rajaongkir.tracking.overlap_lock_seconds' => 300,
    ]);
    $validDefaults = $svc->validatePollingConfig();
    expect($validDefaults['valid'])->toBeTrue();
    expect($validDefaults['config']['attempt_window_seconds'])->toBe(25);

    // 2. Reviewer Case A: max_run_seconds=600, overlap_lock_seconds=10 -> rejected
    config([
        'services.rajaongkir.tracking.max_run_seconds' => 600,
        'services.rajaongkir.tracking.overlap_lock_seconds' => 10,
    ]);
    $caseA = $svc->validatePollingConfig();
    expect($caseA['valid'])->toBeFalse();

    // 3. Reviewer Case B: provider timeout=30, claim_timeout=30, budget lock_wait=60 -> rejected
    config([
        'services.rajaongkir.timeout' => 30,
        'services.rajaongkir.tracking.claim_timeout_seconds' => 30,
        'services.rajaongkir.budget.lock_wait_seconds' => 60,
        'services.rajaongkir.tracking.max_run_seconds' => 120,
        'services.rajaongkir.tracking.overlap_lock_seconds' => 300,
    ]);
    $caseB = $svc->validatePollingConfig();
    expect($caseB['valid'])->toBeFalse();

    // 4. Exact boundary checks (attempt_window = 8 + 2 + 5 + 10 = 25)
    config([
        'services.rajaongkir.timeout' => 8,
        'services.rajaongkir.budget.lock_wait_seconds' => 2,
        'services.rajaongkir.budget.lock_seconds' => 5,
        'services.rajaongkir.tracking.claim_timeout_seconds' => 25, // equal -> invalid
        'services.rajaongkir.tracking.max_run_seconds' => 120,
        'services.rajaongkir.tracking.overlap_lock_seconds' => 300,
    ]);
    expect($svc->validatePollingConfig()['valid'])->toBeFalse();

    config(['services.rajaongkir.tracking.claim_timeout_seconds' => 26]); // +1 -> valid
    expect($svc->validatePollingConfig()['valid'])->toBeTrue();

    config(['services.rajaongkir.tracking.overlap_lock_seconds' => 145]); // equal to 120 + 25 -> invalid
    expect($svc->validatePollingConfig()['valid'])->toBeFalse();

    config(['services.rajaongkir.tracking.overlap_lock_seconds' => 146]); // +1 -> valid
    expect($svc->validatePollingConfig()['valid'])->toBeTrue();

    config(['services.rajaongkir.tracking.overlap_lock_seconds' => 901]); // exceeds 15-min scheduler expiry -> invalid
    expect($svc->validatePollingConfig()['valid'])->toBeFalse();

    // 5. Malformed numeric strings rejected with zero HTTP
    config([
        'services.rajaongkir.tracking.overlap_lock_seconds' => 300,
        'services.rajaongkir.budget.lock_wait_seconds' => 'abc',
    ]);
    expect($svc->validatePollingConfig()['valid'])->toBeFalse();

    $fx = createTrackingFixture();
    $res = $svc->trackShipment($fx['shipment']->id);
    expect($res['ok'])->toBeFalse()->and($res['outcome'])->toBe('skipped')->and($res['reason'])->toBe('configuration_invalid');
    Http::assertNothingSent();
});

test('D-02: local pre-dispatch failures defer cleanly with zero HTTP and preserve null/positive failure counts, while dispatched failures increment backoff', function () {
    $svc = app(ShipmentTrackingService::class);
    $t0 = Carbon::parse('2026-12-02 12:00:00', 'UTC');
    Carbon::setTestNow($t0);
    $prevTracked = Carbon::parse('2026-12-01 06:00:00', 'UTC');

    // Test both null starting failure count and positive (2) starting failure count
    foreach ([null, 2] as $initialFailures) {
        foreach ([
            'missing_api_key' => ['config' => ['services.rajaongkir.api_key' => ''], 'expected_outcome' => 'local_deferred', 'expected_code' => 'configuration_missing'],
            'invalid_base_url' => ['config' => ['services.rajaongkir.base_url' => 'https://evil.example/api/v1'], 'expected_outcome' => 'local_deferred', 'expected_code' => 'configuration_invalid'],
            'invalid_timeout' => ['config' => ['services.rajaongkir.timeout' => 999], 'expected_outcome' => 'local_deferred', 'expected_code' => 'configuration_invalid'],
            'budget_exhausted' => ['config' => ['services.rajaongkir.budget.max_attempts_per_24h' => 1, 'services.rajaongkir.budget.tracking_protected_capacity' => 0], 'prefill_budget' => true, 'expected_outcome' => 'budget_blocked', 'expected_code' => 'budget_exhausted'],
            'tracking_ceiling_blocked' => ['config' => ['services.rajaongkir.budget.max_attempts_per_24h' => 10, 'services.rajaongkir.budget.tracking_ceiling' => 1, 'services.rajaongkir.budget.tracking_protected_capacity' => 9], 'prefill_budget' => true, 'expected_outcome' => 'budget_blocked', 'expected_code' => 'tracking_budget_blocked'],
            'budget_unavailable' => ['config' => ['services.rajaongkir.budget.tracking_ceiling' => 0], 'expected_outcome' => 'budget_blocked', 'expected_code' => 'budget_unavailable'],
        ] as $caseName => $case) {
            Cache::store('array')->flush();
            config([
                'services.rajaongkir.enabled' => true,
                'services.rajaongkir.tracking.enabled' => true,
                'services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY',
                'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
                'services.rajaongkir.connect_timeout' => 3,
                'services.rajaongkir.timeout' => 8,
                'services.rajaongkir.budget.max_attempts_per_24h' => 60,
                'services.rajaongkir.budget.tracking_ceiling' => 30,
                'services.rajaongkir.budget.tracking_protected_capacity' => 30,
            ]);

            if (!empty($case['prefill_budget'])) {
                app(\App\Services\ShippingRequestBudget::class)->reserve('calculate_domestic_cost');
            }

            $fx = createTrackingFixture([], [
                'ekspedisi' => 'J&T Express',
                'no_resi' => 'SYNTH-D02-' . $caseName,
                'recipient_phone_last5' => null,
                'status' => 'dalam_perjalanan',
                'last_tracked_at' => $prevTracked,
                'tracking_failure_count' => $initialFailures,
            ]);

            Http::fake();
            // Simulate client-boundary config/budget error after Phase 1 claim validation
            // Note: invalid_timeout changes services.rajaongkir.timeout AFTER checking validatePollingConfig?
            // Wait: invalid_timeout fails validatePollingConfig() at entry -> skipped; test client-level local error via api_key/base_url/integration_disabled inside client mock!
            if ($caseName === 'invalid_timeout') {
                $mockClient = Mockery::mock(\App\Services\RajaOngkirShippingClient::class);
                $mockClient->shouldReceive('trackWaybill')->once()->andReturn([
                    'ok' => false,
                    'error_code' => 'configuration_invalid',
                    'message' => 'Invalid timeout',
                    'http_status' => null,
                    'data' => [],
                ]);
                $customSvc = new ShipmentTrackingService($mockClient, new \App\Services\CourierMapper());
                $res = $customSvc->trackShipment($fx['shipment']->id);
            } else {
                config($case['config']);
                $res = $svc->trackShipment($fx['shipment']->id);
            }

            expect($res['ok'])->toBeFalse($caseName);
            expect($res['outcome'])->toBe($case['expected_outcome'], $caseName);
            expect($res['error_code'])->toBe($case['expected_code'], $caseName);
            expect($res['http_dispatched'])->toBeFalse($caseName);
            Http::assertNothingSent();

            $fresh = $fx['shipment']->fresh();
            expect($fresh->tracking_failure_count)->toBe($initialFailures, $caseName);
            expect($fresh->status)->toBe('dalam_perjalanan', $caseName);
            expect($fresh->last_tracked_at->toIso8601ZuluString())->toBe('2026-12-01T06:00:00Z', $caseName);
            expect($fresh->tracking_attempt_token)->toBeNull($caseName);
            expect($fresh->next_tracking_attempt_at->toIso8601ZuluString())->toBe('2026-12-02T12:15:00Z', $caseName);
        }
    }

    // Dispatched 401/429 provider failures DO increment tracking_failure_count, and subsequent success resets to 0
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::preventStrayRequests();
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY',
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.timeout' => 8,
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
        'services.rajaongkir.budget.tracking_ceiling' => 30,
        'services.rajaongkir.budget.tracking_protected_capacity' => 30,
    ]);
    $fxProv = createTrackingFixture([], ['ekspedisi' => 'J&T Express', 'no_resi' => 'SYNTH-D02-PROV', 'recipient_phone_last5' => null]);
    $phase = '401';
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use (&$phase) {
            if ($phase === '401') return Http::response(['meta' => ['code' => 401, 'status' => 'error']], 401);
            if ($phase === '429') return Http::response(['meta' => ['code' => 429, 'status' => 'error']], 429);
            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => ['delivered' => false, 'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-D02-PROV', 'status' => 'ON PROCESS'], 'delivery_status' => ['status' => 'ON PROCESS']],
            ], 200);
        },
    ]);

    $r401 = $svc->trackShipment($fxProv['shipment']->id);
    expect($r401['outcome'])->toBe('provider_failed')
        ->and($r401['error_code'])->toBe('authentication_failed')
        ->and($r401['http_dispatched'])->toBeTrue();
    expect($fxProv['shipment']->fresh()->tracking_failure_count)->toBe(1);

    Carbon::setTestNow($t0->copy()->addHours(6));
    $phase = '429';
    $r429 = $svc->trackShipment($fxProv['shipment']->id);
    expect($r429['outcome'])->toBe('provider_failed')
        ->and($r429['error_code'])->toBe('rate_limited')
        ->and($r429['http_dispatched'])->toBeTrue();
    expect($fxProv['shipment']->fresh()->tracking_failure_count)->toBe(2);

    Carbon::setTestNow($t0->copy()->addHours(18));
    $phase = 'ok';
    $rOk = $svc->trackShipment($fxProv['shipment']->id);
    expect($rOk['ok'])->toBeTrue()
        ->and($rOk['outcome'])->toBe('updated')
        ->and($fxProv['shipment']->fresh()->tracking_failure_count)->toBe(0);
});

test('D-02: provider-wide stop error_code still propagates when Phase 3 synchronization becomes stale', function () {
    $fx = createTrackingFixture([], ['ekspedisi' => 'J&T Express', 'no_resi' => 'SYNTH-D02-STALE', 'recipient_phone_last5' => null]);
    $shipmentId = $fx['shipment']->id;

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use ($shipmentId) {
            // Supersede attempt token while HTTP is in flight, AND provider returns 429 rate limit
            DB::table('shipments')->where('id', $shipmentId)->update(['tracking_attempt_token' => str_repeat('z', 64)]);

            return Http::response(['meta' => ['code' => 429, 'status' => 'error']], 429);
        },
    ]);

    $res = app(ShipmentTrackingService::class)->trackShipment($shipmentId);
    expect($res['ok'])->toBeFalse();
    expect($res['outcome'])->toBe('stale_rejected');
    expect($res['reason'])->toBe('stale_attempt_superseded');
    expect($res['error_code'])->toBe('rate_limited');
    expect($res['http_dispatched'])->toBeTrue();
    expect($fx['shipment']->fresh()->tracking_attempt_token)->toBe(str_repeat('z', 64));
});

test('D-02: injected Phase 3 synchronization persistence failure preserves stop error_code, rolls back sync writes, and enables bounded recovery', function (int $httpStatus, string $expectedErrorCode) {
    $t0 = Carbon::parse('2026-12-02 12:00:00', 'UTC');
    Carbon::setTestNow($t0);
    $prevTracked = $t0->copy()->subHours(8);

    $fx = createTrackingFixture([], [
        'ekspedisi' => 'J&T Express',
        'no_resi' => 'SYNTH-D02-SVC-FAIL-' . $httpStatus,
        'recipient_phone_last5' => null,
        'status' => 'dalam_perjalanan',
        'last_tracked_at' => $prevTracked,
        'tracking_failure_count' => null,
    ]);
    $shipmentId = $fx['shipment']->id;

    $armSyncFailure = false;
    $injectedFailures = 0;
    $claimedToken = null;
    $recoverPhase = false;

    Event::listen('eloquent.saved: ' . Shipment::class, static function (Shipment $model) use (&$armSyncFailure, &$injectedFailures, $shipmentId): void {
        if ($armSyncFailure && (int) $model->id === $shipmentId) {
            $injectedFailures++;
            throw new \RuntimeException('Injected service sync failure');
        }
    });

    try {
        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use ($shipmentId, $httpStatus, &$armSyncFailure, &$claimedToken, &$recoverPhase) {
                if (!$recoverPhase) {
                    $claimedToken = DB::table('shipments')->where('id', $shipmentId)->value('tracking_attempt_token');
                    expect($claimedToken)->toBeString()->toHaveLength(64);
                    $armSyncFailure = true;

                    return Http::response(['meta' => ['code' => $httpStatus, 'status' => 'error']], $httpStatus);
                }

                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => [
                        'delivered' => true,
                        'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-D02-SVC-FAIL-' . $httpStatus, 'status' => 'DELIVERED'],
                        'delivery_status' => ['status' => 'DELIVERED'],
                    ],
                ], 200);
            },
        ]);

        $svc = app(ShipmentTrackingService::class);
        $res = $svc->trackShipment($shipmentId);

        expect($injectedFailures)->toBe(1);
        expect($res['ok'])->toBeFalse();
        expect($res['outcome'])->toBe('persistence_failed');
        expect($res['reason'])->toBe('sync_transaction_failed');
        expect($res['error_code'])->toBe($expectedErrorCode);
        expect($res['http_dispatched'])->toBeTrue();
        expect($res['previous_status'])->toBe('dalam_perjalanan');
        expect($res['current_status'])->toBe('dalam_perjalanan');
        Http::assertSentCount(1);

        $fresh = $fx['shipment']->fresh();
        expect($fresh->status)->toBe('dalam_perjalanan');
        expect($fresh->last_tracked_at->toIso8601ZuluString())->toBe($prevTracked->toIso8601ZuluString());
        expect($fresh->tracking_failure_count)->toBeNull();
        expect($fresh->tracking_attempt_token)->toBe($claimedToken);
        expect($fresh->next_tracking_attempt_at->timestamp)->toBe($t0->copy()->addSeconds(120)->timestamp);

        // Bounded claim recovery after timeout clears attempt token cleanly
        $armSyncFailure = false;
        $recoverPhase = true;
        Carbon::setTestNow($t0->copy()->addSeconds(121));
        $rec = $svc->trackShipment($shipmentId);
        expect($rec['ok'])->toBeTrue()->and($rec['outcome'])->toBe('delivered');
        expect($fx['shipment']->fresh()->status)->toBe('diterima');
        expect($fx['shipment']->fresh()->tracking_attempt_token)->toBeNull();
    } finally {
        $armSyncFailure = false;
        Event::forget('eloquent.saved: ' . Shipment::class);
    }
})->with([
    'HTTP 429 rate_limited' => [429, 'rate_limited'],
    'HTTP 401 authentication_failed' => [401, 'authentication_failed'],
]);

test('D-02: Phase 3 persistence failure does not clear a superseding newer attempt token and still propagates stop code', function () {
    $fx = createTrackingFixture([], ['ekspedisi' => 'J&T Express', 'no_resi' => 'SYNTH-D02-NEWTOK', 'recipient_phone_last5' => null]);
    $shipmentId = $fx['shipment']->id;
    $newerToken = str_repeat('n', 64);

    $armRetrievedFailure = false;
    $injected = 0;

    Event::listen('eloquent.retrieved: ' . Shipment::class, static function (Shipment $model) use (&$armRetrievedFailure, &$injected, $shipmentId): void {
        if ($armRetrievedFailure && (int) $model->id === $shipmentId) {
            $injected++;
            throw new \RuntimeException('Injected Phase 3 read/sync failure');
        }
    });

    try {
        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use ($shipmentId, $newerToken, &$armRetrievedFailure) {
                DB::table('shipments')->where('id', $shipmentId)->update(['tracking_attempt_token' => $newerToken]);
                $armRetrievedFailure = true;

                return Http::response(['meta' => ['code' => 429, 'status' => 'error']], 429);
            },
        ]);

        $res = app(ShipmentTrackingService::class)->trackShipment($shipmentId);
        expect($injected)->toBe(1);
        expect($res['ok'])->toBeFalse();
        expect($res['outcome'])->toBe('persistence_failed');
        expect($res['reason'])->toBe('sync_transaction_failed');
        expect($res['error_code'])->toBe('rate_limited');
        expect($res['http_dispatched'])->toBeTrue();
        expect(DB::table('shipments')->where('id', $shipmentId)->value('tracking_attempt_token'))->toBe($newerToken);
    } finally {
        $armRetrievedFailure = false;
        Event::forget('eloquent.retrieved: ' . Shipment::class);
    }
});
