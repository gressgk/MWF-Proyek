@php
    $butuhUang = $campaign->tipe_bantuan !== 'barang';
    $butuhBarang = in_array($campaign->tipe_bantuan, ['barang', 'keduanya']);

    $persenUang =
        $campaign->target_nominal > 0
            ? min(100, intval(($campaign->terkumpul_nominal / $campaign->target_nominal) * 100))
            : 0;
    $persenBarang =
        $campaign->target_barang > 0
            ? min(100, intval(($campaign->terkumpul_barang / $campaign->target_barang) * 100))
            : 0;
@endphp

<div class="col-md-6 col-lg-4">
    <div class="wc-card h-100 overflow-hidden">

        {{-- Foto sampul (placeholder kalau belum ada) --}}
        @if ($campaign->foto_sampul)
            <img src="{{ asset('storage/' . $campaign->foto_sampul) }}" alt="{{ $campaign->judul }}" class="w-100"
                style="height: 150px; object-fit: cover;">
        @else
            <div style="height: 150px; background: linear-gradient(135deg, #FBDCD3, #FDEFD9);"
                class="d-flex align-items-center justify-content-center">
                <i class="bi bi-heart-fill text-white" style="font-size: 2.5rem;"></i>
            </div>
        @endif

        <div class="p-3">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <span class="wc-badge wc-badge-{{ $campaign->urgensi }}">{{ ucfirst($campaign->urgensi) }}</span>
                <small class="text-secondary">
                    {{ $campaign->kategori_lainnya ?: $campaign->Category->nama ?? '-' }}
                </small>
            </div>

            <h6 class="fw-bold mb-1">{{ $campaign->judul }}</h6>
            <p class="small text-secondary mb-2">oleh {{ $campaign->Penerima->name ?? '-' }}</p>

            {{-- Progres uang --}}
            @if ($butuhUang)
                <div class="wc-progress mb-1">
                    <div style="width: {{ $persenUang }}%"></div>
                </div>
                <p class="small mb-2">
                    <strong>Rp{{ number_format($campaign->terkumpul_nominal, 0, ',', '.') }}</strong>
                    terkumpul dari Rp{{ number_format($campaign->target_nominal, 0, ',', '.') }}
                </p>
            @endif

            {{-- Progres barang --}}
            @if ($butuhBarang)
                <div class="wc-progress mb-1">
                    <div style="width: {{ $persenBarang }}%"></div>
                </div>
                <p class="small mb-2">
                    <strong>{{ number_format($campaign->terkumpul_barang, 0, ',', '.') }}</strong>
                    / {{ number_format($campaign->target_barang, 0, ',', '.') }} {{ $campaign->satuan_barang }}
                </p>
            @endif

            <a href="{{ route('donatur.campaign.show', $campaign->slug) }}"
                class="wc-btn-primary w-100 text-center d-block mt-2">Lihat Detail</a>
        </div>
    </div>
</div>
