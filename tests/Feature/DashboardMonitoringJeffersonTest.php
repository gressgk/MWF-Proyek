<?php

/**
 * Regression Dashboard + Monitoring Jefferson.
 * HANYA untuk MySQL `wecare_testing`, dengan skema terpisah dan lengkap.
 * tests/Pest.php proyek sudah mengaktifkan DatabaseTransactions.
 */

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    $database = config('database.connections.mysql.database');
    if ($database !== 'wecare_testing') {
        throw new RuntimeException("SAFETY: DashboardMonitoringJeffersonTest hanya boleh berjalan pada wecare_testing (saat ini: {$database}).");
    }
});

function jejeQaUser(string $role): User
{
    return User::factory()->create([
        'role' => $role,
        'status_verifikasi' => $role === 'penerima' ? 'approved' : null,
    ]);
}

function jejeQaCampaign(User $owner, string $status = 'aktif'): Campaign
{
    $judul = 'QA Jefferson ' . Str::upper(Str::random(10));

    return Campaign::create([
        'user_id' => $owner->id,
        'judul' => $judul,
        'slug' => 'qa-jeje-' . strtolower(Str::random(14)),
        'deskripsi' => 'Kampanye untuk regression test Monitoring.',
        'tipe_bantuan' => 'keduanya',
        'target_nominal' => 2500000,
        'terkumpul_nominal' => 0,
        'target_barang' => '100',
        'satuan_barang' => 'pcs',
        'terkumpul_barang' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(30)->toDateString(),
        'status' => $status,
    ]);
}

function jejeQaDonation(Campaign $campaign, User $donor, array $overrides = []): Donation
{
    return Donation::create(array_merge([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 120000,
        'is_anonim' => false,
        'is_recurring' => false,
        'status' => 'terverifikasi',
        'order_id' => 'JEJE-QA-' . Str::upper(Str::random(14)),
    ], $overrides));
}

test('admin dashboard counts real users and verified money only', function () {
    $donorBefore = User::where('role', 'donatur')->count();
    $mitraBefore = User::where('role', 'penerima')->count();
    $verifiedBefore = (float) Donation::where('jenis', 'uang')->where('status', 'terverifikasi')->sum('nominal');
    $activeBefore = Campaign::where('status', 'aktif')->count();
    $pendingBefore = Campaign::where('status', 'pending_approval')->count();

    $admin = jejeQaUser('admin');
    $mitra = jejeQaUser('penerima');
    $donor = jejeQaUser('donatur');
    $active = jejeQaCampaign($mitra);
    jejeQaCampaign($mitra, 'pending_approval');
    jejeQaDonation($active, $donor, ['nominal' => 123000]);
    jejeQaDonation($active, $donor, ['nominal' => 99000, 'status' => 'menunggu_pembayaran']);
    jejeQaDonation($active, $donor, ['nominal' => 9000, 'status' => 'gagal']);

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('totalDonatur', $donorBefore + 1)
        ->assertViewHas('totalPenerima', $mitraBefore + 1)
        ->assertViewHas('totalCampaignAktif', $activeBefore + 1)
        ->assertViewHas('totalCampaignPending', $pendingBefore + 1)
        ->assertViewHas('totalDana', fn ($total) => abs((float) $total - ($verifiedBefore + 123000)) < 0.01);
});

test('mitra dashboard scopes money items alerts and recent campaigns to owner', function () {
    $ownerA = jejeQaUser('penerima');
    $ownerB = jejeQaUser('penerima');
    $donor = jejeQaUser('donatur');
    $campaignA = jejeQaCampaign($ownerA);
    $campaignB = jejeQaCampaign($ownerB);
    $rejectedA = jejeQaCampaign($ownerA, 'ditolak');

    jejeQaDonation($campaignA, $donor, ['nominal' => 70000]);
    jejeQaDonation($campaignA, $donor, ['nominal' => 700000, 'status' => 'menunggu_pembayaran']);
    jejeQaDonation($campaignB, $donor, ['nominal' => 999999]);
    jejeQaDonation($campaignA, $donor, [
        'jenis' => 'barang', 'nominal' => null, 'status' => 'terverifikasi',
        'nama_barang' => 'Alat tulis', 'jumlah_barang' => 3, 'satuan_barang' => 'pcs', 'order_id' => null,
    ]);
    jejeQaDonation($campaignA, $donor, [
        'jenis' => 'barang', 'nominal' => null, 'status' => 'menunggu_konfirmasi',
        'nama_barang' => 'Buku', 'jumlah_barang' => 20, 'satuan_barang' => 'pcs', 'order_id' => null,
    ]);
    jejeQaDonation($campaignB, $donor, [
        'jenis' => 'barang', 'nominal' => null, 'status' => 'terverifikasi',
        'nama_barang' => 'Seragam', 'jumlah_barang' => 99, 'satuan_barang' => 'pcs', 'order_id' => null,
    ]);

    $this->actingAs($ownerA)->get(route('mitra.dashboard'))
        ->assertOk()
        ->assertViewHas('totalCampaignAktif', 1)
        ->assertViewHas('totalDana', fn ($total) => (int) $total === 70000)
        ->assertViewHas('totalBarang', fn ($total) => (int) $total === 3)
        ->assertViewHas('perluDitindaklanjuti', 2)
        ->assertSeeText($campaignA->judul)
        ->assertSeeText($rejectedA->judul)
        ->assertDontSeeText($campaignB->judul);
});

test('admin monitoring filters status and shows only matching donation', function () {
    $admin = jejeQaUser('admin');
    $owner = jejeQaUser('penerima');
    $donor = jejeQaUser('donatur');
    $campaign = jejeQaCampaign($owner);
    $verified = jejeQaDonation($campaign, $donor, ['nominal' => 300000]);
    $pending = jejeQaDonation($campaign, $donor, ['nominal' => 400000, 'status' => 'menunggu_pembayaran']);

    $this->actingAs($admin)->get(route('admin.monitoring-donasi', [
        'jenis' => 'uang', 'status' => 'terverifikasi', 'cari' => $verified->order_id,
    ]))
        ->assertOk()
        ->assertSeeText($verified->order_id)
        ->assertDontSeeText($pending->order_id)
        ->assertSee('Detail Midtrans');
});

test('admin sees safe webhook metadata in Midtrans detail but never secrets', function () {
    $admin = jejeQaUser('admin');
    $owner = jejeQaUser('penerima');
    $donor = jejeQaUser('donatur');
    $campaign = jejeQaCampaign($owner);
    $donation = jejeQaDonation($campaign, $donor, [
        'payment_status_detail' => 'settlement',
        'webhook_transaction_status' => 'settlement',
        'webhook_fraud_status' => 'accept',
        'webhook_processed_at' => now(),
        'snap_token' => 'SECRET_SNAP_DO_NOT_RENDER',
        'idempotency_key' => 'SECRET_IDEMPOTENCY_DO_NOT_RENDER',
    ]);

    $this->actingAs($admin)->get(route('admin.monitoring-donasi', ['cari' => $donation->order_id]))
        ->assertOk()
        ->assertSee('Detail Transaksi Donasi #'.$donation->id)
        ->assertSeeText($donation->order_id)
        ->assertSeeText('Status transaksi webhook')
        ->assertSeeText('Fraud status webhook')
        ->assertSeeText('settlement')
        ->assertDontSee('SECRET_SNAP_DO_NOT_RENDER')
        ->assertDontSee('SECRET_IDEMPOTENCY_DO_NOT_RENDER');
});

test('admin monitoring remains usable for donations without webhook yet', function () {
    $admin = jejeQaUser('admin');
    $owner = jejeQaUser('penerima');
    $donor = jejeQaUser('donatur');
    $campaign = jejeQaCampaign($owner);
    $donation = jejeQaDonation($campaign, $donor, [
        'status' => 'menunggu_pembayaran',
        'payment_status_detail' => null,
        'webhook_transaction_status' => null,
        'webhook_fraud_status' => null,
        'webhook_processed_at' => null,
    ]);

    $this->actingAs($admin)->get(route('admin.monitoring-donasi', ['cari' => $donation->order_id]))
        ->assertOk()
        ->assertSeeText('Webhook terakhir diproses')
        ->assertSeeText($donation->order_id);
});

test('role protections deny donor or other mitra access to admin monitoring', function () {
    $donor = jejeQaUser('donatur');
    $owner = jejeQaUser('penerima');

    $this->get(route('admin.monitoring-donasi'))->assertRedirect(route('login'));
    $this->actingAs($donor)->get(route('admin.monitoring-donasi'))->assertForbidden();
    $this->actingAs($owner)->get(route('admin.monitoring-donasi'))->assertForbidden();
    $this->actingAs($donor)->get(route('mitra.dashboard'))->assertForbidden();
});

test('invalid monitoring filters fail validation without querying unrestricted state', function () {
    $admin = jejeQaUser('admin');

    $this->actingAs($admin)->get(route('admin.monitoring-donasi', ['status' => 'invalid']))
        ->assertRedirect()
        ->assertSessionHasErrors('status');
});

test('admin monthly graph contains 12 calendar months including zero months', function () {
    $this->travelTo(Carbon::parse('2026-12-06 12:00:00', 'Asia/Jakarta'));
    $admin = jejeQaUser('admin');
    $owner = jejeQaUser('penerima');
    $donor = jejeQaUser('donatur');
    $campaign = jejeQaCampaign($owner);

    // Donasi tepat pada bulan sebelumnya, simpan tanggal tanpa memodifikasi query controller.
    $lastMonth = jejeQaDonation($campaign, $donor, ['nominal' => 777000]);
    $lastMonth->forceFill(['created_at' => Carbon::parse('2026-11-15 12:00:00', 'Asia/Jakarta')])->save();

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('donasiPerBulan', function ($months) {
            if ($months->count() !== 12 || $months->first()->label !== '01/2026' || $months->last()->label !== '12/2026') {
                return false;
            }
            return (float) ($months->firstWhere('label', '11/2026')?->total ?? 0) >= 777000;
        });
});
