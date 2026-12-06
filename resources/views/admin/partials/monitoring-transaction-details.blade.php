{{-- Display locally stored metadata only. This does not query Midtrans APIs. --}}
@foreach ($donasi as $item)
    @if ($item->jenis === 'uang')
        <div class="modal fade" id="paymentDetail{{ $item->id }}" tabindex="-1"
             aria-labelledby="paymentTitle{{ $item->id }}" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="paymentTitle{{ $item->id }}">Detail Transaksi Donasi #{{ $item->id }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-secondary">Status ini tersimpan di WeCare, bukan hasil permintaan langsung ke Midtrans.</p>
                        <dl class="row mb-0">
                            <dt class="col-sm-4">Campaign</dt><dd class="col-sm-8">{{ $item->Campaign?->judul ?? '-' }}</dd>
                            <dt class="col-sm-4">Donatur (internal)</dt><dd class="col-sm-8">{{ $item->Donatur?->name ?? '-' }}</dd>
                            <dt class="col-sm-4">Nominal</dt><dd class="col-sm-8">Rp{{ number_format((float) $item->nominal, 0, ',', '.') }}</dd>
                            <dt class="col-sm-4">Order ID</dt><dd class="col-sm-8 text-break"><code>{{ $item->order_id ?: '-' }}</code></dd>
                            <dt class="col-sm-4">Status WeCare</dt><dd class="col-sm-8">{{ str_replace('_', ' ', ucfirst($item->status)) }}</dd>
                            <dt class="col-sm-4">Detail pembayaran</dt><dd class="col-sm-8">{{ $item->payment_status_detail ?: '-' }}</dd>
                            <dt class="col-sm-4">Status webhook</dt><dd class="col-sm-8">{{ $item->webhook_transaction_status ?: '-' }}</dd>
                            <dt class="col-sm-4">Fraud status</dt><dd class="col-sm-8">{{ $item->webhook_fraud_status ?: '-' }}</dd>
                            <dt class="col-sm-4">Webhook diproses</dt>
                            <dd class="col-sm-8">{{ $item->webhook_processed_at ? \Illuminate\Support\Carbon::parse($item->webhook_processed_at)->format('d M Y H:i') : '-' }}</dd>
                            <dt class="col-sm-4">Donasi rutin</dt><dd class="col-sm-8">{{ $item->is_recurring ? 'Ya' : 'Tidak' }}{{ $item->frequency ? ' (' . ucfirst($item->frequency) . ')' : '' }}</dd>
                        </dl>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endforeach
