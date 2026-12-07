{{-- Grafik ini sengaja dipisah agar tidak mengubah tampilan grafik uang yang sudah ada. --}}
<div class="wc-card p-4 mt-3 mb-3" id="grafik-donasi-barang">
    <h6 class="fw-bold mb-1">Grafik Donasi Barang per Bulan</h6>
    <p class="small text-secondary mb-3">12 bulan terakhir • jumlah transaksi barang yang sudah dikonfirmasi (bukan total paket/pcs)</p>
    @if ($donasiBarangPerBulan->sum('total') === 0)
        <p class="small text-secondary">Belum ada donasi barang terverifikasi dalam 12 bulan terakhir.</p>
    @endif
    <div class="overflow-auto" role="group" aria-label="Grafik jumlah transaksi barang terverifikasi per bulan">
        <div class="d-flex align-items-end gap-2" style="min-width: 690px; height: 205px;">
            @foreach ($donasiBarangPerBulan as $data)
                <div class="d-flex flex-column align-items-center justify-content-end text-center"
                    style="flex: 1; height: 100%;"
                    title="{{ $data->label }}: {{ $data->total }} transaksi barang terverifikasi">
                    <small class="text-secondary mb-1" style="font-size: 10px;">{{ $data->total }}</small>
                    <div style="width: 100%; max-width: 34px; height: {{ $data->total > 0 ? max(8, round(($data->total / $maksGrafikBarang) * 140)) : 0 }}px; background: var(--wc-orange, #e79d45); border-radius: 6px 6px 0 0;"
                         aria-hidden="true"></div>
                    <small class="text-secondary mt-1" style="font-size: 10px;">{{ $data->label }}</small>
                </div>
            @endforeach
        </div>
    </div>
</div>
