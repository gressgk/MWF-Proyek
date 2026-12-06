{{-- Extended, read-only monitoring filters. Values are validated by MonitoringDonationQuery. --}}
<div class="row g-2 mt-2 align-items-end">
    <div class="col-md-3">
        <label for="tanggal_dari" class="form-label small">Dari tanggal</label>
        <input id="tanggal_dari" name="tanggal_dari" type="date" class="form-control"
            value="{{ $filters['tanggal_dari'] ?? '' }}">
    </div>
    <div class="col-md-3">
        <label for="tanggal_sampai" class="form-label small">Sampai tanggal</label>
        <input id="tanggal_sampai" name="tanggal_sampai" type="date" class="form-control"
            value="{{ $filters['tanggal_sampai'] ?? '' }}">
    </div>
    <div class="col-md-3">
        <a class="btn btn-outline-success w-100"
            href="{{ route('admin.monitoring-donasi.export', array_filter($filters ?? [], fn ($value) => $value !== null && $value !== '')) }}">
            <i class="bi bi-file-earmark-spreadsheet me-1" aria-hidden="true"></i>Ekspor CSV (sesuai filter)
        </a>
    </div>
    <div class="col-md-3 small text-secondary">
        CSV berisi data internal Admin; jangan dibagikan ke publik.
    </div>
</div>
