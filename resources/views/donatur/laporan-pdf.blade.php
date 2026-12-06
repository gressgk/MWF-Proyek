<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Laporan Transparansi - {{ $campaign->judul }}</title>

    <style>
        @page {
            margin: 35px 40px 60px 40px;
        }

        body {
            font-family: DejaVu Sans, sans-serif;
            color: #4A3426;
            font-size: 11px;
            line-height: 1.6;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        /* ---------- Header ---------- */
        .header {
            border-bottom: 3px solid #F0A93B;
            padding-bottom: 12px;
            margin-bottom: 20px;
        }

        .brand {
            font-size: 24px;
            font-weight: bold;
            color: #F0A93B;
        }

        .subtitle {
            color: #8A7A6B;
            font-size: 10px;
        }

        .right {
            text-align: right;
        }

        /* ---------- Judul & info ---------- */
        h2 {
            font-size: 18px;
            margin: 0 0 10px 0;
            color: #4A3426;
        }

        h3 {
            font-size: 13px;
            color: #C97F14;
            margin: 0 0 8px 0;
        }

        .section-title {
            font-size: 13px;
            font-weight: bold;
            color: #C97F14;
            border-bottom: 1px solid #EADFCF;
            padding-bottom: 4px;
            margin: 22px 0 10px 0;
        }

        .info td {
            padding: 3px 0;
            vertical-align: top;
        }

        .info .label {
            width: 110px;
            color: #8A7A6B;
        }

        .badge {
            background: #FDEBD0;
            color: #C97F14;
            padding: 2px 8px;
            font-size: 10px;
            font-weight: bold;
        }

        /* ---------- Ringkasan ---------- */
        .summary {
            background: #FBF3E8;
            padding: 12px 14px;
        }

        .summary td {
            padding: 4px 0;
            vertical-align: top;
        }

        .summary .label {
            color: #8A7A6B;
            width: 34%;
        }

        .bar {
            background: #EDE3D3;
            height: 8px;
            width: 100%;
        }

        .bar-fill {
            background: #F0A93B;
            height: 8px;
        }

        .stat-box {
            border: 1px solid #EADFCF;
            padding: 8px 10px;
            text-align: center;
        }

        .stat-value {
            font-size: 14px;
            font-weight: bold;
            color: #C97F14;
        }

        .stat-label {
            font-size: 9px;
            color: #8A7A6B;
        }

        /* ---------- Laporan kegiatan ---------- */
        .report {
            border: 1px solid #EADFCF;
            padding: 12px 14px;
            margin-bottom: 14px;
            page-break-inside: avoid;
        }

        .report-date {
            color: #8A7A6B;
            font-size: 10px;
        }

        .amount-box {
            background: #FBF3E8;
            padding: 6px 10px;
            margin: 8px 0;
        }

        .amount {
            font-weight: bold;
            color: #C97F14;
        }

        .photo {
            width: 160px;
            margin: 4px 6px 4px 0;
            border: 1px solid #EADFCF;
        }

        .doc-link {
            color: #C97F14;
        }

        .empty {
            color: #8A7A6B;
            font-style: italic;
            padding: 10px 0;
        }

        /* ---------- Footer ---------- */
        .footer {
            position: fixed;
            bottom: -35px;
            left: 0;
            right: 0;
            border-top: 1px solid #EADFCF;
            padding-top: 6px;
            color: #8A7A6B;
            font-size: 9px;
        }

        .pagenum:before {
            content: counter(page);
        }
    </style>
</head>

<body>

    @php
        // Bentuk bantuan
        $butuhUang = $campaign->tipe_bantuan !== 'barang';
        $butuhBarang = in_array($campaign->tipe_bantuan, ['barang', 'keduanya']);

        // Progres
        $persenUang =
            $campaign->target_nominal > 0
                ? min(100, intval(($campaign->terkumpul_nominal / $campaign->target_nominal) * 100))
                : 0;
        $persenBarang =
            $campaign->target_barang > 0
                ? min(100, intval(($campaign->terkumpul_barang / $campaign->target_barang) * 100))
                : 0;

        // Dana terpakai & sisa (dijumlah dari semua laporan)
        $totalTerpakai = $campaign->Reports->sum('nominal_terpakai');
        $sisaDana = max(0, $campaign->terkumpul_nominal - $totalTerpakai);

        // Jumlah donatur (kalau perlu hanya donasi berhasil, filter di sini)
        $jumlahDonatur = $campaign->Donations->count();

        $tanggal = fn($date) => $date ? $date->locale('id')->translatedFormat('j F Y') : '-';
    @endphp

    {{-- HEADER --}}
    <div class="header">
        <table>
            <tr>
                <td>
                    <div class="brand">WeCare</div>
                    <div class="subtitle">Laporan Transparansi Campaign</div>
                </td>
                <td class="right subtitle">
                    Dicetak pada<br>
                    <strong>{{ $tanggal(now()) }}</strong>
                </td>
            </tr>
        </table>
    </div>

    {{-- INFO CAMPAIGN --}}
    <h2>{{ $campaign->judul }}</h2>

    <table class="info">
        <tr>
            <td class="label">Penerima</td>
            <td>{{ $campaign->Penerima->name ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">Kategori</td>
            <td>{{ $campaign->kategori_lainnya ?: $campaign->Category->nama ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">Periode</td>
            <td>{{ $tanggal($campaign->tanggal_mulai) }} - {{ $tanggal($campaign->tanggal_selesai) }}</td>
        </tr>
        <tr>
            <td class="label">Status</td>
            <td><span class="badge">{{ ucfirst(str_replace('_', ' ', $campaign->status)) }}</span></td>
        </tr>
    </table>

    {{-- RINGKASAN BANTUAN --}}
    <div class="section-title">Ringkasan Bantuan</div>

    <div class="summary">
        <table>
            @if ($butuhUang)
                <tr>
                    <td class="label">Target uang</td>
                    <td>Rp {{ number_format($campaign->target_nominal, 0, ',', '.') }}</td>
                </tr>
                <tr>
                    <td class="label">Uang terkumpul</td>
                    <td>
                        <strong>Rp {{ number_format($campaign->terkumpul_nominal, 0, ',', '.') }}</strong>
                        ({{ $persenUang }}%)
                        <div class="bar">
                            <div class="bar-fill" style="width: {{ $persenUang }}%"></div>
                        </div>
                    </td>
                </tr>
            @endif

            @if ($butuhBarang)
                <tr>
                    <td class="label">Target barang</td>
                    <td>{{ number_format($campaign->target_barang, 0, ',', '.') }} {{ $campaign->satuan_barang }}</td>
                </tr>
                <tr>
                    <td class="label">Barang terkumpul</td>
                    <td>
                        <strong>{{ number_format($campaign->terkumpul_barang, 0, ',', '.') }}
                            {{ $campaign->satuan_barang }}</strong>
                        ({{ $persenBarang }}%)
                        <div class="bar">
                            <div class="bar-fill" style="width: {{ $persenBarang }}%"></div>
                        </div>
                    </td>
                </tr>
            @endif
        </table>
    </div>

    <table style="margin-top: 10px; border-spacing: 0;">
        <tr>
            <td style="width: 33%; padding-right: 6px;">
                <div class="stat-box">
                    <div class="stat-value">{{ $jumlahDonatur }}</div>
                    <div class="stat-label">Jumlah donasi masuk</div>
                </div>
            </td>
            @if ($butuhUang)
                <td style="width: 33%; padding: 0 3px;">
                    <div class="stat-box">
                        <div class="stat-value">Rp {{ number_format($totalTerpakai, 0, ',', '.') }}</div>
                        <div class="stat-label">Dana sudah digunakan</div>
                    </div>
                </td>
                <td style="width: 33%; padding-left: 6px;">
                    <div class="stat-box">
                        <div class="stat-value">Rp {{ number_format($sisaDana, 0, ',', '.') }}</div>
                        <div class="stat-label">Sisa dana</div>
                    </div>
                </td>
            @endif
        </tr>
    </table>

    {{-- LAPORAN KEGIATAN --}}
    <div class="section-title">Laporan Penggunaan Bantuan</div>

    @forelse ($campaign->Reports as $report)

        <div class="report">

            <table>
                <tr>
                    <td>
                        <h3 style="margin: 0;">{{ $report->judul }}</h3>
                    </td>
                    <td class="right report-date">{{ $tanggal($report->created_at) }}</td>
                </tr>
            </table>

            <p style="margin: 6px 0;">{{ $report->isi }}</p>

            @if ($butuhUang || ($report->nominal_terpakai ?? 0) > 0)
                <div class="amount-box">
                    Dana digunakan:
                    <span class="amount">Rp {{ number_format($report->nominal_terpakai ?? 0, 0, ',', '.') }}</span>
                </div>
            @endif

            {{-- Foto bukti --}}
            @php
                $photos = $report->Photos->pluck('foto_path')->toArray();

                if ($report->foto_bukti) {
                    $photos[] = $report->foto_bukti;
                }
            @endphp

            @if (count($photos) > 0)
                <div style="margin-top: 6px; color: #8A7A6B; font-size: 10px;">Foto bukti kegiatan</div>

                @foreach ($photos as $photo)
                    @php
                        $photoPath = storage_path('app/public/' . $photo);
                    @endphp

                    @if (file_exists($photoPath))
                        <img src="{{ $photoPath }}" class="photo" alt="Foto bukti">
                    @endif
                @endforeach
            @endif

            {{-- Dokumen pendukung --}}
            @if ($report->dokumen_bukti)
                <p style="margin: 8px 0 0 0;">
                    <strong>Dokumen pendukung:</strong>
                    <a class="doc-link" href="{{ asset('storage/' . $report->dokumen_bukti) }}">Buka dokumen (PDF)</a>
                </p>
            @endif

        </div>

    @empty

        <p class="empty">Belum ada laporan penggunaan bantuan yang dipublikasikan.</p>

    @endforelse

    {{-- Catatan --}}
    <p class="subtitle" style="margin-top: 16px;">
        Halaman campaign online:
        <a class="doc-link" href="{{ route('donatur.campaign.show', $campaign->slug) }}">
            {{ route('donatur.campaign.show', $campaign->slug) }}
        </a>
    </p>

    {{-- FOOTER --}}
    <div class="footer">
        <table>
            <tr>
                <td>&copy; {{ date('Y') }} WeCare. Berbagi kebaikan, bersama.</td>
                <td class="right">Halaman <span class="pagenum"></span></td>
            </tr>
        </table>
    </div>

</body>

</html>
