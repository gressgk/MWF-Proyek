<?php

use App\Console\Commands\PollShipmentTracking;
use App\Events\DonationPaymentVerified;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShipmentTrackingService;
use App\Services\ShippingRequestBudget;
use Carbon\Carbon;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.connections.mysql.database'))->toBe('wecare_testing');
    Http::preventStrayRequests();
    Log::spy();
    Mail::fake();

    config([
        'services.rajaongkir.enabled' => true,
        'services.rajaongkir.tracking.enabled' => true,
        'services.rajaongkir.tracking.scheduler_enabled' => false,
        'services.rajaongkir.tracking.interval_hours' => 6,
        'services.rajaongkir.tracking.max_attempts_per_run' => 10,
        'services.rajaongkir.tracking.max_candidates_per_run' => 100,
        'services.rajaongkir.tracking.max_run_seconds' => 120,
        'services.rajaongkir.tracking.claim_timeout_seconds' => 120,
        'services.rajaongkir.tracking.overlap_lock_seconds' => 300,
        'services.rajaongkir.tracking.overlap_store' => 'array',
        'services.rajaongkir.tracking.cooldown_hours' => 6,
        'services.rajaongkir.tracking.max_consecutive_provider_failures' => 3,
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
    Carbon::setTestNow();
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.tracking.enabled' => false,
        'services.rajaongkir.tracking.scheduler_enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.budget.store' => null,
        'services.rajaongkir.tracking.overlap_store' => null,
    ]);
});

function createPollShipment(string $courier, string $awb, ?string $phone = null, array $shipmentOverrides = []): Shipment
{
    static $shared = null;
    if ($shared === null || !Campaign::whereKey($shared['campaign']->id)->exists()) {
        $penerima = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
        $donatur = User::factory()->donatur()->create();
        $cat = Category::create(['nama' => 'Cat Poll ' . Str::random(5), 'slug' => 'cat-poll-' . Str::random(6), 'icon' => 'bi-box']);
        $itemCat = ItemCategory::create(['nama' => 'Item Poll ' . Str::random(5), 'slug' => 'item-poll-' . Str::random(6)]);
        $campaign = Campaign::create([
            'user_id' => $penerima->id,
            'category_id' => $cat->id,
            'judul' => 'Campaign Poll Sintetis',
            'slug' => 'camp-poll-' . Str::random(8),
            'deskripsi' => 'Poll test',
            'tipe_bantuan' => 'barang',
            'target_barang' => 100,
            'satuan_barang' => 'pcs',
            'urgensi' => 'biasa',
            'tanggal_mulai' => now('UTC')->toDateString(),
            'tanggal_selesai' => now('UTC')->addDays(10)->toDateString(),
            'status' => 'aktif',
        ]);
        $shared = compact('donatur', 'itemCat', 'campaign');
    }

    $donation = Donation::create([
        'campaign_id' => $shared['campaign']->id,
        'user_id' => $shared['donatur']->id,
        'jenis' => 'barang',
        'is_anonim' => false,
        'item_category_id' => $shared['itemCat']->id,
        'nama_barang' => 'Barang Poll ' . $awb,
        'jumlah_barang' => 1,
        'satuan_barang' => 'pcs',
        'foto_barang' => 'donations/items/poll.jpg',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);

    return Shipment::create(array_merge([
        'donation_id' => $donation->id,
        'ekspedisi' => $courier,
        'no_resi' => $awb,
        'status' => 'dikirim',
        'recipient_phone_last5' => $phone,
    ], $shipmentOverrides));
}

test('Group J: polling command skips cleanly when disabled or schema missing, and rejects invalid --limit', function () {
    Http::fake();

    // 1. Disabled tracking flag
    config(['services.rajaongkir.tracking.enabled' => false]);
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect(Artisan::output())->toContain('disabled');

    // 2. Disabled shipping integration flag
    config(['services.rajaongkir.tracking.enabled' => true, 'services.rajaongkir.enabled' => false]);
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);

    // 3. Invalid --limit values fail closed
    config(['services.rajaongkir.enabled' => true, 'services.rajaongkir.tracking.enabled' => true]);
    foreach (['0', '-1', '11', 'abc'] as $badLimit) {
        expect(Artisan::call('shipping:poll-tracking', ['--limit' => $badLimit]))->toBe(1);
    }

    // 4. Missing schema skips safely
    Schema::shouldReceive('hasColumns')->once()->with('shipments', Mockery::type('array'))->andReturn(false);
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect(Artisan::output())->toContain('schema is not ready');

    Http::assertNothingSent();
});

test('Group J: --dry-run inspects candidates without HTTP, budget reservation, overlap lock mutation, or DB writes, and sanitizes output', function () {
    Http::fake();
    $sJne = createPollShipment('JNE', 'SYNTH-DRY-AWB-JNE', '01234');
    $sSicepat = createPollShipment('SiCepat', 'SYNTH-DRY-AWB-SIC');
    $sJneMissing = createPollShipment('JNE', 'SYNTH-DRY-AWB-NOPHONE', null);

    $exit = Artisan::call('shipping:poll-tracking', ['--dry-run' => true]);
    $out = Artisan::output();

    expect($exit)->toBe(0);
    $json = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    expect($json['mode'])->toBe('dry_run');
    expect($json['eligible_count'])->toBe(1);
    expect($json['planned_attempts'])->toBe(1);
    expect($json['eligible_shipment_ids'])->toBe([$sJne->id]);
    expect($json['skip_reasons']['sicepat_tracking_disabled'] ?? 0)->toBe(1);
    expect($json['skip_reasons']['jne_verification_missing'] ?? 0)->toBe(1);

    // Must NEVER expose AWBs or verification digits
    expect($out)->not->toContain('SYNTH-DRY-AWB-JNE');
    expect($out)->not->toContain('SYNTH-DRY-AWB-SIC');
    expect($out)->not->toContain('01234');

    // Zero HTTP, zero budget, zero lock, zero DB writes
    Http::assertNothingSent();
    expect(app(ShippingRequestBudget::class)->snapshot()['count'])->toBe(0);
    expect(Cache::store('array')->get(PollShipmentTracking::OVERLAP_LOCK_KEY))->toBeNull();
    expect($sJne->fresh()->last_tracking_attempt_at)->toBeNull();
    expect($sJne->fresh()->tracking_attempt_token)->toBeNull();
});

test('Group J: bounded polling enforces anti-starvation, attempt limit, overlap lock, and stops on provider-wide errors while continuing past shipment errors', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));

    // Create 3 permanently-ineligible SiCepat shipments FIRST (lower IDs), then 3 valid shipments
    createPollShipment('SiCepat', 'SYNTH-STARVE-1');
    createPollShipment('SiCepat', 'SYNTH-STARVE-2');
    createPollShipment('JNE', 'SYNTH-STARVE-3', null);
    $v1 = createPollShipment('J&T Express', 'SYNTH-VALID-1', null, ['last_tracked_at' => Carbon::parse('2026-12-01 00:00:00', 'UTC'), 'next_tracking_attempt_at' => Carbon::parse('2026-12-01 06:00:00', 'UTC')]);
    $v2 = createPollShipment('JNE', 'SYNTH-VALID-2', '01234', ['last_tracked_at' => null]); // never tracked -> prioritized first among trackable!
    $v3 = createPollShipment('J&T Express', 'SYNTH-VALID-3', null, ['last_tracked_at' => Carbon::parse('2026-12-01 02:00:00', 'UTC'), 'next_tracking_attempt_at' => Carbon::parse('2026-12-01 08:00:00', 'UTC')]);

    // 1. Overlap lock blocks execution immediately
    $busyLock = Cache::store('array')->lock(PollShipmentTracking::OVERLAP_LOCK_KEY, 300);
    expect($busyLock->get())->toBeTrue();
    expect(Artisan::call('shipping:poll-tracking'))->toBe(1);
    $busyLock->release();
    Http::assertNothingSent();

    // 2. Limit=2 + max_candidates_per_run=3: anti-starvation picks $v2 (never tracked) then $v1 (older due), ignoring earlier SiCepat rows!
    config(['services.rajaongkir.tracking.max_candidates_per_run' => 3]);
    $sentAwbs = [];
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) use (&$sentAwbs) {
            $awb = $req->data()['awb'];
            $sentAwbs[] = $awb;
            $courier = $req->data()['courier'];

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => false,
                    'summary' => ['courier_code' => $courier, 'waybill_number' => $awb, 'status' => 'ON PROCESS'],
                    'delivery_status' => ['status' => 'ON PROCESS'],
                ],
            ], 200);
        },
    ]);

    expect(Artisan::call('shipping:poll-tracking', ['--limit' => 2]))->toBe(0);
    expect($sentAwbs)->toBe(['SYNTH-VALID-2', 'SYNTH-VALID-1']);
    expect($v2->fresh()->status)->toBe('dalam_perjalanan');
    expect($v1->fresh()->status)->toBe('dalam_perjalanan');
    expect($v3->fresh()->last_tracked_at->toIso8601ZuluString())->toBe('2026-12-01T02:00:00Z');
    // Verify sanitized output does not leak AWB or digits
    expect(Artisan::output())->not->toContain('SYNTH-VALID');
    expect(Artisan::output())->not->toContain('01234');
});

test('Group J: single shipment failure continues to next valid shipment, whereas 401/429/budget ceiling immediately stop run', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));
    config(['services.rajaongkir.tracking.max_candidates_per_run' => 20]);

    $sBad = createPollShipment('J&T Express', 'SYNTH-SHP-ERR', null);
    $sGood = createPollShipment('J&T Express', 'SYNTH-SHP-OK', null);
    $sThird = createPollShipment('J&T Express', 'SYNTH-SHP-3', null);

    $mode = 'sequence_then_401';
    $seqIdx = 0;
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use (&$mode, &$seqIdx) {
            if ($mode === 'rate_limit') {
                return Http::response(['meta' => ['code' => 429, 'status' => 'error']], 429);
            }

            $seqIdx++;
            if ($seqIdx === 1) {
                return Http::response(['meta' => ['code' => 400, 'status' => 'error']], 400);
            }
            if ($seqIdx === 2) {
                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => [
                        'delivered' => true,
                        'summary' => ['courier_code' => 'jnt', 'waybill_number' => 'SYNTH-SHP-OK', 'status' => 'DELIVERED'],
                        'delivery_status' => ['status' => 'DELIVERED'],
                    ],
                ], 200);
            }

            return Http::response(['meta' => ['code' => 401, 'status' => 'error']], 401);
        },
    ]);

    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $summary1 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($sBad->fresh()->tracking_failure_count)->toBe(1);
    expect($sGood->fresh()->status)->toBe('diterima');
    expect($summary1['stop_reason'])->toBe('authentication_failed');
    Http::assertSentCount(3);

    // 2. 429 rate limit stops run immediately without calling remaining candidates
    $s4 = createPollShipment('J&T Express', 'SYNTH-RL-1', null);
    $s5 = createPollShipment('J&T Express', 'SYNTH-RL-2', null);
    $mode = 'rate_limit';
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $summary2 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($summary2['provider_attempts'])->toBe(1);
    expect($summary2['stop_reason'])->toBe('rate_limited');
    expect($s5->fresh()->last_tracking_attempt_at)->toBeNull();

    // 3. Tracking budget ceiling stops run immediately
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:30:00', 'UTC'));
    config(['services.rajaongkir.budget.max_attempts_per_24h' => 10, 'services.rajaongkir.budget.tracking_ceiling' => 0]);
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $summary3 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($summary3['stop_reason'])->toBe('budget_unavailable');

    Carbon::setTestNow(Carbon::parse('2026-12-02 11:00:00', 'UTC'));
    Cache::store('array')->flush();
    config(['services.rajaongkir.budget.tracking_ceiling' => 1, 'services.rajaongkir.budget.tracking_protected_capacity' => 9]);
    app(ShippingRequestBudget::class)->reserve(ShippingRequestBudget::OPERATION_TRACK_WAYBILL);
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $summary4 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($summary4['stop_reason'])->toBe('tracking_budget_blocked');

    Mail::assertNothingSent();
});

test('Group L: scheduler registration is disabled by default, requires explicit flags, uses 6h UTC with overlap protection, and rejects invalid cadence', function () {
    // 1. Default disabled
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.tracking.enabled' => false,
        'services.rajaongkir.tracking.scheduler_enabled' => false,
    ]);
    $sDefault = new Schedule();
    expect(PollShipmentTracking::registerSchedule($sDefault))->toBeFalse();
    expect($sDefault->events())->toBe([]);

    // 2. Tracking enabled without scheduler_enabled -> still disabled
    config([
        'services.rajaongkir.enabled' => true,
        'services.rajaongkir.tracking.enabled' => true,
        'services.rajaongkir.tracking.scheduler_enabled' => false,
    ]);
    $sNoSched = new Schedule();
    expect(PollShipmentTracking::registerSchedule($sNoSched))->toBeFalse();
    expect($sNoSched->events())->toBe([]);

    // 3. Invalid cadence rejected safely
    config([
        'services.rajaongkir.tracking.scheduler_enabled' => true,
        'services.rajaongkir.tracking.interval_hours' => '* * * * *',
    ]);
    $sBadCron = new Schedule();
    expect(PollShipmentTracking::registerSchedule($sBadCron))->toBeFalse();
    expect($sBadCron->events())->toBe([]);

    config(['services.rajaongkir.tracking.interval_hours' => 5]);
    $sBadInt = new Schedule();
    expect(PollShipmentTracking::registerSchedule($sBadInt))->toBeFalse();
    expect($sBadInt->events())->toBe([]);

    // 4. Valid 6-hour default cadence
    config(['services.rajaongkir.tracking.interval_hours' => 6]);
    $s6 = new Schedule();
    expect(PollShipmentTracking::registerSchedule($s6))->toBeTrue();
    expect($s6->events())->toHaveCount(1);
    $event6 = $s6->events()[0];
    expect($event6->expression)->toBe('0 */6 * * *');
    expect($event6->timezone)->toBe('UTC');
    expect($event6->withoutOverlapping)->toBeTrue();
    expect($event6->expiresAt)->toBe(15);
    expect($event6->description)->toBe(PollShipmentTracking::SCHEDULE_EVENT_NAME);
    expect($event6->command)->toContain('shipping:poll-tracking');

    // 5. Valid 12h & 24h cadences
    config(['services.rajaongkir.tracking.interval_hours' => 12]);
    $s12 = new Schedule();
    expect(PollShipmentTracking::registerSchedule($s12))->toBeTrue();
    expect($s12->events()[0]->expression)->toBe('0 */12 * * *');

    config(['services.rajaongkir.tracking.interval_hours' => 24]);
    $s24 = new Schedule();
    expect(PollShipmentTracking::registerSchedule($s24))->toBeTrue();
    expect($s24->events()[0]->expression)->toBe('0 0 * * *');

    // 6. Existing inspire command remains registered
    expect(array_key_exists('inspire', Artisan::all()))->toBeTrue();
});

test('D-01: operational cache guard rejects process-local/failover stores outside testing, allows database store, and enforces runtime admission deadline', function () {
    $cmd = new PollShipmentTracking();

    // Simulated non-testing environment rejects array, file, failover, and missing store
    config(['services.rajaongkir.tracking.overlap_store' => 'array', 'services.rajaongkir.budget.store' => 'database']);
    expect($cmd->validateOperationalCacheStores(false)['ok'])->toBeFalse();

    config(['services.rajaongkir.tracking.overlap_store' => 'file', 'services.rajaongkir.budget.store' => 'database']);
    expect($cmd->validateOperationalCacheStores(false)['ok'])->toBeFalse();

    config(['services.rajaongkir.tracking.overlap_store' => 'failover', 'services.rajaongkir.budget.store' => 'database']);
    expect($cmd->validateOperationalCacheStores(false)['ok'])->toBeFalse();

    config(['services.rajaongkir.tracking.overlap_store' => 'database', 'services.rajaongkir.budget.store' => 'array']);
    expect($cmd->validateOperationalCacheStores(false)['ok'])->toBeFalse();

    // Real shared database store on wecare_testing is accepted even under non-testing simulation
    $dbStore = Cache::store('database')->getStore();
    expect($dbStore)->toBeInstanceOf(\Illuminate\Cache\DatabaseStore::class);
    $dataDb = $dbStore->getConnection()->selectOne('SELECT DATABASE() AS db, @@session.time_zone AS tz');
    $lockDb = $dbStore->getLockConnection()->selectOne('SELECT DATABASE() AS db, @@session.time_zone AS tz');
    expect($dataDb->db ?? null)->toBe('wecare_testing');
    expect($lockDb->db ?? null)->toBe('wecare_testing');

    config(['services.rajaongkir.tracking.overlap_store' => 'database', 'services.rajaongkir.budget.store' => 'database']);
    expect($cmd->validateOperationalCacheStores(false)['ok'])->toBeTrue();

    // Explicit testing allowance accepts array store
    config(['services.rajaongkir.tracking.overlap_store' => 'array', 'services.rajaongkir.budget.store' => 'array']);
    expect($cmd->validateOperationalCacheStores(true)['ok'])->toBeTrue();

    // Command fails closed with zero HTTP when failover store is configured
    Http::fake();
    config(['services.rajaongkir.tracking.overlap_store' => 'failover', 'services.rajaongkir.budget.store' => 'array']);
    $sFailover = createPollShipment('J&T Express', 'SYNTH-CACHE-FAILOVER');
    expect(Artisan::call('shipping:poll-tracking'))->toBe(1);
    Http::assertNothingSent();
    $sFailover->update(['status' => 'diterima']);

    // Monotonic runtime admission deadline stops starting new candidates after max_run_seconds
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::preventStrayRequests();
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.tracking.overlap_store' => 'array',
        'services.rajaongkir.budget.store' => 'array',
        'services.rajaongkir.tracking.max_run_seconds' => 5,
        'services.rajaongkir.tracking.max_attempts_per_run' => 10,
    ]);
    $sFast1 = createPollShipment('J&T Express', 'SYNTH-DEADLINE-1', null);
    $sFast2 = createPollShipment('J&T Express', 'SYNTH-DEADLINE-2', null);
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) {
            usleep(5_100_000); // Exceed 5s admission window during first attempt without interrupting in-flight HTTP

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
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $deadlineOut = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($deadlineOut['provider_attempts'])->toBe(1);
    expect($deadlineOut['stop_reason'])->toBe('run_admission_deadline_reached');
    expect($sFast1->fresh()->status)->toBe('diterima');
    expect($sFast2->fresh()->status)->toBe('dikirim');
});

test('D-03: bounded composite keyset progression prevents starvation across repeated runs when invalid prioritized rows exceed scan limit', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));
    config([
        'services.rajaongkir.tracking.max_candidates_per_run' => 3,
        'services.rajaongkir.tracking.max_attempts_per_run' => 10,
    ]);

    // Create 7 earlier JNE rows with non-null undecryptable ciphertext (Tier 0 prioritized!), then 2 valid later rows
    $invalidIds = [];
    for ($i = 1; $i <= 7; $i++) {
        $s = createPollShipment('JNE', 'SYNTH-CORRUPT-' . $i, '01234');
        DB::table('shipments')->where('id', $s->id)->update(['recipient_phone_last5' => 'INVALID_CIPHERTEXT_' . $i]);
        $invalidIds[] = $s->id;
    }
    $valid1 = createPollShipment('JNE', 'SYNTH-PROG-VALID-1', '01234');
    $valid2 = createPollShipment('J&T Express', 'SYNTH-PROG-VALID-2', null);

    $dispatchedAwbs = [];
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) use (&$dispatchedAwbs) {
            $awb = $req->data()['awb'];
            $courier = $req->data()['courier'];
            $dispatchedAwbs[] = $awb;

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => false,
                    'summary' => ['courier_code' => $courier, 'waybill_number' => $awb, 'status' => 'ON PROCESS'],
                    'delivery_status' => ['status' => 'ON PROCESS'],
                ],
            ], 200);
        },
    ]);

    // Run 1: scans 3 corrupt rows (0 HTTP, 0 failure increments) -> cursor advances past row 3
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r1 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r1['scanned'])->toBe(3)->and($r1['provider_attempts'])->toBe(0)->and($r1['cursor_status'])->toBe('advanced');
    expect($dispatchedAwbs)->toBe([]);

    // Run 2: scans next 3 corrupt rows (0 HTTP) -> cursor advances past row 6
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r2 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r2['scanned'])->toBe(3)->and($r2['provider_attempts'])->toBe(0)->and($r2['cursor_status'])->toBe('advanced');
    expect($dispatchedAwbs)->toBe([]);

    // Run 3: scans 7th corrupt row + BOTH later valid rows -> 2 HTTP dispatches!
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r3 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r3['scanned'])->toBe(3)->and($r3['provider_attempts'])->toBe(2)->and($r3['cursor_status'])->toBe('advanced');
    expect($dispatchedAwbs)->toBe(['SYNTH-PROG-VALID-1', 'SYNTH-PROG-VALID-2']);
    expect($valid1->fresh()->status)->toBe('dalam_perjalanan');
    expect($valid2->fresh()->status)->toBe('dalam_perjalanan');

    // Invalid rows retained zero failure count increments & untouched ciphertext
    foreach ($invalidIds as $badId) {
        $row = DB::table('shipments')->where('id', $badId)->first(['tracking_failure_count', 'recipient_phone_last5']);
        expect($row->tracking_failure_count)->toBeNull();
        expect($row->recipient_phone_last5)->toStartWith('INVALID_CIPHERTEXT_');
    }

    // Cursor contains NO sensitive AWBs or digits
    $cursorPayload = Cache::store('array')->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY);
    expect(array_keys($cursorPayload))->toBe(['tier', 'nt', 'due', 'id', 'updated_at_utc']);
    expect(json_encode($cursorPayload))->not->toContain('SYNTH-');
    expect(json_encode($cursorPayload))->not->toContain('01234');

    // Run 4: wraps cleanly back to start and scans first 3 corrupt rows without blocking
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r4 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r4['scanned'])->toBe(3)->and($r4['provider_attempts'])->toBe(0);

    // Fix invalid row #1 later -> subsequent wraparound run reaches and updates it
    DB::table('shipments')->where('id', $invalidIds[0])->update([
        'recipient_phone_last5' => \Illuminate\Support\Facades\Crypt::encryptString('01234'),
    ]);
    // Run 5 (rows 4..6) + Run 6 (row 7 + wrap to rows 1..2) reaches fixed row #1!
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    expect($dispatchedAwbs)->toContain('SYNTH-CORRUPT-1');
    expect(Shipment::whereKey($invalidIds[0])->value('status'))->toBe('dalam_perjalanan');
});

test('D-03: progression handles budget deferral revisit, dry-run non-interference, and cursor persistence failure visibility', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));
    config(['services.rajaongkir.tracking.max_candidates_per_run' => 5]);

    $s1 = createPollShipment('J&T Express', 'SYNTH-DEF-1', null);
    $s2 = createPollShipment('J&T Express', 'SYNTH-DEF-2', null);

    // 1. Dry-run before live poll must NOT create or modify cursor
    Http::fake();
    expect(Artisan::call('shipping:poll-tracking', ['--dry-run' => true]))->toBe(0);
    expect(Cache::store('array')->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY))->toBeNull();

    // 2. Budget blocked on s1 does NOT advance cursor past s1
    config(['services.rajaongkir.budget.tracking_ceiling' => 0]);
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $blockedSummary = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($blockedSummary['stop_reason'])->toBe('budget_unavailable');
    expect(Cache::store('array')->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY))->toBeNull();

    // 3. Cursor write failure is explicitly reported in cursor_status
    config(['services.rajaongkir.budget.tracking_ceiling' => 30]);
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:30:00', 'UTC'));
    $failingPutStore = new class extends \Illuminate\Cache\ArrayStore {
        public function put($key, $value, $seconds): bool
        {
            if ($key === PollShipmentTracking::PROGRESSION_CURSOR_KEY) {
                return false;
            }
            return parent::put($key, $value, $seconds);
        }
    };
    Cache::extend('array', fn () => Cache::repository($failingPutStore));
    Cache::forgetDriver('array');

    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => fn (HttpClientRequest $req) => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [
                'delivered' => true,
                'summary' => ['courier_code' => 'jnt', 'waybill_number' => $req->data()['awb'], 'status' => 'DELIVERED'],
                'delivery_status' => ['status' => 'DELIVERED'],
            ],
        ], 200),
    ]);

    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $failCursorSummary = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($failCursorSummary['cursor_status'])->toBe('persist_failed');
});

test('E7.1-E.4: strict read-only dry-run performs candidate SQL SELECTs with zero DB mutations, zero cache calls, and zero HTTP', function () {
    Http::fake();
    $s1 = createPollShipment('JNE', 'SYNTH-STRICT-DRY-1', '01234');
    $s2 = createPollShipment('SiCepat', 'SYNTH-STRICT-DRY-2');

    // Observe every cache store call on a spying ArrayStore
    $cacheCalls = [];
    $spyStore = new class($cacheCalls) extends \Illuminate\Cache\ArrayStore {
        public function __construct(private array &$calls)
        {
            parent::__construct();
        }
        public function get($key): mixed
        {
            $this->calls[] = 'get:' . (is_string($key) ? $key : '');
            return parent::get($key);
        }
        public function put($key, $value, $seconds): bool
        {
            $this->calls[] = 'put:' . $key;
            return parent::put($key, $value, $seconds);
        }
        public function forget($key): bool
        {
            $this->calls[] = 'forget:' . $key;
            return parent::forget($key);
        }
        public function lock($name, $seconds = 0, $owner = null): \Illuminate\Contracts\Cache\Lock
        {
            $this->calls[] = 'lock:' . $name;
            return parent::lock($name, $seconds, $owner);
        }
    };
    Cache::extend('array', fn () => Cache::repository($spyStore));
    Cache::forgetDriver('array');

    $sqlQueries = [];
    DB::listen(function ($query) use (&$sqlQueries) {
        $sqlQueries[] = strtolower($query->sql);
    });

    expect(Artisan::call('shipping:poll-tracking', ['--dry-run' => true]))->toBe(0);
    $out = Artisan::output();
    $json = json_decode($out, true, 512, JSON_THROW_ON_ERROR);

    expect($json['mode'])->toBe('dry_run');
    expect($json['eligible_count'])->toBe(1);
    expect($json['budget_inspection'])->toBe('not_performed_in_read_only_mode');
    expect($out)->not->toContain('SYNTH-STRICT-DRY');
    expect($out)->not->toContain('01234');

    // Positive control: candidate SELECTs executed; zero INSERT/UPDATE/DELETE occurred
    $selects = array_filter($sqlQueries, fn ($sql) => str_starts_with(ltrim($sql), 'select') && str_contains($sql, 'shipments'));
    $mutations = array_filter($sqlQueries, fn ($sql) => preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/', $sql) === 1);
    expect(count($selects))->toBeGreaterThanOrEqual(2);
    expect($mutations)->toBe([]);

    // Zero cache interactions (no snapshot, no lock, no cursor)
    expect($cacheCalls)->toBe([]);
    Http::assertNothingSent();
});

test('E7.1-E.4: actual bootstrapped Laravel application registers zero tracking schedule by default and exactly one event when enabled without duplicates', function () {
    $bootIsolatedSchedule = function (array $envOverrides): array {
        $keys = [
            'RAJAONGKIR_ENABLED',
            'RAJAONGKIR_TRACKING_ENABLED',
            'RAJAONGKIR_TRACKING_SCHEDULER_ENABLED',
            'RAJAONGKIR_TRACKING_INTERVAL_HOURS',
        ];
        $saved = [];
        foreach ($keys as $k) {
            $saved[$k] = [getenv($k), $_ENV[$k] ?? null, $_SERVER[$k] ?? null];
        }

        try {
            foreach ($envOverrides as $k => $v) {
                putenv("$k=$v");
                $_ENV[$k] = $v;
                $_SERVER[$k] = $v;
            }

            $isolatedApp = require base_path('bootstrap/app.php');
            $kernel = $isolatedApp->make(\Illuminate\Contracts\Console\Kernel::class);
            $kernel->bootstrap();

            $s1 = $isolatedApp->make(Schedule::class);
            $s2 = $isolatedApp->make(Schedule::class);
            $events = array_values(array_filter(
                $s2->events(),
                fn ($e) => $e->description === PollShipmentTracking::SCHEDULE_EVENT_NAME
            ));

            return [
                'same_instance' => $s1 === $s2,
                'count' => count($events),
                'expression' => $events[0]->expression ?? null,
                'timezone' => $events[0]->timezone ?? null,
                'without_overlapping' => $events[0]->withoutOverlapping ?? null,
                'expires_at' => $events[0]->expiresAt ?? null,
                'command' => $events[0]->command ?? null,
                'has_inspire' => array_key_exists('inspire', $kernel->all()),
            ];
        } finally {
            foreach ($saved as $k => [$envVal, $envArr, $srvArr]) {
                if ($envVal === false) {
                    putenv($k);
                } else {
                    putenv("$k=$envVal");
                }
                if ($envArr === null) unset($_ENV[$k]); else $_ENV[$k] = $envArr;
                if ($srvArr === null) unset($_SERVER[$k]); else $_SERVER[$k] = $srvArr;
            }
        }
    };

    // 1. Default disabled
    $rDefault = $bootIsolatedSchedule([
        'RAJAONGKIR_ENABLED' => 'false',
        'RAJAONGKIR_TRACKING_ENABLED' => 'false',
        'RAJAONGKIR_TRACKING_SCHEDULER_ENABLED' => 'false',
        'RAJAONGKIR_TRACKING_INTERVAL_HOURS' => '6',
    ]);
    expect($rDefault['count'])->toBe(0)->and($rDefault['has_inspire'])->toBeTrue();

    // 2. Tracking disabled while master + scheduler enabled -> 0
    $rNoTrack = $bootIsolatedSchedule([
        'RAJAONGKIR_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_ENABLED' => 'false',
        'RAJAONGKIR_TRACKING_SCHEDULER_ENABLED' => 'true',
    ]);
    expect($rNoTrack['count'])->toBe(0);

    // 3. Scheduler disabled while master + tracking enabled -> 0
    $rNoSched = $bootIsolatedSchedule([
        'RAJAONGKIR_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_SCHEDULER_ENABLED' => 'false',
    ]);
    expect($rNoSched['count'])->toBe(0);

    // 4. All three enabled -> exactly 1 event even across repeated resolution
    $rEnabled = $bootIsolatedSchedule([
        'RAJAONGKIR_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_SCHEDULER_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_INTERVAL_HOURS' => '6',
    ]);
    expect($rEnabled['same_instance'])->toBeTrue();
    expect($rEnabled['count'])->toBe(1);
    expect($rEnabled['expression'])->toBe('0 */6 * * *');
    expect($rEnabled['timezone'])->toBe('UTC');
    expect($rEnabled['without_overlapping'])->toBeTrue();
    expect($rEnabled['expires_at'])->toBe(15);
    expect($rEnabled['command'])->toContain('shipping:poll-tracking');
    expect($rEnabled['has_inspire'])->toBeTrue();

    // 5. Invalid cadence rejected safely -> 0 events
    $rInvalid = $bootIsolatedSchedule([
        'RAJAONGKIR_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_SCHEDULER_ENABLED' => 'true',
        'RAJAONGKIR_TRACKING_INTERVAL_HOURS' => '5',
    ]);
    expect($rInvalid['count'])->toBe(0);
});

/**
 * Verify effective testing environment, DB_URL safety, and both data + lock
 * connections on a DatabaseStore BEFORE any cache read, write, lock, or cleanup.
 *
 * @return array{data_db: string, data_tz: string, lock_db: string, lock_tz: string}
 */
function assertSafeTestingDatabaseCache(CacheRepository $repo, ?string $dbUrlOverride = null): array
{
    if (!app()->environment('testing')) {
        throw new \RuntimeException('CACHE GUARD ABORTED: APP_ENV must be testing.');
    }

    $effectiveDbUrl = $dbUrlOverride ?? config('database.connections.mysql.url');
    if (is_string($effectiveDbUrl) && trim($effectiveDbUrl) !== '') {
        $parsedPath = trim((string) parse_url($effectiveDbUrl, PHP_URL_PATH), '/');
        if ($parsedPath !== 'wecare_testing') {
            throw new \RuntimeException('CACHE GUARD ABORTED: unsafe DB_URL target.');
        }
    }

    $rawStore = $repo->getStore();
    if (!($rawStore instanceof DatabaseStore)) {
        throw new \RuntimeException('CACHE GUARD ABORTED: resolved store is not DatabaseStore.');
    }

    $dataConn = $rawStore->getConnection();
    $lockConn = $rawStore->getLockConnection();

    $dataRow = $dataConn->selectOne('SELECT DATABASE() AS db, @@session.time_zone AS tz');
    $lockRow = $lockConn->selectOne('SELECT DATABASE() AS db, @@session.time_zone AS tz');

    $dataDb = $dataRow->db ?? null;
    $dataTz = $dataRow->tz ?? null;
    $lockDb = $lockRow->db ?? null;
    $lockTz = $lockRow->tz ?? null;

    if ($dataDb !== 'wecare_testing' || $lockDb !== 'wecare_testing') {
        throw new \RuntimeException("CACHE GUARD ABORTED: expected wecare_testing for data/lock connections, got {$dataDb}/{$lockDb}.");
    }

    if ($dataTz !== '+00:00' || $lockTz !== '+00:00') {
        throw new \RuntimeException("CACHE GUARD ABORTED: expected +00:00 session timezone for data/lock connections, got {$dataTz}/{$lockTz}.");
    }

    return [
        'data_db' => $dataDb,
        'data_tz' => $dataTz,
        'lock_db' => $lockDb,
        'lock_tz' => $lockTz,
    ];
}

test('E-01: cursor retention accommodates 6h, 12h, 24h, delayed daily, and 48-72h missed runs without starvation', function (array $advancesHours, string $cadenceLabel) {
    $t0 = Carbon::parse('2026-12-02 00:00:01', 'UTC');
    Carbon::setTestNow($t0);

    config([
        'services.rajaongkir.tracking.interval_hours' => in_array($cadenceLabel, ['6h', '12h', '24h'], true) ? (int) rtrim($cadenceLabel, 'h') : 24,
        'services.rajaongkir.tracking.max_candidates_per_run' => 3,
        'services.rajaongkir.tracking.max_attempts_per_run' => 2,
    ]);

    // 7 permanently invalid prioritized JNE rows: 4 undecryptable + 3 decryptable-but-invalid
    $invalidIds = [];
    $expectedRawCiphertexts = [];
    for ($i = 1; $i <= 4; $i++) {
        $s = createPollShipment('JNE', 'SYNTH-E01-UNDEC-' . $i, '01234');
        $rawCipher = 'INVALID_CIPHERTEXT_E01_' . $i;
        DB::table('shipments')->where('id', $s->id)->update(['recipient_phone_last5' => $rawCipher]);
        $invalidIds[] = $s->id;
        $expectedRawCiphertexts[$s->id] = $rawCipher;
    }
    foreach (['12', 'ABCDE', '1234'] as $idx => $badPlain) {
        $s = createPollShipment('JNE', 'SYNTH-E01-BADFMT-' . ($idx + 1), '01234');
        $encryptedInvalid = Crypt::encryptString($badPlain);
        DB::table('shipments')->where('id', $s->id)->update(['recipient_phone_last5' => $encryptedInvalid]);
        $invalidIds[] = $s->id;
        $expectedRawCiphertexts[$s->id] = $encryptedInvalid;
    }

    $valid1 = createPollShipment('JNE', 'SYNTH-E01-VAL-1', '01234');
    $valid2 = createPollShipment('J&T Express', 'SYNTH-E01-VAL-2', null);

    $dispatchedAwbs = [];
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) use (&$dispatchedAwbs) {
            $awb = $req->data()['awb'];
            $courier = $req->data()['courier'];
            $dispatchedAwbs[] = $awb;

            return Http::response([
                'meta' => ['code' => 200, 'status' => 'success'],
                'data' => [
                    'delivered' => false,
                    'summary' => ['courier_code' => $courier, 'waybill_number' => $awb, 'status' => 'ON PROCESS'],
                    'delivery_status' => ['status' => 'ON PROCESS'],
                ],
            ], 200);
        },
    ]);

    // Run 1 at T0: scans invalid #1..#3, 0 HTTP, 0 budget, cursor TTL = 604800s
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r1 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r1['scanned'])->toBe(3)->and($r1['provider_attempts'])->toBe(0)->and($r1['cursor_status'])->toBe('advanced');
    expect(app(ShippingRequestBudget::class)->snapshot()['count'])->toBe(0);

    $rawStore = Cache::store('array')->getStore();
    expect($rawStore)->toBeInstanceOf(ArrayStore::class);
    $storedEntry = $rawStore->all(false)[PollShipmentTracking::PROGRESSION_CURSOR_KEY] ?? null;
    expect($storedEntry)->not->toBeNull();
    expect((int) round($storedEntry['expiresAt'] - $t0->timestamp))->toBe(604800);
    expect(array_keys($storedEntry['value']))->toBe(['tier', 'nt', 'due', 'id', 'updated_at_utc']);

    // Run 2 after first controlled clock advance: cursor must still exist and resume at invalid #4..#6
    $t1 = $t0->copy()->addMinutes((int) round($advancesHours[0] * 60));
    Carbon::setTestNow($t1);
    $cursorBeforeRun2 = Cache::store('array')->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY);
    expect($cursorBeforeRun2)->toBeArray()->and($cursorBeforeRun2['id'])->toBe($invalidIds[2]);

    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r2 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r2['scanned'])->toBe(3)->and($r2['provider_attempts'])->toBe(0)->and($r2['cursor_status'])->toBe('advanced');
    expect(app(ShippingRequestBudget::class)->snapshot()['count'])->toBe(0);

    // Run 3 after second controlled clock advance: scans invalid #7 + both valid shipments
    $t2 = $t1->copy()->addMinutes((int) round($advancesHours[1] * 60));
    Carbon::setTestNow($t2);
    $cursorBeforeRun3 = Cache::store('array')->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY);
    expect($cursorBeforeRun3)->toBeArray()->and($cursorBeforeRun3['id'])->toBe($invalidIds[5]);

    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r3 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r3['scanned'])->toBe(3)->and($r3['provider_attempts'])->toBe(2)->and($r3['cursor_status'])->toBe('advanced');
    expect($dispatchedAwbs)->toBe(['SYNTH-E01-VAL-1', 'SYNTH-E01-VAL-2']);
    expect($valid1->fresh()->status)->toBe('dalam_perjalanan');
    expect($valid2->fresh()->status)->toBe('dalam_perjalanan');
    expect($valid1->fresh()->last_tracked_at->timestamp)->toBe($t2->timestamp);
    expect($valid2->fresh()->last_tracked_at->timestamp)->toBe($t2->timestamp);

    // Invalid rows never consumed provider HTTP or incremented failure count, and ciphertext stayed untouched
    foreach ($invalidIds as $badId) {
        $row = DB::table('shipments')->where('id', $badId)->first(['tracking_failure_count', 'recipient_phone_last5']);
        expect($row->tracking_failure_count)->toBeNull();
        expect($row->recipient_phone_last5)->toBe($expectedRawCiphertexts[$badId]);
    }
})->with([
    '6h default cadence' => [[6, 6], '6h'],
    '12h alternative cadence' => [[12, 12], '12h'],
    '24h daily cadence' => [[24, 24], '24h'],
    'delayed daily cadence (24h + 5m)' => [[24 + (5 / 60), 24 + (5 / 60)], 'delayed_24h'],
    'missed runs (48h then 72h)' => [[48, 72], 'missed_48_72h'],
]);

test('E-01: progression cursor expires safely at 7-day retention boundary and restarts without bypassing eligibility or budget', function () {
    $t0 = Carbon::parse('2026-12-02 00:00:01', 'UTC');
    Carbon::setTestNow($t0);
    config([
        'services.rajaongkir.tracking.max_candidates_per_run' => 3,
        'services.rajaongkir.tracking.max_attempts_per_run' => 2,
    ]);

    $invalidIds = [];
    for ($i = 1; $i <= 7; $i++) {
        $s = createPollShipment('JNE', 'SYNTH-EXP-' . $i, '01234');
        DB::table('shipments')->where('id', $s->id)->update(['recipient_phone_last5' => 'INVALID_CIPHERTEXT_EXP_' . $i]);
        $invalidIds[] = $s->id;
    }
    $valid = createPollShipment('J&T Express', 'SYNTH-EXP-VALID', null);

    Http::fake();

    // Run 1 stores cursor at invalid #3 with 604800s TTL
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r1 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r1['scanned'])->toBe(3)->and($r1['provider_attempts'])->toBe(0)->and($r1['cursor_status'])->toBe('advanced');

    // Past old 24h boundary (24h + 1m): cursor is STILL retained
    Carbon::setTestNow($t0->copy()->addSeconds(86460));
    expect(Cache::store('array')->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY)['id'] ?? null)->toBe($invalidIds[2]);

    // At 7-day retention boundary (604800s): ArrayStore expires cursor cleanly
    Carbon::setTestNow($t0->copy()->addSeconds(604800));
    expect(Cache::store('array')->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY))->toBeNull();

    // Beyond 7 days (604801s): Run restarts safely from beginning (invalid #1..#3) with 0 HTTP and 0 budget
    Carbon::setTestNow($t0->copy()->addSeconds(604801));
    expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
    $r2 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    expect($r2['scanned'])->toBe(3)->and($r2['provider_attempts'])->toBe(0)->and($r2['cursor_status'])->toBe('advanced');
    expect(Cache::store('array')->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY)['id'] ?? null)->toBe($invalidIds[2]);
    expect($valid->fresh()->status)->toBe('dikirim');
    Http::assertNothingSent();
});

test('D-03/E-01 guard: testing database cache connection guard fails closed on unsafe DB, timezone, or DB_URL via isolated mocks', function () {
    $mkConn = static function (string $db, string $tz): ConnectionInterface {
        $conn = Mockery::mock(ConnectionInterface::class);
        $conn->shouldReceive('selectOne')
            ->with('SELECT DATABASE() AS db, @@session.time_zone AS tz')
            ->andReturn((object) ['db' => $db, 'tz' => $tz]);

        return $conn;
    };

    $mkRepo = static function (ConnectionInterface $dataConn, ConnectionInterface $lockConn): CacheRepository {
        $store = new DatabaseStore($dataConn, 'cache', 'prefix:', 'cache_locks');
        $store->setLockConnection($lockConn);
        $repo = Mockery::mock(CacheRepository::class);
        $repo->shouldReceive('getStore')->andReturn($store);

        return $repo;
    };

    // 1. Wrong data DB (wecare_dev) rejected before any cache operation
    $badDataRepo = $mkRepo($mkConn('wecare_dev', '+00:00'), $mkConn('wecare_testing', '+00:00'));
    expect(fn () => assertSafeTestingDatabaseCache($badDataRepo, ''))->toThrow(\RuntimeException::class, 'wecare_testing');

    // 2. Wrong lock DB (wecare_dev) rejected before any cache operation
    $badLockRepo = $mkRepo($mkConn('wecare_testing', '+00:00'), $mkConn('wecare_dev', '+00:00'));
    expect(fn () => assertSafeTestingDatabaseCache($badLockRepo, ''))->toThrow(\RuntimeException::class, 'wecare_testing');

    // 3. Non-UTC session timezone rejected
    $badTzRepo = $mkRepo($mkConn('wecare_testing', '+07:00'), $mkConn('wecare_testing', '+00:00'));
    expect(fn () => assertSafeTestingDatabaseCache($badTzRepo, ''))->toThrow(\RuntimeException::class, '+00:00');

    // 4. Unsafe DB_URL rejected
    $goodRepo = $mkRepo($mkConn('wecare_testing', '+00:00'), $mkConn('wecare_testing', '+00:00'));
    expect(fn () => assertSafeTestingDatabaseCache($goodRepo, 'mysql://user:pass@127.0.0.1:3306/wecare_dev'))->toThrow(\RuntimeException::class, 'unsafe DB_URL');

    // 5. Valid wecare_testing +00:00 + empty DB_URL passes
    $verified = assertSafeTestingDatabaseCache($goodRepo, '');
    expect($verified)->toBe([
        'data_db' => 'wecare_testing',
        'data_tz' => '+00:00',
        'lock_db' => 'wecare_testing',
        'lock_tz' => '+00:00',
    ]);
});

test('E-01 database cache: guarded wecare_testing DatabaseStore persists cursor past 24h across re-resolved stores and expires after 7 days', function () {
    $t0 = Carbon::parse('2026-12-02 00:00:01', 'UTC');
    Carbon::setTestNow($t0);

    $prefix = 'e71e1_cursor_test_' . Str::lower(Str::random(10)) . ':';
    $storeName = 'e71e1_db_cursor';
    $originalStores = config('cache.stores');

    config([
        "cache.stores.{$storeName}" => [
            'driver' => 'database',
            'connection' => 'mysql',
            'table' => 'cache',
            'lock_connection' => 'mysql',
            'lock_table' => 'cache_locks',
            'lock_lottery' => [0, 100],
            'prefix' => $prefix,
        ],
        'services.rajaongkir.tracking.overlap_store' => $storeName,
        'services.rajaongkir.budget.store' => $storeName,
        'services.rajaongkir.tracking.max_candidates_per_run' => 3,
        'services.rajaongkir.tracking.max_attempts_per_run' => 2,
    ]);
    Cache::forgetDriver($storeName);

    $repo = Cache::store($storeName);
    $guardInfo = assertSafeTestingDatabaseCache($repo);
    expect($guardInfo['data_db'])->toBe('wecare_testing');
    expect($guardInfo['lock_db'])->toBe('wecare_testing');
    expect($guardInfo['data_tz'])->toBe('+00:00');
    expect($guardInfo['lock_tz'])->toBe('+00:00');

    try {
        // 7 invalid prioritized JNE rows (4 undecryptable + 3 invalid decrypted) + 2 valid later rows
        $invalidIds = [];
        for ($i = 1; $i <= 4; $i++) {
            $s = createPollShipment('JNE', 'SYNTH-DBC-UNDEC-' . $i, '01234');
            DB::table('shipments')->where('id', $s->id)->update(['recipient_phone_last5' => 'INVALID_DBC_CIPHER_' . $i]);
            $invalidIds[] = $s->id;
        }
        foreach (['12', 'ABCDE', '9999'] as $idx => $badPlain) {
            $s = createPollShipment('JNE', 'SYNTH-DBC-FMT-' . ($idx + 1), '01234');
            DB::table('shipments')->where('id', $s->id)->update(['recipient_phone_last5' => Crypt::encryptString($badPlain)]);
            $invalidIds[] = $s->id;
        }
        $valid1 = createPollShipment('JNE', 'SYNTH-DBC-VAL-1', '01234');
        $valid2 = createPollShipment('J&T Express', 'SYNTH-DBC-VAL-2', null);

        $dispatchedAwbs = [];
        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) use (&$dispatchedAwbs) {
                $awb = $req->data()['awb'];
                $courier = $req->data()['courier'];
                $dispatchedAwbs[] = $awb;

                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => [
                        'delivered' => false,
                        'summary' => ['courier_code' => $courier, 'waybill_number' => $awb, 'status' => 'ON PROCESS'],
                        'delivery_status' => ['status' => 'ON PROCESS'],
                    ],
                ], 200);
            },
        ]);

        // Run 1 at T0: establishes cursor in guarded wecare_testing.cache with expiration = T0 + 604800
        expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
        $r1 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        expect($r1['scanned'])->toBe(3)->and($r1['provider_attempts'])->toBe(0)->and($r1['cursor_status'])->toBe('advanced');
        expect($r1['overlap_lock_released'])->toBeTrue();

        $cursorRow1 = DB::connection('mysql')->table('cache')->where('key', $prefix . PollShipmentTracking::PROGRESSION_CURSOR_KEY)->first();
        expect($cursorRow1)->not->toBeNull();
        expect((int) $cursorRow1->expiration)->toBe($t0->timestamp + 604800);
        expect(DB::connection('mysql')->table('cache_locks')->where('key', 'like', $prefix . '%')->count())->toBe(0);

        // Re-resolve cache driver and advance past old 24h boundary (24h + 5m)
        Cache::forgetDriver($storeName);
        $t1 = $t0->copy()->addSeconds(86700);
        Carbon::setTestNow($t1);
        expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
        $r2 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        expect($r2['scanned'])->toBe(3)->and($r2['provider_attempts'])->toBe(0)->and($r2['cursor_status'])->toBe('advanced');
        expect(Cache::store($storeName)->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY)['id'] ?? null)->toBe($invalidIds[5]);

        // Re-resolve cache driver, advance +48h -> reaches invalid #7 + both valid shipments
        Cache::forgetDriver($storeName);
        $t2 = $t1->copy()->addHours(48);
        Carbon::setTestNow($t2);
        expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
        $r3 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        expect($r3['scanned'])->toBe(3)->and($r3['provider_attempts'])->toBe(2)->and($r3['cursor_status'])->toBe('advanced');
        expect($r3['overlap_lock_released'])->toBeTrue();
        expect($dispatchedAwbs)->toBe(['SYNTH-DBC-VAL-1', 'SYNTH-DBC-VAL-2']);
        expect(app(ShippingRequestBudget::class)->snapshot()['count'])->toBe(2);
        expect($valid1->fresh()->status)->toBe('dalam_perjalanan');
        expect($valid2->fresh()->status)->toBe('dalam_perjalanan');
        expect(DB::connection('mysql')->table('cache_locks')->where('key', 'like', $prefix . '%')->count())->toBe(0);

        // Re-resolve cache driver, advance +7d + 1s -> stored cursor expires, safe restart from beginning
        Cache::forgetDriver($storeName);
        $t3 = $t2->copy()->addSeconds(604801);
        Carbon::setTestNow($t3);
        expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
        $r4 = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        expect($r4['scanned'])->toBe(3)->and($r4['provider_attempts'])->toBe(0)->and($r4['cursor_status'])->toBe('advanced');
        expect(Cache::store($storeName)->get(PollShipmentTracking::PROGRESSION_CURSOR_KEY)['id'] ?? null)->toBe($invalidIds[2]);
    } finally {
        DB::connection('mysql')->table('cache')->where('key', 'like', $prefix . '%')->delete();
        DB::connection('mysql')->table('cache_locks')->where('key', 'like', $prefix . '%')->delete();
        expect(DB::connection('mysql')->table('cache')->where('key', 'like', $prefix . '%')->count())->toBe(0);
        expect(DB::connection('mysql')->table('cache_locks')->where('key', 'like', $prefix . '%')->count())->toBe(0);

        Cache::forgetDriver($storeName);
        config(['cache.stores' => $originalStores]);
        Cache::swap(new CacheManager(app()));
    }
});

test('D-02 command: Phase 3 synchronization persistence failure preserves provider-wide stop code and halts remaining shipments', function (int $httpStatus, string $expectedErrorCode) {
    Notification::fake();
    $paymentEvents = 0;
    Event::listen(DonationPaymentVerified::class, static function () use (&$paymentEvents): void {
        $paymentEvents++;
    });

    $t0 = Carbon::parse('2026-12-02 12:00:00', 'UTC');
    Carbon::setTestNow($t0);
    $prevTracked = $t0->copy()->subHours(8);

    $s1 = createPollShipment('J&T Express', 'SYNTH-D02P-1', null, [
        'status' => 'dalam_perjalanan',
        'last_tracked_at' => $prevTracked,
        'tracking_failure_count' => null,
        'next_tracking_attempt_at' => $t0->copy()->subHours(2),
    ]);
    $s2 = createPollShipment('J&T Express', 'SYNTH-D02P-2', null, [
        'status' => 'dikirim',
        'last_tracked_at' => $prevTracked->copy()->addHour(),
        'tracking_failure_count' => null,
        'next_tracking_attempt_at' => $t0->copy()->subHour(),
    ]);

    $armSyncFailure = false;
    $injectedFailures = 0;
    $claimedToken = null;
    $recoverPhase = false;

    Event::listen('eloquent.saved: ' . Shipment::class, static function (Shipment $model) use (&$armSyncFailure, &$injectedFailures, $s1): void {
        if ($armSyncFailure && (int) $model->id === (int) $s1->id) {
            $injectedFailures++;
            throw new \RuntimeException('Injected Phase 3 synchronization persistence failure');
        }
    });

    try {
        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/track/waybill' => function (HttpClientRequest $req) use ($s1, $httpStatus, &$armSyncFailure, &$claimedToken, &$recoverPhase, $t0) {
                if (!$recoverPhase) {
                    // Verify Phase 1 claim already committed before HTTP
                    $claimRow = DB::table('shipments')->where('id', $s1->id)->first(['tracking_attempt_token', 'last_tracking_attempt_at', 'next_tracking_attempt_at']);
                    expect($claimRow->tracking_attempt_token)->toBeString()->toHaveLength(64);
                    expect($claimRow->last_tracking_attempt_at)->toBe($t0->format('Y-m-d H:i:s'));
                    $claimedToken = $claimRow->tracking_attempt_token;
                    $armSyncFailure = true;

                    return Http::response(['meta' => ['code' => $httpStatus, 'status' => 'error']], $httpStatus);
                }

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

        expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
        $summary = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        expect($injectedFailures)->toBe(1);
        expect($summary['provider_attempts'])->toBe(1);
        expect($summary['stop_reason'])->toBe($expectedErrorCode);
        expect($summary['outcomes'])->toBe(['persistence_failed' => 1]);
        Http::assertSentCount(1);
        expect(app(ShippingRequestBudget::class)->snapshot()['count'])->toBe(1);

        // Phase 3 rollback preserved status, last_tracked_at, null failure count, and Phase 1 claim metadata
        $s1Fresh = $s1->fresh();
        expect($s1Fresh->status)->toBe('dalam_perjalanan');
        expect($s1Fresh->last_tracked_at->toIso8601ZuluString())->toBe($prevTracked->toIso8601ZuluString());
        expect($s1Fresh->tracking_failure_count)->toBeNull();
        expect($s1Fresh->tracking_attempt_token)->toBe($claimedToken);
        expect($s1Fresh->next_tracking_attempt_at->timestamp)->toBe($t0->copy()->addSeconds(120)->timestamp);

        // Second shipment received zero HTTP and remained untouched
        $s2Fresh = $s2->fresh();
        expect($s2Fresh->status)->toBe('dikirim');
        expect($s2Fresh->last_tracked_at->toIso8601ZuluString())->toBe($prevTracked->copy()->addHour()->toIso8601ZuluString());
        expect($s2Fresh->tracking_attempt_token)->toBeNull();

        // Zero financial/notification side effects
        expect($s1Fresh->Donation->fresh()->status)->toBe('menunggu_konfirmasi');
        expect((int) $s1Fresh->Donation->Campaign->fresh()->terkumpul_barang)->toBe(0);
        expect($paymentEvents)->toBe(0);
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        // Bounded claim recovery after claim_timeout_seconds (121s) recovers s1 cleanly
        $armSyncFailure = false;
        $recoverPhase = true;
        Carbon::setTestNow($t0->copy()->addSeconds(121));
        expect(Artisan::call('shipping:poll-tracking'))->toBe(0);
        expect($s1->fresh()->status)->toBe('diterima');
        expect($s1->fresh()->tracking_attempt_token)->toBeNull();
        expect($s2->fresh()->status)->toBe('diterima');
    } finally {
        $armSyncFailure = false;
        Event::forget('eloquent.saved: ' . Shipment::class);
        Event::forget(DonationPaymentVerified::class);
    }
})->with([
    'HTTP 429 rate_limited' => [429, 'rate_limited'],
    'HTTP 401 authentication_failed' => [401, 'authentication_failed'],
]);
