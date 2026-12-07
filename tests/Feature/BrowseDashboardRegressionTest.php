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

test('explicit empty query parameters preserve active campaigns and normalize filter state', function () {
    $owner = User::factory()->penerima()->create();
    $donor = User::factory()->donatur()->create();
    $category = qaBrowseCategory('Pendidikan');
    $active = qaBrowseCampaign($owner, $category, 'Aktif Empty Query ' . Str::random(10), 'barang', 'aktif');
    $pending = qaBrowseCampaign($owner, $category, 'Pending Hidden ' . Str::random(10), 'barang', 'pending_approval');

    foreach (['?cari=&kategori=&tipe=', '?cari=%20%20&kategori=&tipe='] as $query) {
        $this->actingAs($donor)->get(route('donatur.beranda') . $query)
            ->assertOk()
            ->assertViewHas('filters', [
                'cari' => '',
                'kategori' => '',
                'tipe' => '',
            ])
            ->assertSeeText($active->judul)
            ->assertDontSeeText($pending->judul)
            ->assertDontSeeText('Reset filter')
            ->assertDontSeeText('Tidak ada campaign aktif yang sesuai filter.');
    }
});

test('explicit empty category and type parameters do not break keyword, type, category, or combined filtering', function () {
    $owner = User::factory()->penerima()->create();
    $donor = User::factory()->donatur()->create();
    $categoryA = qaBrowseCategory('Buku');
    $categoryB = qaBrowseCategory('Pangan');
    $word = 'KEY' . Str::upper(Str::random(10));

    $goodsMatch = qaBrowseCampaign($owner, $categoryA, 'Program ' . $word . ' Paket', 'barang');
    $mixedMatch = qaBrowseCampaign($owner, $categoryA, 'Program ' . $word . ' Campuran', 'keduanya');
    $moneyMatch = qaBrowseCampaign($owner, $categoryA, 'Program ' . $word . ' Tunai', 'uang');
    $otherCatMatch = qaBrowseCampaign($owner, $categoryB, 'Program ' . $word . ' Lain', 'barang');
    $unrelated = qaBrowseCampaign($owner, $categoryA, 'Tanpa Kata Kunci ' . Str::random(8), 'barang');

    // Keyword only with explicit empty kategori & tipe
    $this->actingAs($donor)->get(route('donatur.beranda') . '?cari=' . urlencode($word) . '&kategori=&tipe=')
        ->assertOk()
        ->assertViewHas('filters', ['cari' => $word, 'kategori' => '', 'tipe' => ''])
        ->assertSeeText($goodsMatch->judul)
        ->assertSeeText($mixedMatch->judul)
        ->assertSeeText($moneyMatch->judul)
        ->assertSeeText($otherCatMatch->judul)
        ->assertDontSeeText($unrelated->judul)
        ->assertSeeText('Reset filter');

    // Goods type only with explicit empty cari & kategori
    $this->actingAs($donor)->get(route('donatur.beranda') . '?cari=&kategori=&tipe=barang')
        ->assertOk()
        ->assertViewHas('filters', ['cari' => '', 'kategori' => '', 'tipe' => 'barang'])
        ->assertSeeText($goodsMatch->judul)
        ->assertSeeText($mixedMatch->judul)
        ->assertDontSeeText($moneyMatch->judul)
        ->assertSeeText('Reset filter');

    // Category only with explicit empty cari & tipe
    $this->actingAs($donor)->get(route('donatur.beranda') . '?cari=&kategori=' . urlencode($categoryA->slug) . '&tipe=')
        ->assertOk()
        ->assertViewHas('filters', ['cari' => '', 'kategori' => $categoryA->slug, 'tipe' => ''])
        ->assertSeeText($goodsMatch->judul)
        ->assertSeeText($moneyMatch->judul)
        ->assertDontSeeText($otherCatMatch->judul)
        ->assertSeeText('Reset filter');

    // Combined filters
    $this->actingAs($donor)->get(
        route('donatur.beranda') . '?cari=' . urlencode($word) . '&kategori=' . urlencode($categoryA->slug) . '&tipe=barang'
    )->assertOk()
        ->assertViewHas('filters', ['cari' => $word, 'kategori' => $categoryA->slug, 'tipe' => 'barang'])
        ->assertSeeText($goodsMatch->judul)
        ->assertSeeText($mixedMatch->judul)
        ->assertDontSeeText($moneyMatch->judul)
        ->assertDontSeeText($otherCatMatch->judul)
        ->assertDontSeeText($unrelated->judul)
        ->assertSeeText('Reset filter');
});

test('donor beranda pagination preserves explicit empty filter query parameters', function () {
    $owner = User::factory()->penerima()->create();
    $donor = User::factory()->donatur()->create();
    $category = qaBrowseCategory('Paginasi');
    $word = 'PG' . Str::upper(Str::random(10));

    $created = [];
    for ($i = 1; $i <= 7; $i++) {
        $c = qaBrowseCampaign($owner, $category, sprintf('%s Item %02d', $word, $i), 'barang');
        $c->timestamps = false;
        $c->forceFill(['created_at' => now('UTC')->subMinutes(10 - $i)])->save();
        $created[] = $c;
    }

    $page1 = $this->actingAs($donor)->get(route('donatur.beranda') . '?cari=' . urlencode($word) . '&kategori=&tipe=');
    $page1->assertOk()
        ->assertViewHas('filters', ['cari' => $word, 'kategori' => '', 'tipe' => ''])
        ->assertViewHas('campaigns', fn ($paginator) => $paginator->total() === 7 && $paginator->count() === 6)
        ->assertSeeText($created[6]->judul)
        ->assertDontSeeText($created[0]->judul)
        ->assertSee('page=2', false);

    $this->actingAs($donor)->get(route('donatur.beranda') . '?cari=' . urlencode($word) . '&kategori=&tipe=&page=2')
        ->assertOk()
        ->assertViewHas('campaigns', fn ($paginator) => $paginator->currentPage() === 2 && $paginator->count() === 1)
        ->assertSeeText($created[0]->judul)
        ->assertDontSeeText($created[6]->judul);
});

test('admin dashboard counts canonical diterima and legacy terverifikasi goods without affecting money totals', function () {
    $owner = User::factory()->penerima()->create();
    $donor = User::factory()->donatur()->create();
    $admin = User::factory()->create(['role' => 'admin']);
    $category = qaBrowseCategory('BarangMix');
    $campaign = qaBrowseCampaign($owner, $category, 'Campuran Goods ' . Str::random(8));

    $verifiedMoneyBefore = (float) Donation::where('jenis', 'uang')->where('status', 'terverifikasi')->sum('nominal');
    $goodsCountBefore = Donation::where('jenis', 'barang')->whereIn('status', ['terverifikasi', 'diterima'])->count();
    $utcNow = now('UTC');
    $monthGoodsBefore = Donation::query()
        ->where('jenis', 'barang')
        ->whereIn('status', ['terverifikasi', 'diterima'])
        ->whereRaw('YEAR(COALESCE(tanggal_diterima, created_at)) = ?', [$utcNow->year])
        ->whereRaw('MONTH(COALESCE(tanggal_diterima, created_at)) = ?', [$utcNow->month])
        ->count();

    Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'barang',
        'jumlah_barang' => 4,
        'nama_barang' => 'Paket Canonical',
        'satuan_barang' => 'paket',
        'status' => 'diterima',
        'tanggal_diterima' => $utcNow,
        'is_anonim' => false,
    ]);
    Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'barang',
        'jumlah_barang' => 9,
        'nama_barang' => 'Paket Legacy',
        'satuan_barang' => 'paket',
        'status' => 'terverifikasi',
        'tanggal_diterima' => $utcNow,
        'is_anonim' => false,
    ]);
    Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'barang',
        'jumlah_barang' => 15,
        'nama_barang' => 'Paket Pending',
        'satuan_barang' => 'paket',
        'status' => 'menunggu_konfirmasi',
        'is_anonim' => false,
    ]);

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('jumlahDonasiBarangTerverifikasi', $goodsCountBefore + 2)
        ->assertViewHas('totalDana', fn ($sum) => abs((float) $sum - $verifiedMoneyBefore) < 0.01)
        ->assertViewHas('donasiBarangPerBulan', function ($months) use ($monthGoodsBefore, $utcNow) {
            return $months->count() === 12
                && $months->last()->label === $utcNow->format('m/Y')
                && (int) $months->last()->total === ($monthGoodsBefore + 2);
        });
});
