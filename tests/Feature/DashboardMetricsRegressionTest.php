<?php

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function () {
    if (config('database.default') !== 'mysql'
        || config('database.connections.mysql.database') !== 'wecare_testing') {
        throw new RuntimeException('SAFETY: dashboard tests require a separate MySQL wecare_testing database.');
    }
});

function dashboardTestCampaign(User $owner, string $status = 'aktif'): Campaign
{
    return Campaign::create([
        'user_id' => $owner->id,
        'judul' => 'Audit ' . Str::random(12),
        'slug' => 'audit-' . Str::lower(Str::random(18)),
        'deskripsi' => 'Internal Dashboard Regression',
        'tipe_bantuan' => 'keduanya',
        'target_nominal' => 2000000,
        'target_barang' => '100',
        'satuan_barang' => 'pcs',
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDays(2)->toDateString(),
        'tanggal_selesai' => now()->addMonth()->toDateString(),
        'status' => $status,
    ]);
}

function dashboardTestDonation(Campaign $campaign, User $donor, array $attributes): Donation
{
    return Donation::create(array_merge([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 25000,
        'status' => 'terverifikasi',
        'is_anonim' => false,
        'order_id' => 'DB-' . Str::upper(Str::random(16)),
    ], $attributes));
}

test('admin counts real roles, active campaigns, and only verified money', function () {
    $donorsBefore = User::where('role', 'donatur')->count();
    $ownersBefore = User::where('role', 'penerima')->count();
    $activeBefore = Campaign::where('status', 'aktif')->count();
    $verifiedBefore = (float) Donation::where('jenis', 'uang')->where('status', 'terverifikasi')->sum('nominal');

    $admin = User::factory()->create(['role' => 'admin']);
    $owner = User::factory()->create(['role' => 'penerima']);
    $donor = User::factory()->create(['role' => 'donatur']);
    $campaign = dashboardTestCampaign($owner);
    dashboardTestDonation($campaign, $donor, ['nominal' => 48000]);
    dashboardTestDonation($campaign, $donor, ['nominal' => 750000, 'status' => 'menunggu_pembayaran']);
    dashboardTestDonation($campaign, $donor, ['nominal' => 150000, 'status' => 'gagal']);

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('totalDonatur', $donorsBefore + 1)
        ->assertViewHas('totalPenerima', $ownersBefore + 1)
        ->assertViewHas('totalCampaignAktif', $activeBefore + 1)
        ->assertViewHas('totalDana', fn ($sum) => abs((float) $sum - $verifiedBefore - 48000) < 0.01);
});

test('dashboard graph always includes 12 calendar month labels', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('donasiPerBulan', fn ($months) => $months->count() === 12
            && $months->first()->label === now()->startOfMonth()->subMonths(11)->format('m/Y')
            && $months->last()->label === now()->format('m/Y'));
});

test('mitra dashboard never includes another mitra donations or campaigns', function () {
    $ownerA = User::factory()->create(['role' => 'penerima', 'status_verifikasi' => 'approved']);
    $ownerB = User::factory()->create(['role' => 'penerima', 'status_verifikasi' => 'approved']);
    $donor = User::factory()->create(['role' => 'donatur']);
    $campaignA = dashboardTestCampaign($ownerA);
    $campaignB = dashboardTestCampaign($ownerB);
    dashboardTestDonation($campaignA, $donor, ['nominal' => 68000]);
    dashboardTestDonation($campaignB, $donor, ['nominal' => 999999]);
    dashboardTestDonation($campaignA, $donor, [
        'jenis' => 'barang', 'nominal' => null, 'status' => 'terverifikasi',
        'jumlah_barang' => 5, 'nama_barang' => 'Buku', 'satuan_barang' => 'pcs', 'order_id' => null,
    ]);
    dashboardTestDonation($campaignB, $donor, [
        'jenis' => 'barang', 'nominal' => null, 'status' => 'terverifikasi',
        'jumlah_barang' => 900, 'nama_barang' => 'Tas', 'satuan_barang' => 'pcs', 'order_id' => null,
    ]);

    $this->actingAs($ownerA)->get(route('mitra.dashboard'))
        ->assertOk()->assertViewHas('totalCampaignAktif', 1)
        ->assertViewHas('totalDana', fn ($sum) => (float) $sum === 68000.0)
        ->assertViewHas('totalBarang', fn ($count) => (int) $count === 5)
        ->assertSeeText($campaignA->judul)
        ->assertDontSeeText($campaignB->judul);
});

test('role middleware blocks donor from dashboards of other roles', function () {
    $donor = User::factory()->create(['role' => 'donatur']);
    $this->actingAs($donor)->get(route('admin.dashboard'))->assertForbidden();
    $this->actingAs($donor)->get(route('mitra.dashboard'))->assertForbidden();
});

test('admin dashboard shows distinct pending, failed and awaiting-item counts', function () {
    $pendingBefore = Donation::where('jenis', 'uang')->where('status', 'menunggu_pembayaran')->count();
    $failedBefore = Donation::where('jenis', 'uang')->where('status', 'gagal')->count();
    $itemBefore = Donation::where('jenis', 'barang')->where('status', 'menunggu_konfirmasi')->count();

    $admin = User::factory()->create(['role' => 'admin']);
    $owner = User::factory()->create(['role' => 'penerima']);
    $donor = User::factory()->create(['role' => 'donatur']);
    $campaign = dashboardTestCampaign($owner);
    dashboardTestDonation($campaign, $donor, ['status' => 'menunggu_pembayaran']);
    dashboardTestDonation($campaign, $donor, ['status' => 'gagal']);
    dashboardTestDonation($campaign, $donor, [
        'jenis' => 'barang', 'nominal' => null, 'status' => 'menunggu_konfirmasi',
        'nama_barang' => 'Buku gambar', 'jumlah_barang' => 2,
        'satuan_barang' => 'pcs', 'order_id' => null,
    ]);

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('jumlahDonasiUangPending', $pendingBefore + 1)
        ->assertViewHas('jumlahDonasiUangGagal', $failedBefore + 1)
        ->assertViewHas('jumlahDonasiBarangMenunggu', $itemBefore + 1)
        ->assertSeeText('Ringkasan Transaksi yang Perlu Ditindaklanjuti');
});
