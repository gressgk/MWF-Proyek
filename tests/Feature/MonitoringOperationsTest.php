<?php

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function () {
    if (config('database.default') !== 'mysql'
        || config('database.connections.mysql.database') !== 'wecare_testing') {
        throw new RuntimeException('SAFETY: monitoring tests require mysql/wecare_testing, never the main WeCare database.');
    }
});

function monitorTestUser(string $role): User
{
    return User::factory()->create([
        'role' => $role,
        'status_verifikasi' => $role === 'penerima' ? 'approved' : null,
    ]);
}

function monitorTestCampaign(User $owner): Campaign
{
    return Campaign::create([
        'user_id' => $owner->id,
        'judul' => 'Pemulihan ' . Str::random(10),
        'slug' => 'monitor-' . Str::lower(Str::random(16)),
        'deskripsi' => 'Campaign khusus pengujian monitoring.',
        'tipe_bantuan' => 'keduanya',
        'target_nominal' => 1000000,
        'target_barang' => '100',
        'satuan_barang' => 'pcs',
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addMonth()->toDateString(),
        'status' => 'aktif',
    ]);
}

function monitorTestDonation(Campaign $campaign, User $donor, array $overrides = []): Donation
{
    return Donation::create(array_merge([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 80000,
        'is_anonim' => false,
        'status' => 'terverifikasi',
        'order_id' => 'MONITOR-' . Str::upper(Str::random(16)),
    ], $overrides));
}

test('monitoring is only accessible to admin users', function () {
    $this->get(route('admin.monitoring-donasi'))->assertRedirect(route('login'));
    $this->get(route('admin.monitoring-donasi.export'))->assertRedirect(route('login'));

    foreach (['donatur', 'penerima'] as $role) {
        $user = monitorTestUser($role);
        $this->actingAs($user)->get(route('admin.monitoring-donasi'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.monitoring-donasi.export'))->assertForbidden();
    }
});

test('admin can filter by status, search, and transaction date', function () {
    $admin = monitorTestUser('admin');
    $owner = monitorTestUser('penerima');
    $donor = monitorTestUser('donatur');
    $campaign = monitorTestCampaign($owner);
    $verified = monitorTestDonation($campaign, $donor, [
        'nominal' => 350000, 'order_id' => 'MON-VER-' . Str::upper(Str::random(12)),
    ]);
    $pending = monitorTestDonation($campaign, $donor, [
        'status' => 'menunggu_pembayaran',
        'order_id' => 'MON-PEN-' . Str::upper(Str::random(12)),
    ]);

    $this->actingAs($admin)->get(route('admin.monitoring-donasi', [
        'jenis' => 'uang',
        'status' => 'terverifikasi',
        'cari' => $verified->order_id,
        'tanggal_dari' => now()->subDay()->format('Y-m-d'),
        'tanggal_sampai' => now()->addDay()->format('Y-m-d'),
    ]))->assertOk()
        ->assertSeeText($verified->order_id)
        ->assertDontSeeText($pending->order_id)
        ->assertSee('Ekspor CSV');
});

test('invalid date range and invalid donation status are rejected', function () {
    $admin = monitorTestUser('admin');

    $this->actingAs($admin)->get(route('admin.monitoring-donasi', [
        'tanggal_dari' => '2026-12-05', 'tanggal_sampai' => '2026-11-01',
    ]))->assertRedirect()->assertSessionHasErrors('tanggal_sampai');

    $this->actingAs($admin)->get(route('admin.monitoring-donasi.export', [
        'status' => 'approved',
    ]))->assertRedirect()->assertSessionHasErrors('status');
});

test('admin can download filtered CSV without exposing credentials', function () {
    $admin = monitorTestUser('admin');
    $owner = monitorTestUser('penerima');
    $donor = monitorTestUser('donatur');
    $campaign = monitorTestCampaign($owner);
    $included = monitorTestDonation($campaign, $donor, [
        'status' => 'terverifikasi',
        'snap_token' => 'SECRET_SNAP_TOKEN',
        'idempotency_key' => 'SECRET_IDEMPOTENCY',
        'payment_status_detail' => 'settlement',
        'webhook_transaction_status' => 'settlement',
    ]);
    $excluded = monitorTestDonation($campaign, $donor, ['status' => 'gagal']);

    $response = $this->actingAs($admin)->get(route('admin.monitoring-donasi.export', [
        'status' => 'terverifikasi', 'cari' => $included->order_id,
    ]));
    $response->assertOk()->assertDownload();
    $csv = $response->streamedContent();

    expect($csv)->toContain($included->order_id)
        ->not->toContain($excluded->order_id)
        ->not->toContain('SECRET_SNAP_TOKEN')
        ->not->toContain('SECRET_IDEMPOTENCY');
});

test('CSV export neutralizes spreadsheet formulas in donor-controlled fields', function () {
    $admin = monitorTestUser('admin');
    $owner = monitorTestUser('penerima');
    $donor = monitorTestUser('donatur');
    $donor->update(['name' => '=HYPERLINK("https://example.invalid")']);
    $campaign = monitorTestCampaign($owner);
    $donation = monitorTestDonation($campaign, $donor);

    $response = $this->actingAs($admin)->get(route('admin.monitoring-donasi.export', [
        'cari' => $donation->order_id,
    ]));
    $response->assertOk();
    expect($response->streamedContent())->toContain("'=HYPERLINK");
});

test('monitoring detail only shows public payment metadata to admin', function () {
    $admin = monitorTestUser('admin');
    $owner = monitorTestUser('penerima');
    $donor = monitorTestUser('donatur');
    $campaign = monitorTestCampaign($owner);
    $donation = monitorTestDonation($campaign, $donor, [
        'payment_status_detail' => 'settlement',
        'webhook_transaction_status' => 'settlement',
        'webhook_fraud_status' => 'accept',
        'snap_token' => 'SECRET_NEVER_RENDER',
    ]);

    $this->actingAs($admin)->get(route('admin.monitoring-donasi', ['cari' => $donation->order_id]))
        ->assertOk()->assertSeeText($donation->order_id)
        ->assertSeeText('webhook')
        ->assertDontSee('SECRET_NEVER_RENDER');
});

test('donation search only returns matching records rather than every donation', function () {
    $admin = monitorTestUser('admin');
    $owner = monitorTestUser('penerima');
    $donor = monitorTestUser('donatur');
    $campaign = monitorTestCampaign($owner);
    $first = monitorTestDonation($campaign, $donor);
    $other = monitorTestDonation($campaign, $donor);

    $this->actingAs($admin)->get(route('admin.monitoring-donasi', ['cari' => $first->order_id]))
        ->assertOk()->assertSeeText($first->order_id)->assertDontSeeText($other->order_id);
});
