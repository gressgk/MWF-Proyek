@extends('layout.donatur')

@section('judul', $campaign->judul . ' - WeCare')

@section('konten')
    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    @php
        $butuhUang = in_array($campaign->tipe_bantuan, ['uang', 'keduanya']);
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

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="wc-card overflow-hidden mb-4">

                {{-- Foto sampul (placeholder kalau belum ada) --}}
                @if ($campaign->foto_sampul)
                    <img src="{{ asset('storage/' . $campaign->foto_sampul) }}" alt="{{ $campaign->judul }}"
                        class="w-100 d-block" style="height: auto; max-height: 420px; object-fit: contain;">
                @else
                    <div style="height: 260px; background: linear-gradient(135deg, #FBDCD3, #FDEFD9);"
                        class="d-flex align-items-center justify-content-center">
                        <i class="bi bi-heart-fill text-white" style="font-size: 4rem;"></i>
                    </div>
                @endif

                <div class="p-4">
                    <div class="d-flex gap-2 mb-3">
                        <span class="wc-badge wc-badge-{{ $campaign->urgensi }}">{{ ucfirst($campaign->urgensi) }}</span>
                        <span class="wc-badge wc-badge-biasa">
                            {{ $campaign->kategori_lainnya ?: $campaign->Category->nama ?? '-' }}
                        </span>
                    </div>
                    <h3 class="fw-bold mb-2">{{ $campaign->judul }}</h3>
                    <p class="text-secondary mb-4">
                        oleh
                        <strong>{{ $campaign->Penerima->PenerimaProfile->nama_organisasi ?? $campaign->Penerima->name }}</strong>
                        &middot; berlangsung sampai
                        {{ \Illuminate\Support\Carbon::parse($campaign->tanggal_selesai)->translatedFormat('d F Y') }}
                    </p>
                    <p style="white-space: pre-line;">{{ $campaign->deskripsi }}</p>
                </div>
            </div>


            <div class="wc-card p-4 mb-4">
                <h5 class="fw-bold mb-3">
                    <i class="bi bi-file-earmark-text me-2"></i>
                    Transparency Reports
                </h5>

                @forelse ($campaign->Reports as $laporan)
                    <a href="{{ route('donatur.campaign.report.show', [
                        'campaign' => $campaign->slug,
                        'report' => $laporan->id,
                    ]) }}"
                        class="text-decoration-none text-dark">

                        <div class="border-bottom pb-3 mb-3">
                            <div class="d-flex justify-content-between align-items-center">
                                <p class="fw-semibold mb-1">{{ $laporan->judul }}</p>
                                <i class="bi bi-chevron-right text-muted"></i>
                            </div>

                            <p class="small text-muted mb-2">
                                <i class="bi bi-calendar me-1"></i>
                                {{ $laporan->created_at->format('d M Y') }}
                            </p>

                            <p class="small text-secondary mb-2">
                                {{ \Illuminate\Support\Str::limit($laporan->isi, 120) }}
                            </p>

                            <span class="small text-primary">
                                <i class="bi bi-paperclip me-1"></i>
                                View report details
                            </span>
                        </div>
                    </a>
                @empty
                    <p class="text-secondary small mb-0">
                        No transparency reports have been published yet.
                    </p>
                @endforelse
            </div>


            <div class="wc-card p-4">
                <h5 class="fw-bold mb-3"><i class="bi bi-people me-2"></i>Donatur Terbaru</h5>
                @forelse ($campaign->Donations as $donasi)
                    <div class="d-flex justify-content-between align-items-center border-bottom py-2">
                        <span>{{ $donasi->nama_tampil }}</span>
                        <span class="small text-secondary">
                            @if ($donasi->jenis == 'uang')
                                Rp{{ number_format($donasi->nominal, 0, ',', '.') }}
                            @else
                                {{ $donasi->jumlah_barang }} {{ $donasi->satuan_barang }} {{ $donasi->nama_barang }}
                            @endif
                        </span>
                    </div>
                @empty
                    <p class="text-secondary small mb-0">Jadilah donatur pertama di campaign ini.</p>
                @endforelse
            </div>
        </div>

        <div class="col-lg-4">
            <div class="wc-card p-4 mb-3">

                {{-- Progres uang --}}
                @if ($butuhUang)
                    <div class="wc-progress mb-2">
                        <div style="width: {{ $persenUang }}%"></div>
                    </div>
                    <p class="mb-1"><strong>Rp{{ number_format($campaign->terkumpul_nominal, 0, ',', '.') }}</strong></p>
                    <p class="small text-secondary mb-4">terkumpul dari target
                        Rp{{ number_format($campaign->target_nominal, 0, ',', '.') }}</p>
                @endif

                {{-- Progres barang --}}
                @if ($butuhBarang)
                    <div class="wc-progress mb-2">
                        <div style="width: {{ $persenBarang }}%"></div>
                    </div>
                    <p class="mb-1">
                        <strong>{{ number_format($campaign->terkumpul_barang, 0, ',', '.') }}
                            {{ $campaign->satuan_barang }}</strong>
                    </p>
                    <p class="small text-secondary mb-4">terkumpul dari target
                        {{ number_format($campaign->target_barang, 0, ',', '.') }}
                        {{ $campaign->satuan_barang }}</p>
                @endif

                <div class="d-grid gap-2">
                    @if ($butuhUang)
                        <a href="{{ route('donatur.donasi.uang', $campaign->slug) }}" class="wc-btn-primary">
                            <i class="bi bi-cash-coin me-1"></i> Donasi Uang
                        </a>
                    @endif
                    @if ($butuhBarang)
                        <a href="{{ route('donatur.donasi.barang', $campaign->slug) }}" class="wc-btn-outline">
                            <i class="bi bi-box-seam me-1"></i> Donasi Barang
                        </a>
                    @endif
                    @if (getAuthUser() && getAuthUser()->isDonatur())
                        <form method="POST" action="{{ route('donatur.chat.start', $campaign->slug) }}">
                            @csrf
                            <button type="submit" class="btn btn-light border w-100">
                                <i class="bi bi-chat-dots me-1"></i> Chat dengan Penerima
                            </button>
                        </form>
                    @elseif (!getAuthUser())
                        <a href="{{ route('login') }}" class="btn btn-light border">
                            <i class="bi bi-chat-dots me-1"></i> Masuk untuk Chat
                        </a>
                    @endif
                    <a href="{{ route('donatur.campaign.laporan-pdf', $campaign->slug) }}" class="btn btn-light border">
                        <i class="bi bi-file-earmark-pdf me-1"></i> Export Laporan PDF
                    </a>
                </div>
            </div>

            {{-- QR Code campaign --}}
            <div class="wc-card p-4 text-center">
                <p class="small fw-semibold mb-2">QR Code Campaign</p>

                @if ($campaign->qr_code_path)
                    <div class="border rounded p-3 d-inline-block bg-white">
                        <img src="{{ asset('storage/' . $campaign->qr_code_path) }}" alt="QR Code {{ $campaign->judul }}"
                            width="160" height="160">
                    </div>
                    <p class="small text-secondary mt-2 mb-2">Scan untuk share campaign ini</p>
                    <a href="{{ asset('storage/' . $campaign->qr_code_path) }}" download="QR-{{ $campaign->slug }}.svg"
                        class="small">
                        <i class="bi bi-download me-1"></i>Unduh QR
                    </a>
                @else
                    <p class="small text-secondary mb-0">QR code belum tersedia untuk campaign ini.</p>
                @endif
            </div>
        </div>
    </div>

@endsection
