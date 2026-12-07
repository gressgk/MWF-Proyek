@extends('layout.penerima')

@section('judul', 'Donasi Masuk')

@push('styles')
    <style>
        body > .d-flex > .flex-grow-1 {
            min-width: 0;
        }

        .wc-donasi-masuk-table td,
        .wc-donasi-masuk-table th {
            overflow-wrap: break-word;
        }

        @media (max-width: 991.98px) {
            body > .d-flex {
                flex-direction: column;
            }

            body > .d-flex > aside.wc-sidebar {
                width: 100% !important;
                min-height: auto;
                border-right: 0;
                border-bottom: 1px solid var(--wc-border);
                padding: .75rem 1rem !important;
            }

            body > .d-flex > aside.wc-sidebar .wc-brand {
                margin-bottom: .5rem !important;
                font-size: 1.15rem;
            }

            body > .d-flex > aside.wc-sidebar .nav {
                flex-direction: row !important;
                flex-wrap: wrap;
                gap: .25rem;
                margin-bottom: .5rem !important;
            }

            body > .d-flex > aside.wc-sidebar .nav-link {
                padding: .35rem .65rem;
                font-size: .85rem;
                margin-bottom: 0;
            }

            body > .d-flex > aside.wc-sidebar [data-theme-toggle],
            body > .d-flex > aside.wc-sidebar #logoutForm {
                display: inline-block;
                width: auto !important;
                margin-bottom: 0 !important;
            }

            body > .d-flex > aside.wc-sidebar [data-theme-toggle],
            body > .d-flex > aside.wc-sidebar #logoutForm button {
                width: auto !important;
                padding: .35rem .65rem;
                font-size: .85rem;
            }

            body > .d-flex > .flex-grow-1 {
                width: 100%;
                min-width: 0;
                min-height: auto !important;
            }

            .wc-navbar {
                padding: .75rem 1rem !important;
                flex-wrap: wrap;
                gap: .5rem;
            }

            main.container-fluid {
                padding: .75rem !important;
            }

            .wc-card {
                padding: .75rem !important;
            }

            .wc-footer {
                padding: .75rem 1rem !important;
            }

            .table-responsive {
                max-width: 100%;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
            }

            .pagination {
                flex-wrap: wrap;
                justify-content: center;
                gap: .25rem;
            }
        }
    </style>
@endpush

@section('konten')

    @php
        $bulanIndo = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
            9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];
        $formatWib = static function (mixed $value) use ($bulanIndo): ?string {
            if ($value === null || $value === '') {
                return null;
            }

            try {
                if ($value instanceof \DateTimeInterface) {
                    $dt = \Carbon\CarbonImmutable::instance($value)->setTimezone('Asia/Jakarta');
                } elseif (is_string($value) && trim($value) !== '') {
                    $dt = \Carbon\CarbonImmutable::parse(trim($value), 'UTC')->setTimezone('Asia/Jakarta');
                } else {
                    return null;
                }

                $bulan = $bulanIndo[(int) $dt->format('n')] ?? $dt->format('M');

                return $dt->format('d') . ' ' . $bulan . ' ' . $dt->format('Y, H.i') . ' WIB';
            } catch (\Throwable) {
                return null;
            }
        };
    @endphp

    <h5 class="fw-bold mb-4">Donasi Masuk</h5>

    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
        </div>
    @endif

    @if (session('info'))
        <div class="alert alert-info alert-dismissible fade show" role="alert">
            {{ session('info') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
        </div>
    @endif

    <div class="wc-card p-3">
        <div class="table-responsive">
            <table class="table align-middle mb-0 wc-donasi-masuk-table">
                <thead>
                    <tr class="text-secondary small text-uppercase">
                        <th>Campaign</th>
                        <th>Dari</th>
                        <th>Detail</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($donasiMasuk as $donasi)
                        @php
                            $donorName = filled($donasi->Donatur?->name) ? $donasi->Donatur->name : '-';
                            $shipment = $donasi->jenis === 'barang' ? $donasi->Shipment : null;
                            $rawReceivedAt = $donasi->getRawOriginal('tanggal_diterima') ?? $donasi->tanggal_diterima;
                            $receivedWib = $donasi->jenis === 'barang' ? $formatWib($rawReceivedAt) : null;
                            $hasContradictoryTimestamp = $donasi->jenis === 'barang'
                                && $donasi->status === 'menunggu_konfirmasi'
                                && $rawReceivedAt !== null
                                && $rawReceivedAt !== '';
                        @endphp
                        <tr>
                            <td>{{ $donasi->Campaign?->judul ?? '-' }}</td>
                            <td>
                                <span>{{ $donorName }}</span>
                                @if ($donasi->is_anonim)
                                    <span class="small text-secondary d-block">Anonim untuk publik</span>
                                @endif
                            </td>
                            <td>
                                @if ($donasi->jenis === 'uang')
                                    <span>Rp{{ number_format((float) ($donasi->nominal ?? 0), 0, ',', '.') }}</span>
                                    @if ($donasi->is_recurring)
                                        <span class="small text-secondary d-block">
                                            Donasi rutin{{ filled($donasi->frequency) ? ' · ' . ucfirst($donasi->frequency) : '' }}
                                        </span>
                                    @endif
                                @else
                                    <span>
                                        {{ $donasi->jumlah_barang ?? '-' }}{{ filled($donasi->satuan_barang) ? ' ' . $donasi->satuan_barang : '' }}
                                        {{ $donasi->nama_barang ?? '-' }}
                                    </span>

                                    @if ($donasi->metode_pengiriman === 'diantar_langsung')
                                        <span class="small text-secondary d-block">Metode: Diantar langsung</span>
                                    @elseif ($donasi->metode_pengiriman === 'dikirim_sendiri')
                                        @if ($shipment)
                                            @php
                                                $hasQuotationMeta = (is_string($shipment->layanan_kurir) && trim($shipment->layanan_kurir) !== '')
                                                    || $shipment->estimasi_ongkir !== null
                                                    || $shipment->origin_destination_id !== null
                                                    || $shipment->destination_id !== null;
                                                $shipmentStatusLabel = match ($shipment->status) {
                                                    'dikirim' => 'Dikirim',
                                                    'dalam_perjalanan' => 'Dalam perjalanan',
                                                    'diterima' => 'Diterima menurut ekspedisi',
                                                    default => 'Status pengiriman belum diketahui',
                                                };
                                                $trackedWib = $formatWib($shipment->last_tracked_at);
                                            @endphp
                                            <span class="small text-secondary d-block">
                                                Metode: Dikirim sendiri ({{ $hasQuotationMeta ? 'dengan estimasi ongkir' : 'manual' }})
                                            </span>
                                            <span class="small text-secondary d-block">
                                                {{ filled($shipment->ekspedisi) ? $shipment->ekspedisi : 'Ekspedisi tidak tercatat' }}
                                                &middot;
                                                Resi: {{ filled($shipment->no_resi) ? $shipment->no_resi : 'Belum tersedia' }}
                                            </span>
                                            @if ($hasQuotationMeta)
                                                <span class="small text-secondary d-block">
                                                    @if (filled($shipment->layanan_kurir))
                                                        Layanan: {{ $shipment->layanan_kurir }}
                                                    @endif
                                                    @if ($shipment->berat_gram !== null)
                                                        {{ filled($shipment->layanan_kurir) ? ' · ' : '' }}Berat: {{ number_format((int) $shipment->berat_gram, 0, ',', '.') }} gram
                                                    @endif
                                                    @if ($shipment->estimasi_ongkir !== null)
                                                        {{ (filled($shipment->layanan_kurir) || $shipment->berat_gram !== null) ? ' · ' : '' }}Estimasi ongkir: Rp{{ number_format((float) $shipment->estimasi_ongkir, 0, ',', '.') }}
                                                    @endif
                                                </span>
                                            @elseif ($shipment->berat_gram !== null)
                                                <span class="small text-secondary d-block">
                                                    Berat: {{ number_format((int) $shipment->berat_gram, 0, ',', '.') }} gram
                                                </span>
                                            @endif
                                            <span class="small text-secondary d-block">
                                                Status pengiriman: {{ $shipmentStatusLabel }}
                                            </span>
                                            <span class="small text-secondary d-block">
                                                @if ($trackedWib !== null)
                                                    Pembaruan tracking terakhir: {{ $trackedWib }}
                                                @else
                                                    Belum ada pembaruan tracking otomatis.
                                                @endif
                                            </span>
                                        @else
                                            <span class="small text-secondary d-block">Metode: Dikirim sendiri</span>
                                            <span class="small text-secondary d-block">Data pengiriman belum tersedia.</span>
                                        @endif
                                    @else
                                        <span class="small text-secondary d-block">Metode pengiriman tidak tercatat.</span>
                                        @if ($shipment)
                                            @php
                                                $legacyShipmentStatusLabel = match ($shipment->status) {
                                                    'dikirim' => 'Dikirim',
                                                    'dalam_perjalanan' => 'Dalam perjalanan',
                                                    'diterima' => 'Diterima menurut ekspedisi',
                                                    default => 'Status pengiriman belum diketahui',
                                                };
                                                $legacyTrackedWib = $formatWib($shipment->last_tracked_at);
                                            @endphp
                                            <span class="small text-secondary d-block">
                                                {{ filled($shipment->ekspedisi) ? $shipment->ekspedisi : 'Ekspedisi tidak tercatat' }}
                                                &middot;
                                                Resi: {{ filled($shipment->no_resi) ? $shipment->no_resi : 'Belum tersedia' }}
                                            </span>
                                            <span class="small text-secondary d-block">
                                                Status pengiriman: {{ $legacyShipmentStatusLabel }}
                                            </span>
                                            <span class="small text-secondary d-block">
                                                @if ($legacyTrackedWib !== null)
                                                    Pembaruan tracking terakhir: {{ $legacyTrackedWib }}
                                                @else
                                                    Belum ada pembaruan tracking otomatis.
                                                @endif
                                            </span>
                                        @endif
                                    @endif
                                @endif
                            </td>
                            <td>
                                @if ($donasi->jenis === 'uang')
                                    @php
                                        [$moneyBadgeClass, $moneyStatusLabel] = match ($donasi->status) {
                                            'terverifikasi' => ['text-bg-success', 'Pembayaran terverifikasi'],
                                            'menunggu_pembayaran' => ['text-bg-warning', 'Menunggu pembayaran'],
                                            'gagal' => ['text-bg-danger', 'Pembayaran gagal'],
                                            default => ['text-bg-secondary', str_replace('_', ' ', ucfirst((string) $donasi->status))],
                                        };
                                    @endphp
                                    <span class="badge {{ $moneyBadgeClass }}">{{ $moneyStatusLabel }}</span>
                                @else
                                    @php
                                        [$goodsBadgeClass, $goodsStatusLabel] = match ($donasi->status) {
                                            'diterima' => ['text-bg-success', 'Diterima'],
                                            'terverifikasi' => ['text-bg-success', 'Terverifikasi'],
                                            'menunggu_konfirmasi' => ['text-bg-warning', 'Menunggu konfirmasi fisik'],
                                            'gagal' => ['text-bg-danger', 'Gagal'],
                                            default => ['text-bg-secondary', str_replace('_', ' ', ucfirst((string) $donasi->status))],
                                        };
                                    @endphp
                                    <span class="badge {{ $goodsBadgeClass }}">{{ $goodsStatusLabel }}</span>
                                    @if (in_array($donasi->status, ['diterima', 'terverifikasi'], true))
                                        <span class="small text-secondary d-block mt-1">
                                            @if ($receivedWib !== null)
                                                Diterima: {{ $receivedWib }}
                                            @else
                                                Tanggal penerimaan tidak tercatat.
                                            @endif
                                        </span>
                                    @elseif ($hasContradictoryTimestamp)
                                        <span class="small text-danger d-block mt-1">
                                            Data konfirmasi perlu diperiksa.
                                        </span>
                                    @endif
                                @endif
                            </td>
                            <td>
                                @php
                                    $canConfirm = $donasi->jenis === 'barang'
                                        && $donasi->status === 'menunggu_konfirmasi'
                                        && !$hasContradictoryTimestamp
                                        && (auth()->user()?->can('konfirmasiDiterima', $donasi) ?? false);
                                @endphp
                                @if ($canConfirm)
                                    <form action="{{ url('mitra/donasi-masuk/' . $donasi->id . '/konfirmasi') }}"
                                        method="POST"
                                        onsubmit="return confirm('Apakah kamu yakin ingin mengonfirmasi donasi barang ini?')">
                                        @csrf
                                        @method('PUT')

                                        <button type="submit" class="btn btn-sm wc-btn-outline">
                                            Konfirmasi Diterima
                                        </button>
                                    </form>
                                @elseif ($donasi->jenis === 'barang' && in_array($donasi->status, ['terverifikasi', 'diterima'], true))
                                    <span class="small text-success-emphasis fw-semibold">
                                        <i class="bi bi-check-circle-fill me-1"></i>
                                        Terkonfirmasi
                                    </span>
                                @elseif ($hasContradictoryTimestamp)
                                    <span class="small text-danger">Tidak dapat dikonfirmasi</span>
                                @else
                                    <span class="small text-secondary">-</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-secondary py-4">Belum ada donasi masuk.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="d-flex justify-content-center mt-4">
        {{ $donasiMasuk->links() }}
    </div>

@endsection
