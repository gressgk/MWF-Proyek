@extends('layout.donatur')

@section('judul', 'Beranda - WeCare')

@section('konten')
    <div class="wc-card p-4 mb-4 d-flex flex-column flex-md-row justify-content-between align-items-center gap-3">
        <div>
            <h4 class="fw-bold mb-1">Halo, {{ getAuthUser() ? getAuthUser()->name : 'Donatur' }} 👋</h4>
            <p class="text-secondary mb-0">Yuk cari campaign yang ingin kamu bantu hari ini.</p>
        </div>
        <img src="{{ asset('img/mascot/duck-donationbox.png') }}" style="height: 80px;" alt="Maskot WeCare">
    </div>

    @if ($errors->any())
        <div class="alert alert-danger" role="alert">Filter tidak valid. Periksa kembali pilihan pencarian.</div>
    @endif

    <form class="wc-card p-3 mb-4" method="GET" action="{{ route('donatur.beranda') }}">
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold" for="cariCampaign">Cari campaign</label>
                <input id="cariCampaign" type="search" name="cari" class="form-control"
                    value="{{ $filters['cari'] }}" maxlength="120" placeholder="Cari berdasarkan judul...">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold" for="kategoriCampaign">Kategori</label>
                <select id="kategoriCampaign" name="kategori" class="form-select">
                    <option value="">Semua kategori</option>
                    @foreach ($kategoriList as $kat)
                        <option value="{{ $kat->slug }}" @selected($filters['kategori'] === $kat->slug)>
                            {{ $kat->nama }}
                        </option>
                    @endforeach
                    @foreach ($kategoriLainnya as $kategoriCustom)
                        <option value="lainnya:{{ $kategoriCustom }}" @selected($filters['kategori'] === 'lainnya:' . $kategoriCustom)>
                            {{ $kategoriCustom }} (kategori lain)
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold" for="tipeCampaign">Tipe Bantuan</label>
                <select id="tipeCampaign" name="tipe" class="form-select">
                    <option value="">Semua tipe</option>
                    <option value="uang" @selected($filters['tipe'] === 'uang')>Uang (termasuk keduanya)</option>
                    <option value="barang" @selected($filters['tipe'] === 'barang')>Barang (termasuk keduanya)</option>
                    <option value="keduanya" @selected($filters['tipe'] === 'keduanya')>Uang &amp; Barang</option>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="wc-btn-primary w-100">Cari</button>
            </div>
        </div>
        @if ($filters['cari'] !== '' || $filters['kategori'] !== '' || $filters['tipe'] !== '')
            <div class="mt-2">
                <a class="small" href="{{ route('donatur.beranda') }}">Reset filter</a>
            </div>
        @endif
    </form>

    <div class="row g-4">
        @forelse ($campaigns as $campaign)
            @include('partials.campaign-card', ['campaign' => $campaign])
        @empty
            <div class="col-12">
                <p class="text-secondary">Tidak ada campaign aktif yang sesuai filter.</p>
                <a href="{{ route('donatur.beranda') }}" class="small">Lihat semua campaign</a>
            </div>
        @endforelse
    </div>

    <div class="d-flex justify-content-center mt-4">
        {{ $campaigns->links() }}
    </div>
@endsection
