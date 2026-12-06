@extends('layout.penerima')

@section('judul', 'Campaign Saya')

@section('konten')

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h5 class="fw-bold mb-0">Campaign Saya</h5>
        <a href="{{ route('mitra.campaign.create') }}" class="wc-btn-primary"><i class="bi bi-plus-lg me-1"></i>Buat
            Campaign</a>
    </div>

    <div class="wc-card p-3">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr class="text-secondary small text-uppercase">
                        <th>Campaign</th>
                        <th>Tipe Bantuan</th>
                        <th>Urgensi</th>
                        <th>Status</th>
                        <th>QR Code</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($campaigns as $campaign)
                        <tr>
                            {{-- Foto sampul + judul --}}
                            <td>
                                <div class="d-flex align-items-center gap-3">
                                    @if ($campaign->foto_sampul)
                                        <img src="{{ asset('storage/' . $campaign->foto_sampul) }}"
                                            alt="Foto {{ $campaign->judul }}" width="64" height="64"
                                            class="rounded-3 flex-shrink-0" style="object-fit: cover;">
                                    @else
                                        <div class="rounded-3 d-flex align-items-center justify-content-center flex-shrink-0"
                                            style="width: 64px; height: 64px; background: linear-gradient(135deg, #FBDCD3, #FDEFD9);">
                                            <i class="bi bi-heart-fill text-white"></i>
                                        </div>
                                    @endif

                                    <span class="fw-semibold">{{ $campaign->judul }}</span>
                                </div>
                            </td>

                            <td class="text-capitalize">{{ $campaign->tipe_bantuan }}</td>

                            <td>
                                <span class="wc-badge wc-badge-{{ $campaign->urgensi }}">
                                    {{ ucfirst($campaign->urgensi) }}
                                </span>
                            </td>

                            <td>
                                @php
                                    $warna = match ($campaign->status) {
                                        'aktif' => 'success',
                                        'pending_approval', 'draft' => 'warning',
                                        'selesai' => 'secondary',
                                        default => 'danger',
                                    };
                                @endphp

                                <span class="badge text-bg-{{ $warna }}">
                                    {{ str_replace('_', ' ', ucfirst($campaign->status)) }}
                                </span>

                                @if ($campaign->status === 'ditolak' && $campaign->alasan_ditolak)
                                    <div class="small text-danger mt-2">
                                        <strong>Alasan penolakan:</strong>
                                        {{ $campaign->alasan_ditolak }}
                                    </div>
                                @endif
                            </td>

                            <td>
                                @if ($campaign->qr_code_path)
                                    <div class="d-flex align-items-center gap-2">
                                        <img src="{{ asset('storage/' . $campaign->qr_code_path) }}"
                                            alt="QR Code {{ $campaign->judul }}" width="65" height="65">

                                        <a href="{{ asset('storage/' . $campaign->qr_code_path) }}"
                                            download="QR-{{ $campaign->slug }}.svg" class="small">
                                            Download
                                        </a>
                                    </div>
                                @elseif ($campaign->status === 'ditolak')
                                    <span class="small text-secondary">-</span>
                                @else
                                    <p class="small text-secondary mb-0">
                                        QR code tersedia setelah campaign disetujui admin.
                                    </p>
                                @endif
                            </td>

                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <a href="{{ route('mitra.campaign.edit', $campaign->id) }}" class="small">
                                        Edit
                                    </a>

                                    <form action="{{ route('mitra.campaign.destroy', $campaign->id) }}" method="POST"
                                        class="m-0"
                                        onsubmit="return confirm('Are you sure you want to delete this campaign?')">
                                        @csrf
                                        @method('DELETE')

                                        <button type="submit"
                                            class="btn btn-link p-0 small text-danger text-decoration-none">
                                            Hapus
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-secondary py-4">Belum ada campaign. Yuk buat campaign
                                pertamamu.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="d-flex justify-content-center mt-4">
        {{ $campaigns->links() }}
    </div>

@endsection
