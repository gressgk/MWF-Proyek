<?php

use App\Models\Campaign;
use App\Models\Category;
use App\Models\User;
use App\Services\ShippingQuoteService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
    Carbon::setTestNow();
    Cache::store('array')->flush();
    config([
        'services.rajaongkir.enabled' => false,
        'services.rajaongkir.api_key' => null,
        'services.rajaongkir.cache.store' => null,
        'services.rajaongkir.budget.store' => null,
    ]);
});

function createCategoryForCampaignForm(): Category
{
    return Category::create([
        'nama' => 'Bencana Alam ' . Str::random(5),
        'slug' => 'bencana-' . Str::random(6),
        'icon' => 'bi-tsunami',
    ]);
}

function fakeDestinationSearch(int $id = 68423, string $label = 'BANDUNG WETAN, BANDUNG, JAWA BARAT'): void
{
    Http::fake([
        'https://rajaongkir.komerce.id/api/v1/destination/domestic-destination*' => Http::response([
            'meta' => ['code' => 200, 'status' => 'success'],
            'data' => [[
                'id' => $id,
                'label' => $label,
                'province_name' => 'JAWA BARAT',
                'city_name' => 'BANDUNG',
                'district_name' => 'BANDUNG WETAN',
                'subdistrict_name' => 'CITARUM',
                'zip_code' => '40115',
            ]],
        ], 200),
    ]);
}

test('Group C: approved recipient creates goods-capable campaign with authoritative selection token and preserves pending_approval status', function () {
    fakeDestinationSearch(68423, 'BANDUNG WETAN, BANDUNG, JAWA BARAT');

    $mitra = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $category = createCategoryForCampaignForm();

    $locResp = $this->actingAs($mitra)->getJson(route('mitra.campaign.shipping.locations') . '?q=bandung');
    $locResp->assertStatus(200);
    $token = $locResp->json('items.0.selection_token');

    $resp = $this->actingAs($mitra)->post(route('mitra.campaign.store'), [
        'judul' => 'Campaign Barang Dengan Tujuan',
        'deskripsi' => 'Deskripsi lengkap campaign barang.',
        'category_id' => $category->id,
        'tipe_bantuan' => 'barang',
        'target_barang' => 50,
        'satuan_barang' => 'paket',
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->toDateString(),
        'tanggal_selesai' => now()->addDays(10)->toDateString(),
        'shipping_destination_token' => $token,
        // Tampered raw fields MUST be ignored
        'shipping_destination_id' => 999999,
        'shipping_destination_label' => 'PALSU',
    ]);

    $resp->assertRedirect(route('mitra.campaign.index'));

    $created = Campaign::where('judul', 'Campaign Barang Dengan Tujuan')->firstOrFail();
    expect($created->shipping_destination_id)->toBe(68423);
    expect($created->shipping_destination_label)->toBe('BANDUNG WETAN, BANDUNG, JAWA BARAT');
    expect($created->status)->toBe('pending_approval');
});

test('Group C: creates money-only campaign without destination and allows goods campaign without destination when omitted or disabled', function () {
    Http::fake();
    $mitra = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $category = createCategoryForCampaignForm();

    $this->actingAs($mitra)->post(route('mitra.campaign.store'), [
        'judul' => 'Campaign Uang Saja',
        'deskripsi' => 'Deskripsi campaign uang.',
        'category_id' => $category->id,
        'tipe_bantuan' => 'uang',
        'target_nominal' => 500000,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->toDateString(),
        'tanggal_selesai' => now()->addDays(10)->toDateString(),
    ])->assertRedirect(route('mitra.campaign.index'));

    $moneyCampaign = Campaign::where('judul', 'Campaign Uang Saja')->firstOrFail();
    expect($moneyCampaign->shipping_destination_id)->toBeNull();
    expect($moneyCampaign->shipping_destination_label)->toBeNull();

    // Goods campaign without destination (e.g. integration disabled)
    config(['services.rajaongkir.enabled' => false]);
    $this->actingAs($mitra)->post(route('mitra.campaign.store'), [
        'judul' => 'Campaign Barang Tanpa Tujuan',
        'deskripsi' => 'Deskripsi campaign barang tanpa tujuan.',
        'category_id' => $category->id,
        'tipe_bantuan' => 'keduanya',
        'target_nominal' => 100000,
        'target_barang' => 20,
        'satuan_barang' => 'dus',
        'urgensi' => 'mendesak',
        'tanggal_mulai' => now()->toDateString(),
        'tanggal_selesai' => now()->addDays(10)->toDateString(),
    ])->assertRedirect(route('mitra.campaign.index'));

    $goodsCampaign = Campaign::where('judul', 'Campaign Barang Tanpa Tujuan')->firstOrFail();
    expect($goodsCampaign->shipping_destination_id)->toBeNull();
    Http::assertNothingSent();
});

test('Group C: owner edits preserve, update, or clear destination, transition to uang clears destination, and tampered/cross-user/expired tokens fail closed', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));
    fakeDestinationSearch(77001, 'SURABAYA GUBENG, SURABAYA');

    $owner = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $otherMitra = User::factory()->penerima()->create(['status_verifikasi' => 'approved']);
    $unapproved = User::factory()->penerima()->create(['status_verifikasi' => 'pending']);
    $category = createCategoryForCampaignForm();

    $campaign = Campaign::create([
        'user_id' => $owner->id,
        'category_id' => $category->id,
        'judul' => 'Campaign Awal Aktif',
        'slug' => 'campaign-awal-aktif-' . Str::random(6),
        'deskripsi' => 'Deskripsi awal.',
        'tipe_bantuan' => 'barang',
        'target_barang' => 30,
        'satuan_barang' => 'pcs',
        'shipping_destination_id' => 68423,
        'shipping_destination_label' => 'BANDUNG WETAN, BANDUNG',
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(10)->toDateString(),
        'status' => 'aktif',
    ]);

    $baseUpdatePayload = [
        'judul' => 'Campaign Awal Aktif',
        'deskripsi' => 'Deskripsi diperbarui.',
        'category_id' => $category->id,
        'tipe_bantuan' => 'barang',
        'target_barang' => 35,
        'satuan_barang' => 'pcs',
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(10)->toDateString(),
    ];

    // 1. Unapproved recipient cannot bypass creation policy
    $this->actingAs($unapproved)->post(route('mitra.campaign.store'), array_merge($baseUpdatePayload, ['judul' => 'Bypass']))->assertStatus(403);

    // 2. Unrelated recipient cannot update destination
    $this->actingAs($otherMitra)->put(route('mitra.campaign.update', $campaign->id), $baseUpdatePayload)->assertStatus(403);

    // 3. Unrelated edit preserves existing destination and active status
    $this->actingAs($owner)->put(route('mitra.campaign.update', $campaign->id), $baseUpdatePayload)->assertRedirect(route('mitra.campaign.index'));
    $campaign->refresh();
    expect($campaign->shipping_destination_id)->toBe(68423);
    expect($campaign->shipping_destination_label)->toBe('BANDUNG WETAN, BANDUNG');
    expect($campaign->status)->toBe('aktif');

    // 4. Invalid token, wrong-user token, and expired token are rejected without altering destination
    $otherLoc = $this->actingAs($owner)->getJson(route('mitra.campaign.edit.shipping.locations', $campaign->id) . '?q=surabaya');
    $ownerEditToken = $otherLoc->json('items.0.selection_token');

    $wrongPurposeToken = $this->actingAs($owner)->getJson(route('mitra.campaign.shipping.locations') . '?q=surabaya')->json('items.0.selection_token');

    $this->actingAs($owner)->put(route('mitra.campaign.update', $campaign->id), array_merge($baseUpdatePayload, [
        'shipping_destination_token' => str_repeat('f', 64),
    ]))->assertSessionHasErrors('shipping_destination_token');

    $this->actingAs($owner)->put(route('mitra.campaign.update', $campaign->id), array_merge($baseUpdatePayload, [
        'shipping_destination_token' => $wrongPurposeToken,
    ]))->assertSessionHasErrors('shipping_destination_token');

    Carbon::setTestNow(Carbon::parse('2026-12-02 10:16:00', 'UTC'));
    $this->actingAs($owner)->put(route('mitra.campaign.update', $campaign->id), array_merge($baseUpdatePayload, [
        'shipping_destination_token' => $ownerEditToken,
    ]))->assertSessionHasErrors('shipping_destination_token');
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));

    // 5. Valid owner update changes destination
    $freshEditToken = $this->actingAs($owner)->getJson(route('mitra.campaign.edit.shipping.locations', $campaign->id) . '?q=surabaya')->json('items.0.selection_token');
    $this->actingAs($owner)->put(route('mitra.campaign.update', $campaign->id), array_merge($baseUpdatePayload, [
        'shipping_destination_token' => $freshEditToken,
    ]))->assertRedirect(route('mitra.campaign.index'));
    $campaign->refresh();
    expect($campaign->shipping_destination_id)->toBe(77001);
    expect($campaign->shipping_destination_label)->toBe('SURABAYA GUBENG, SURABAYA');

    // 6. Explicit destination removal clears fields
    $this->actingAs($owner)->put(route('mitra.campaign.update', $campaign->id), array_merge($baseUpdatePayload, [
        'clear_shipping_destination' => '1',
    ]))->assertRedirect(route('mitra.campaign.index'));
    $campaign->refresh();
    expect($campaign->shipping_destination_id)->toBeNull();
    expect($campaign->shipping_destination_label)->toBeNull();

    // 7. Re-set then transition to money-only ('uang') clears destination
    $freshEditToken2 = $this->actingAs($owner)->getJson(route('mitra.campaign.edit.shipping.locations', $campaign->id) . '?q=surabaya')->json('items.0.selection_token');
    $this->actingAs($owner)->put(route('mitra.campaign.update', $campaign->id), array_merge($baseUpdatePayload, [
        'shipping_destination_token' => $freshEditToken2,
    ]))->assertRedirect(route('mitra.campaign.index'));
    expect($campaign->fresh()->shipping_destination_id)->toBe(77001);

    $this->actingAs($owner)->put(route('mitra.campaign.update', $campaign->id), array_merge($baseUpdatePayload, [
        'tipe_bantuan' => 'uang',
        'target_nominal' => 250000,
        'target_barang' => null,
        'satuan_barang' => null,
    ]))->assertRedirect(route('mitra.campaign.index'));
    $campaign->refresh();
    expect($campaign->shipping_destination_id)->toBeNull();
    expect($campaign->shipping_destination_label)->toBeNull();
});
