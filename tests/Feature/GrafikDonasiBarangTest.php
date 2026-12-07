<?php

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

beforeEach(function () {
    if (!app()->environment('testing') ||
        config('database.default') !== 'mysql' ||
        config('database.connections.mysql.database') !== 'wecare_testing') {
        throw new RuntimeException('STOP: Test grafik hanya untuk mysql/wecare_testing.');
    }
});

test('grafik barang memiliki 12 bulan dan menghitung konfirmasi di bulan yang benar', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $mitra = User::factory()->create(['role' => 'penerima', 'status_verifikasi' => 'approved']);
    $donatur = User::factory()->create(['role' => 'donatur']);
    $campaign = Campaign::create([
        'user_id' => $mitra->id,
        'judul' => 'QA Grafik ' . Str::random(10),
        'slug' => 'qa-grafik-' . Str::lower(Str::random(12)),
        'deskripsi' => 'Pengujian grafik donasi barang',
        'tipe_bantuan' => 'barang',
        'target_barang' => 50,
        'satuan_barang' => 'pcs',
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addMonth()->toDateString(),
        'status' => 'aktif',
    ]);

    $baseline = Donation::query()
        ->where('jenis', 'barang')
        ->whereIn('status', ['terverifikasi', 'diterima'])
        ->whereRaw('YEAR(COALESCE(tanggal_diterima, created_at)) = ?', [now()->year])
        ->whereRaw('MONTH(COALESCE(tanggal_diterima, created_at)) = ?', [now()->month])
        ->count();

    $barang = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donatur->id,
        'jenis' => 'barang',
        'status' => 'terverifikasi',
        'nama_barang' => 'Buku uji grafik',
        'jumlah_barang' => 2,
        'satuan_barang' => 'pcs',
        'is_anonim' => false,
    ]);
    // Donasi dibuat bulan lalu, tetapi baru dikonfirmasi bulan ini.
    $barang->timestamps = false;
    $barang->forceFill([
        'created_at' => now()->startOfMonth()->subDay(),
        'tanggal_diterima' => now(),
    ])->save();

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSeeText('Grafik Donasi Barang per Bulan')
        ->assertViewHas('donasiBarangPerBulan', function ($months) use ($baseline) {
            return $months->count() === 12
                && $months->last()->label === now()->format('m/Y')
                && (int) $months->last()->total === ($baseline + 1);
        });
});
