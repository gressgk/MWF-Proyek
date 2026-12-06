<?php

use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\User;
use App\Services\RajaOngkirShippingClient;
use App\Services\ShipmentTrackingService;
use App\Services\ShippingRequestBudget;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

test('Group G: genuine root transaction boundary verifies zero open DB transactions and zero held budget locks during tracking HTTP', function () {
    expect(app()->environment())->toBe('testing');
    expect(config('database.default'))->toBe('mysql');
    expect(config('database.connections.mysql.database'))->toBe('wecare_testing');
    $effective = DB::connection('mysql')->selectOne('SELECT DATABASE() AS db, @@session.time_zone AS tz');
    expect($effective->db ?? null)->toBe('wecare_testing');
    expect($effective->tz ?? null)->toBe('+00:00');
    expect(DB::transactionLevel())->toBe(0);

    Http::preventStrayRequests();
    Log::spy();

    config([
        'services.rajaongkir.enabled' => true,
        'services.rajaongkir.tracking.enabled' => true,
        'services.rajaongkir.api_key' => 'TEST_ONLY_RAJAONGKIR_KEY',
        'services.rajaongkir.base_url' => 'https://rajaongkir.komerce.id/api/v1',
        'services.rajaongkir.connect_timeout' => 3,
        'services.rajaongkir.timeout' => 8,
        'services.rajaongkir.budget.store' => 'mocked_tx_budget',
        'services.rajaongkir.budget.max_attempts_per_24h' => 60,
        'services.rajaongkir.budget.tracking_ceiling' => 30,
        'services.rajaongkir.budget.tracking_protected_capacity' => 30,
        'services.rajaongkir.budget.lock_wait_seconds' => 0,
    ]);

    $createdIds = [];
    try {
        $penerima = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
        $createdIds['users'][] = $penerima->id;
        $donatur = User::factory()->donatur()->create();
        $createdIds['users'][] = $donatur->id;
        $cat = Category::create(['nama' => 'Cat TX ' . Str::random(5), 'slug' => 'cat-tx-' . Str::random(6), 'icon' => 'bi-box']);
        $createdIds['categories'][] = $cat->id;
        $itemCat = ItemCategory::create(['nama' => 'Item TX ' . Str::random(5), 'slug' => 'item-tx-' . Str::random(6)]);
        $createdIds['item_categories'][] = $itemCat->id;

        $campaign = Campaign::create([
            'user_id' => $penerima->id,
            'category_id' => $cat->id,
            'judul' => 'Campaign TX Boundary',
            'slug' => 'camp-tx-' . Str::random(8),
            'deskripsi' => 'Boundary test',
            'tipe_bantuan' => 'barang',
            'target_barang' => 10,
            'satuan_barang' => 'pcs',
            'urgensi' => 'biasa',
            'tanggal_mulai' => now('UTC')->toDateString(),
            'tanggal_selesai' => now('UTC')->addDays(5)->toDateString(),
            'status' => 'aktif',
        ]);
        $createdIds['campaigns'][] = $campaign->id;

        $donation = Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donatur->id,
            'jenis' => 'barang',
            'is_anonim' => false,
            'item_category_id' => $itemCat->id,
            'nama_barang' => 'Barang TX',
            'jumlah_barang' => 1,
            'satuan_barang' => 'pcs',
            'foto_barang' => 'donations/items/tx.jpg',
            'metode_pengiriman' => 'dikirim_sendiri',
            'status' => 'menunggu_konfirmasi',
        ]);
        $createdIds['donations'][] = $donation->id;

        $shipment = Shipment::create([
            'donation_id' => $donation->id,
            'ekspedisi' => 'JNE',
            'no_resi' => 'SYNTH-TX-001',
            'status' => 'dikirim',
            'recipient_phone_last5' => '01234',
        ]);
        $createdIds['shipments'][] = $shipment->id;

        $events = [];
        $budgetLockHeld = false;

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturnUsing(function () use (&$events, &$budgetLockHeld, $shipment) {
            expect(DB::transactionLevel())->toBe(0);
            // Verify Phase 1 attempt claim ALREADY committed to DB before budget lock acquisition
            $claimRow = DB::table('shipments')->where('id', $shipment->id)->first(['tracking_attempt_token', 'last_tracking_attempt_at']);
            expect($claimRow->tracking_attempt_token)->toBeString()->toHaveLength(64);
            $budgetLockHeld = true;
            $events[] = 'claim_committed';
            $events[] = 'budget_lock_acquired';

            return true;
        });
        $lock->shouldReceive('release')->once()->andReturnUsing(function () use (&$events, &$budgetLockHeld) {
            $budgetLockHeld = false;
            $events[] = 'budget_lock_released';

            return true;
        });

        $store = Mockery::mock(Repository::class);
        $store->shouldReceive('lock')->once()->andReturn($lock);
        $store->shouldReceive('get')->once()->andReturnUsing(function () use (&$events, &$budgetLockHeld) {
            expect($budgetLockHeld)->toBeTrue();
            $events[] = 'budget_read';

            return [];
        });
        $store->shouldReceive('put')->once()->andReturnUsing(function () use (&$events, &$budgetLockHeld) {
            expect($budgetLockHeld)->toBeTrue();
            $events[] = 'budget_written';

            return true;
        });
        Cache::shouldReceive('store')->with('mocked_tx_budget')->once()->andReturn($store);

        Http::fake([
            'https://rajaongkir.komerce.id/api/v1/track/waybill' => function () use (&$events, &$budgetLockHeld) {
                expect(DB::transactionLevel())->toBe(0);
                expect($budgetLockHeld)->toBeFalse();
                $events[] = 'http_invoked_tx_level_0';

                return Http::response([
                    'meta' => ['code' => 200, 'status' => 'success'],
                    'data' => [
                        'delivered' => true,
                        'summary' => ['courier_code' => 'jne', 'waybill_number' => 'SYNTH-TX-001', 'status' => 'DELIVERED'],
                        'delivery_status' => ['status' => 'DELIVERED'],
                    ],
                ], 200);
            },
        ]);

        $svc = new ShipmentTrackingService(new RajaOngkirShippingClient(null, new ShippingRequestBudget()), new \App\Services\CourierMapper());
        $res = $svc->trackShipment($shipment->id);
        $events[] = 'sync_committed';

        expect(DB::transactionLevel())->toBe(0);
        expect($res['ok'])->toBeTrue()->and($res['outcome'])->toBe('delivered');
        expect($shipment->fresh()->status)->toBe('diterima');
        expect($events)->toBe([
            'claim_committed',
            'budget_lock_acquired',
            'budget_read',
            'budget_written',
            'budget_lock_released',
            'http_invoked_tx_level_0',
            'sync_committed',
        ]);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        Cache::swap(new \Illuminate\Cache\CacheManager(app()));
        config([
            'services.rajaongkir.enabled' => false,
            'services.rajaongkir.tracking.enabled' => false,
            'services.rajaongkir.api_key' => null,
            'services.rajaongkir.budget.store' => null,
        ]);
        if (!empty($createdIds['shipments'])) {
            DB::table('shipments')->whereIn('id', $createdIds['shipments'])->delete();
        }
        if (!empty($createdIds['donations'])) {
            DB::table('donations')->whereIn('id', $createdIds['donations'])->delete();
        }
        if (!empty($createdIds['campaigns'])) {
            DB::table('campaigns')->whereIn('id', $createdIds['campaigns'])->delete();
        }
        if (!empty($createdIds['item_categories'])) {
            DB::table('item_categories')->whereIn('id', $createdIds['item_categories'])->delete();
        }
        if (!empty($createdIds['categories'])) {
            DB::table('categories')->whereIn('id', $createdIds['categories'])->delete();
        }
        if (!empty($createdIds['users'])) {
            DB::table('users')->whereIn('id', $createdIds['users'])->delete();
        }
    }
});
