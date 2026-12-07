<?php

namespace App\Http\Controllers\Donatur;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;

class BerandaController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'cari' => ['nullable', 'string', 'max:120'],
            'kategori' => ['nullable', 'string', 'max:300'],
            'tipe' => ['nullable', Rule::in(['uang', 'barang', 'keduanya'])],
        ]);

        $filters = [
            'cari' => $validated['cari'] ?? '',
            'kategori' => $validated['kategori'] ?? '',
            'tipe' => $validated['tipe'] ?? '',
        ];

        $query = Campaign::query()
            ->with(['Category', 'Penerima'])
            ->where('status', 'aktif');

        $cari = trim($filters['cari']);
        if ($cari !== '') {
            // Escape wildcard supaya % dan _ dari input dianggap teks biasa.
            $escaped = addcslashes($cari, '\\%_');
            $query->where('judul', 'like', '%' . $escaped . '%');
        }

        if ($filters['kategori'] !== '') {
            if (Str::startsWith($filters['kategori'], 'lainnya:')) {
                // Custom category is stored directly on the campaign, not categories.
                $query->where('kategori_lainnya', Str::after($filters['kategori'], 'lainnya:'));
            } else {
                $query->whereHas('Category', function ($category) use ($filters) {
                    $category->where('slug', $filters['kategori']);
                });
            }
        }

        if ($filters['tipe'] === 'uang') {
            $query->whereIn('tipe_bantuan', ['uang', 'keduanya']);
        } elseif ($filters['tipe'] === 'barang') {
            $query->whereIn('tipe_bantuan', ['barang', 'keduanya']);
        } elseif ($filters['tipe'] === 'keduanya') {
            $query->where('tipe_bantuan', 'keduanya');
        }

        $campaigns = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(6)
            ->withQueryString();

        $kategoriList = Category::query()->orderBy('nama')->get();
        $kategoriLainnya = Campaign::query()
            ->where('status', 'aktif')
            ->whereNotNull('kategori_lainnya')
            ->where('kategori_lainnya', '!=', '')
            ->distinct()
            ->orderBy('kategori_lainnya')
            ->pluck('kategori_lainnya');

        return view('donatur.beranda', compact('campaigns', 'kategoriList', 'kategoriLainnya', 'filters'));
    }
}
