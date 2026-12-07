<?php

use App\Models\Campaign;
use App\Models\Category;
use App\Models\Donation;
use App\Models\User;
use Illuminate\Support\Str;

// Protect the real `wecare` database. Existing Pest.php uses DatabaseTransactions.
beforeEach(function () {
    if (config('database.default') !== 'mysql'
        || config('database.connections.mysql.database') !== 'wecare_testing') {
        throw new RuntimeException('SAFETY: tests must use mysql/wecare_testing.');
    }
});

function qaBrowseCategory(string $label): Category
{
    $unique = Str::lower(Str::random(10));
    return Category::create([
        'nama' => $label . ' ' . $unique,
        'slug' => 'qa-' . $unique,
    ]);
}

function qaBrowseCampaign(User $owner, Category $category, string $title, string $type = 'barang', string $status = 'aktif'): Campaign
{
    return Campaign::create([
        'user_id' => $owner->id,
        'category_id' => $category->id,
        'judul' => $title,
        'slug' => 'qa-browse-' . Str::lower(Str::random(17)),
        'deskripsi' => 'Campaign untuk testing filter.',
        'tipe_bantuan' => $type,
        'target_nominal' => 100000,
        'target_barang' => 10,
        'satuan_barang' => 'paket',
        'terkumpul_nominal' => 0,
        'terkumpul_barang' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addMonth()->toDateString(),
        'status' => $status,
    ]);
}

test('donor search matches titles and excludes unrelated campaigns', function () {
    $owner = User::factory()->penerima()->create();
    $donor = User::factory()->donatur()->create();
    $category = qaBrowseCategory('Barang');
    $word = 'AB' . Str::upper(Str::random(14));
    $match = qaBrowseCampaign($owner, $category, 'Program ' . $word);
    $other = qaBrowseCampaign($owner, $category, 'Program Lain ' . Str::random(10));

    $this->actingAs($donor)->get(route('donatur.beranda', ['cari' => $word]))
        ->assertOk()
        ->assertSeeText($match->judul)
        ->assertDontSeeText($other->judul)
        ->assertSee('name="cari"', false);
});

test('donor filter by category and goods includes mixed campaigns', function () {
    $owner = User::factory()->penerima()->create();
    $donor = User::factory()->donatur()->create();
    $categoryA = qaBrowseCategory('Buku');
    $categoryB = qaBrowseCategory('Pakaian');

    $goods = qaBrowseCampaign($owner, $categoryA, 'A' . Str::random(13), 'barang');
    $mixed = qaBrowseCampaign($owner, $categoryA, 'B' . Str::random(13), 'keduanya');
    $money = qaBrowseCampaign($owner, $categoryA, 'C' . Str::random(13), 'uang');
    $other = qaBrowseCampaign($owner, $categoryB, 'D' . Str::random(13), 'barang');

    $this->actingAs($donor)->get(route('donatur.beranda', [
        'kategori' => $categoryA->slug,
        'tipe' => 'barang',
    ]))->assertOk()
        ->assertSeeText($goods->judul)
        ->assertSeeText($mixed->judul)
        ->assertDontSeeText($money->judul)
        ->assertDontSeeText($other->judul);
});

test('custom campaign categories remain filterable when admin category list is empty', function () {
    $owner = User::factory()->penerima()->create();
    $donor = User::factory()->donatur()->create();
    $category = qaBrowseCategory('Awal');
    $custom = 'Makanan-' . Str::random(10);
    $matching = qaBrowseCampaign($owner, $category, 'Custom ' . Str::random(13));
    $matching->update(['category_id' => null, 'kategori_lainnya' => $custom]);
    $other = qaBrowseCampaign($owner, $category, 'Tidak cocok ' . Str::random(13));

    $this->actingAs($donor)->get(route('donatur.beranda', ['kategori' => 'lainnya:' . $custom]))
        ->assertOk()
        ->assertSeeText($matching->judul)
        ->assertDontSeeText($other->judul);
});

test('invalid help type is rejected before querying', function () {
    $donor = User::factory()->donatur()->create();
    $this->actingAs($donor)->get(route('donatur.beranda', ['tipe' => 'tidak-valid']))
        ->assertRedirect()
        ->assertSessionHasErrors('tipe');
});

test('admin dashboard separately counts verified goods donation transactions', function () {
    $owner = User::factory()->penerima()->create();
    $donor = User::factory()->donatur()->create();
    $admin = User::factory()->create(['role' => 'admin']);
    $category = qaBrowseCategory('Barang');
    $campaign = qaBrowseCampaign($owner, $category, 'Hitung ' . Str::random(8));
    $baseline = Donation::where('jenis', 'barang')
        ->whereIn('status', ['terverifikasi', 'diterima'])
        ->count();

    Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'barang',
        'jumlah_barang' => 20,
        'nama_barang' => 'Buku Tulis',
        'satuan_barang' => 'paket',
        'status' => 'terverifikasi',
        'is_anonim' => false,
    ]);

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('jumlahDonasiBarangTerverifikasi', $baseline + 1)
        ->assertSeeText('Donasi Barang Terverifikasi')
        ->assertSeeText('transaksi');
});
