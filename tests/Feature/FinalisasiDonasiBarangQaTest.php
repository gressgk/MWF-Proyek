<?php

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    if (config('database.default') !== 'mysql'
        || config('database.connections.mysql.database') !== 'wecare_testing') {
        throw new RuntimeException('STOP: QA hanya boleh menggunakan database MySQL wecare_testing.');
    }

    Storage::fake('public');
});

function qaFinalisasiBarangFixture(): array
{
    $mitra = User::factory()->penerima()->create();
    $donatur = User::factory()->donatur()->create();
    $admin = User::factory()->create(['role' => 'admin']);
    $kategori = ItemCategory::create([
        'nama' => 'Buku QA ' . Str::random(7),
        'slug' => 'buku-qa-' . Str::lower(Str::random(9)),
    ]);
    $campaign = Campaign::create([
        'user_id' => $mitra->id,
        'judul' => 'QA Donasi Barang ' . Str::random(12),
        'slug' => 'qa-finalisasi-' . Str::lower(Str::random(16)),
        'deskripsi' => 'Campaign QA untuk pengujian donasi barang.',
        'tipe_bantuan' => 'barang',
        'target_barang' => 10,
        'satuan_barang' => 'paket',
        'terkumpul_barang' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addMonth()->toDateString(),
        'status' => 'aktif',
    ]);

    return compact('mitra', 'donatur', 'admin', 'kategori', 'campaign');
}

test('donasi diantar langsung lalu dikonfirmasi Mitra masuk monitoring tanpa membuat Shipment', function () {
    $fx = qaFinalisasiBarangFixture();
    $sebelum = Donation::query()->where('jenis', 'barang')->where('status', 'terverifikasi')->count();

    $this->actingAs($fx['donatur'])->post(
        route('donatur.donasi.barang', $fx['campaign']->slug),
        [
            'nama_barang' => 'Buku Tulis QA',
            'item_category_id' => $fx['kategori']->id,
            'jumlah_barang' => 2,
            'foto_barang' => UploadedFile::fake()->image('buku-qa.jpg', 120, 120),
            'catatan' => 'Donasi buku untuk pengujian.',
            'metode_pengiriman' => 'diantar_langsung',
        ]
    )->assertRedirect(route('donatur.campaign.show', $fx['campaign']->slug))
     ->assertSessionHasNoErrors();

    $donation = Donation::query()
        ->where('campaign_id', $fx['campaign']->id)
        ->where('nama_barang', 'Buku Tulis QA')
        ->firstOrFail();

    expect($donation->status)->toBe('menunggu_konfirmasi');
    expect($donation->metode_pengiriman)->toBe('diantar_langsung');
    expect($donation->Shipment()->count())->toBe(0);
    expect((int) $fx['campaign']->fresh()->terkumpul_barang)->toBe(0);
    Storage::disk('public')->assertExists($donation->foto_barang);

    $this->actingAs($fx['mitra'])->put('/mitra/donasi-masuk/' . $donation->id . '/konfirmasi')
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($donation->fresh()->status)->toBe('terverifikasi');
    expect((int) $fx['campaign']->fresh()->terkumpul_barang)->toBe(2);
    expect(Shipment::query()->where('donation_id', $donation->id)->count())->toBe(0);
    expect(Donation::query()->where('jenis', 'barang')->where('status', 'terverifikasi')->count())
        ->toBe($sebelum + 1);

    $this->actingAs($fx['admin'])->get(route('admin.monitoring-donasi', [
        'jenis' => 'barang', 'status' => 'terverifikasi', 'cari' => $fx['campaign']->judul,
    ]))->assertOk()->assertSeeText('Buku Tulis QA');
});

test('CSV Admin memuat hanya barang terverifikasi sesuai filter dan tidak membocorkan data lain', function () {
    $fx = qaFinalisasiBarangFixture();
    $valid = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'status' => 'terverifikasi',
        'is_anonim' => false,
        'nama_barang' => 'Buku QA Terverifikasi ' . Str::random(10),
        'jumlah_barang' => 2,
        'satuan_barang' => 'paket',
        'metode_pengiriman' => 'diantar_langsung',
    ]);
    $pending = Donation::create([
        'campaign_id' => $fx['campaign']->id,
        'user_id' => $fx['donatur']->id,
        'jenis' => 'barang',
        'status' => 'menunggu_konfirmasi',
        'is_anonim' => false,
        'nama_barang' => 'Buku QA Pending ' . Str::random(10),
        'jumlah_barang' => 1,
        'satuan_barang' => 'paket',
        'metode_pengiriman' => 'diantar_langsung',
    ]);

    $response = $this->actingAs($fx['admin'])->get(route('admin.monitoring-donasi.export', [
        'jenis' => 'barang', 'status' => 'terverifikasi', 'cari' => $fx['campaign']->judul,
    ]));

    $response->assertOk()->assertDownload();
    $csv = $response->streamedContent();
    expect($csv)->toContain('ID Donasi')
        ->toContain($valid->nama_barang)
        ->not->toContain($pending->nama_barang)
        ->not->toContain('snap_token')
        ->not->toContain('idempotency_key');
});
