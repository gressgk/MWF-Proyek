@extends('layout.admin')

@section('judul', 'Preview Campaign')

@section('konten')

    <a href="{{ route('admin.approve-campaign') }}" class="small text-decoration-none">&larr; Kembali</a>

    <div class="row g-3 mt-1">
        {{-- Kiri: foto, badge, judul, deskripsi --}}
        <div class="col-lg-8">
            <div class="wc-card p-3">
                @if ($campaign->foto_sampul)
                    <div class="rounded-3 overflow-hidden mb-3 bg-white border" style="height: 300px;">
                        <img src="{{ asset('storage/' . $campaign->foto_sampul) }}" alt="Foto sampul" class="w-100 h-100"
                            style="object-fit: contain; object-position: center;">
                    </div>
                @endif

                <div class="d-flex gap-2 mb-2">
                    <span class="wc-badge wc-badge-{{ $campaign->urgensi }}">{{ ucfirst($campaign->urgensi) }}</span>
                    <span class="wc-badge wc-badge-biasa">
                        {{ $campaign->kategori_lainnya ?: $campaign->Category->nama ?? '-' }}
                    </span>
                </div>

                <h5 class="fw-bold mb-1">{{ $campaign->judul }}</h5>
                <p class="small text-secondary mb-3">oleh {{ $campaign->Penerima->name ?? '-' }}</p>
                <p class="small mb-0" style="white-space: pre-line">{{ $campaign->deskripsi }}</p>
            </div>
        </div>

        {{-- Kanan: detail + aksi --}}
        <div class="col-lg-4">
            @php
                $butuhUang = $campaign->tipe_bantuan !== 'barang';
                $butuhBarang = in_array($campaign->tipe_bantuan, ['barang', 'keduanya']);
                $labelBantuan = match ($campaign->tipe_bantuan) {
                    'barang' => 'Barang',
                    'keduanya' => 'Uang & Barang',
                    default => 'Uang',
                };
            @endphp

            <div class="wc-card p-3 mb-3">
                <h6 class="fw-bold small mb-2">Bentuk Donasi</h6>
                <div class="d-flex gap-2 mb-3">
                    @if ($butuhUang)
                        <span class="wc-badge wc-badge-biasa">Uang</span>
                    @endif
                    @if ($butuhBarang)
                        <span class="wc-badge wc-badge-biasa">Barang</span>
                    @endif
                </div>

                <ul class="list-unstyled small mb-0">
                    @if ($butuhUang)
                        <li class="d-flex justify-content-between border-bottom py-1">
                            <span class="text-secondary">Target uang</span>
                            <span class="fw-semibold">Rp {{ number_format($campaign->target_nominal, 0, ',', '.') }}</span>
                        </li>
                    @endif
                    @if ($butuhBarang)
                        <li class="d-flex justify-content-between border-bottom py-1">
                            <span class="text-secondary">Target barang</span>
                            <span class="fw-semibold">
                                {{ number_format($campaign->target_barang, 0, ',', '.') }} {{ $campaign->satuan_barang }}
                            </span>
                        </li>
                    @endif
                </ul>
            </div>

            <div class="wc-card p-3 mb-3">
                <dl class="row small mb-0">
                    <dt class="col-5">Periode</dt>
                    <dd class="col-7">
                        {{ optional($campaign->tanggal_mulai)->format('d M Y') ?? '-' }} -
                        {{ optional($campaign->tanggal_selesai)->format('d M Y') ?? '-' }}
                    </dd>
                </dl>
            </div>

            <div class="d-flex gap-2">
                <form action="{{ url('admin/approve-campaign/' . $campaign->id . '/approve') }}" method="POST"
                    class="flex-fill">
                    @csrf
                    @method('PUT')
                    <button type="submit" class="btn btn-sm wc-btn-primary w-100">Approve</button>
                </form>
                <button class="btn btn-sm btn-outline-danger flex-fill" data-bs-toggle="modal"
                    data-bs-target="#rejectC{{ $campaign->id }}">Reject</button>
            </div>
        </div>
    </div>

    {{-- Modal reject --}}
    <div class="modal fade" id="rejectC{{ $campaign->id }}">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-body p-4">
                    <h6 class="fw-bold mb-3">Alasan Penolakan Campaign</h6>

                    <form action="{{ url('admin/approve-campaign/' . $campaign->id . '/reject') }}" method="POST">
                        @csrf
                        @method('PUT')

                        <textarea name="alasan_ditolak" class="form-control mb-3" rows="3"
                            placeholder="Jelaskan alasan penolakan campaign..." required></textarea>

                        <button type="submit" class="btn btn-danger w-100">Tolak Campaign</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

@endsection
