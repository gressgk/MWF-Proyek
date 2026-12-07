@extends('layout.donatur')

@section('judul', 'Donasi Barang - WeCare')

@section('konten')

    <div class="row justify-content-center">
        <div class="col-lg-7">
            <div class="wc-card p-4 p-md-5">
                <div class="d-flex align-items-center gap-3 mb-4">
                    <img src="{{ asset('img/mascot/duck-box.png') }}" style="height: 60px;" alt="Maskot WeCare">
                    <div>
                        <h5 class="fw-bold mb-0">Donasi Barang</h5>
                        <p class="text-secondary small mb-0">untuk campaign "{{ $campaign->judul }}"</p>
                    </div>
                </div>

                @if ($errors->any())
                    <div class="alert alert-danger">
                        <strong>Please check the following errors:</strong>
                        <ul class="mb-0 mt-2">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (session('success'))
                    <div class="alert alert-success">
                        {{ session('success') }}
                    </div>
                @endif

                @php
                    $selectedMetode = old('metode_pengiriman', 'dikirim_sendiri');
                    $selectedEkspedisi = old('ekspedisi', $couriers[0] ?? 'JNE');
                    $hasCampaignDestination = !empty($campaign->shipping_destination_id) && !empty($campaign->shipping_destination_label);
                    $canQuote = !empty($shippingEnabled) && !empty($shippingSchemaReady) && $hasCampaignDestination;
                @endphp

                <form method="POST" action="{{ route('donatur.donasi.barang', $campaign->slug) }}"
                    enctype="multipart/form-data">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="namaBarangInput">Nama Barang</label>
                        <input type="text" name="nama_barang" id="namaBarangInput" class="form-control"
                            value="{{ old('nama_barang') }}"
                            placeholder="Contoh: Selimut, buku tulis, dll" required>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-semibold" for="itemCategorySelect">Kategori Barang</label>
                            <select name="item_category_id" id="itemCategorySelect" class="form-select" required>
                                @foreach ($itemKategori as $kat)
                                    <option value="{{ $kat->id }}"
                                        {{ (string) old('item_category_id') === (string) $kat->id ? 'selected' : '' }}>
                                        {{ $kat->nama }}
                                    </option>
                                @endforeach
                            </select>
                            <p class="small text-secondary mt-1 mb-0">Donasi barang tidak menerima kategori makanan.</p>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-semibold" for="jumlahBarangInput">Jumlah Barang</label>
                            <div class="input-group">
                                <input type="number" name="jumlah_barang" id="jumlahBarangInput" class="form-control"
                                    value="{{ old('jumlah_barang') }}" min="1" placeholder="0" required>
                                <span class="input-group-text">{{ $campaign->satuan_barang ?? 'pcs' }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="fotoBarangInput">Foto Barang</label>
                        <input type="file" name="foto_barang" id="fotoBarangInput" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="catatanBarangInput">Catatan</label>
                        <textarea name="catatan" id="catatanBarangInput" class="form-control" rows="2"
                            placeholder="Kondisi barang, informasi tambahan, dll">{{ old('catatan') }}</textarea>
                    </div>

                    <div class="form-check mb-4">
                        <input type="checkbox" name="is_anonim" id="anonimBarang" value="1"
                            {{ old('is_anonim') ? 'checked' : '' }}>
                        <label class="form-check-label" for="anonimBarang">Donasi sebagai anonim</label>
                    </div>

                    <label class="form-label fw-semibold">Metode Pengiriman</label>
                    <div class="mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="metode_pengiriman" id="kirimSendiri"
                                value="dikirim_sendiri" {{ $selectedMetode === 'dikirim_sendiri' ? 'checked' : '' }}>
                            <label class="form-check-label" for="kirimSendiri">Dikirim sendiri (isi ekspedisi &amp; no.
                                resi)</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="metode_pengiriman" id="diantarLangsung"
                                value="diantar_langsung" {{ $selectedMetode === 'diantar_langsung' ? 'checked' : '' }}>
                            <label class="form-check-label" for="diantarLangsung">Diantar langsung</label>
                        </div>
                    </div>

                    <div id="shippingSelfSection" class="{{ $selectedMetode === 'dikirim_sendiri' ? '' : 'd-none' }}">
                        <div id="donasiBarangShippingRoot"
                            data-locations-url="{{ $shippingLocationsUrl }}"
                            data-quotes-url="{{ $shippingQuotesUrl }}"
                            data-can-quote="{{ $canQuote ? '1' : '0' }}"
                            data-can-collect-jne-phone="{{ !empty($canCollectJneTrackingPhone) ? '1' : '0' }}"
                            class="wc-card p-3 mb-4 bg-light border-0" style="background-color: #FDF8F2 !important;">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <p class="small fw-semibold mb-0"><i class="bi bi-truck me-1"></i> Estimasi Ongkir</p>
                                <span class="badge text-bg-light border">Opsional</span>
                            </div>
                            <p class="small text-secondary mb-3">
                                Perkiraan biaya kirim bersifat informasional. Ongkos kirim dibayarkan langsung oleh donatur ke pihak ekspedisi, bukan melalui WeCare.
                            </p>

                            <div class="mb-3">
                                <label class="form-label small fw-semibold" for="tujuanPengirimanDisplay">Tujuan Pengiriman</label>
                                <input type="text" id="tujuanPengirimanDisplay" class="form-control form-control-sm"
                                    value="{{ $hasCampaignDestination ? $campaign->shipping_destination_label : 'Belum ditentukan oleh penggalang dana' }}"
                                    readonly>
                            </div>

                            @if (!$canQuote)
                                <div class="alert alert-secondary py-2 px-3 small mb-3" id="quoteUnavailableNotice">
                                    @if (empty($shippingEnabled) || empty($shippingSchemaReady))
                                        Estimasi ongkir otomatis sedang nonaktif. Anda tetap dapat mengisi ekspedisi dan nomor resi secara manual.
                                    @else
                                        Campaign ini belum menentukan tujuan pengiriman. Anda tetap dapat melanjutkan tanpa estimasi ongkir.
                                    @endif
                                </div>
                            @endif

                            <div class="mb-3 position-relative">
                                <label class="form-label small fw-semibold" for="originSearchInput">Asal Pengiriman</label>
                                <input type="text" id="originSearchInput" class="form-control form-control-sm"
                                    placeholder="Cari kota / kecamatan / kode pos asal (min. 2 karakter)"
                                    autocomplete="off" {{ $canQuote ? '' : 'disabled' }}>
                                <input type="hidden" name="origin_selection_token" id="originSelectionTokenInput" value="">
                                <div id="originStatusBox" class="d-none mt-2" aria-live="polite"></div>
                                <div id="originSelectedBox" class="small text-success fw-semibold mt-1 d-none"></div>
                                <div id="originSearchResults" class="list-group mt-1 d-none" role="listbox"
                                    aria-label="Hasil pencarian asal pengiriman"></div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-semibold" for="beratGramInput">Berat Paket (gram)</label>
                                    <input type="number" name="berat_gram" id="beratGramInput" class="form-control form-control-sm"
                                        value="{{ old('berat_gram') }}" min="1" max="500000" placeholder="Contoh: 1000">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-semibold" for="ekspedisiSelect">Ekspedisi</label>
                                    <select name="ekspedisi" id="ekspedisiSelect" class="form-select form-select-sm">
                                        @foreach ($couriers as $courierName)
                                            <option value="{{ $courierName }}"
                                                {{ $selectedEkspedisi === $courierName ? 'selected' : '' }}>
                                                {{ $courierName }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>

                            <div class="d-flex flex-wrap gap-2 mb-2">
                                <button type="button" id="cekOngkirBtn" class="btn btn-sm btn-outline-primary"
                                    {{ $canQuote ? '' : 'disabled' }}>
                                    Cek Ongkir
                                </button>
                                <button type="button" id="skipQuoteBtn" class="btn btn-sm btn-outline-secondary">
                                    Lanjut tanpa estimasi ongkir
                                </button>
                            </div>

                            <div id="quoteLoading" class="small text-secondary mb-2 d-none" aria-live="polite">
                                Mengambil estimasi ongkos kirim...
                            </div>
                            <div id="quoteStatusBox" class="d-none" aria-live="polite"></div>
                            <div id="quoteOptionsList" class="list-group mb-2 d-none" role="radiogroup"
                                aria-label="Pilih Layanan Pengiriman"></div>
                            <div id="selectedQuoteSummary" class="small fw-semibold text-success d-none"></div>

                            <input type="hidden" name="shipping_quote_token" id="shippingQuoteTokenInput" value="">
                            <input type="hidden" name="layanan_kurir" id="layananKurirInput" value="">
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-semibold" for="noResiInput">Nomor Resi</label>
                            <input type="text" name="no_resi" id="noResiInput" class="form-control"
                                value="{{ old('no_resi') }}" placeholder="Nomor resi">
                        </div>

                        @php
                            $showJnePhone = !empty($canCollectJneTrackingPhone)
                                && $selectedMetode === 'dikirim_sendiri'
                                && $selectedEkspedisi === 'JNE';
                        @endphp
                        <div id="jneRecipientPhoneGroup" class="mb-4 {{ $showJnePhone ? '' : 'd-none' }}">
                            <label class="form-label fw-semibold" for="recipientPhoneLast5Input">
                                5 digit terakhir nomor telepon penerima paket
                                <span class="text-secondary fw-normal small">(Opsional)</span>
                            </label>
                            <input type="text" name="recipient_phone_last5" id="recipientPhoneLast5Input"
                                class="form-control" inputmode="numeric" maxlength="5" autocomplete="off"
                                value="" placeholder="Contoh: 01234" {{ $showJnePhone ? '' : 'disabled' }}>
                            <div class="form-text small text-secondary">
                                Masukkan 5 digit terakhir nomor telepon penerima yang tercantum pada paket. Informasi ini hanya digunakan untuk verifikasi tracking JNE. Jika tidak diisi, donasi tetap dapat dikirim secara manual tanpa tracking otomatis.
                            </div>
                        </div>
                    </div>

                    <button type="submit" id="submitDonasiBarangBtn" class="wc-btn-primary w-100">Kirim Donasi Barang</button>
                </form>
            </div>
        </div>
    </div>

@endsection

@push('scripts')
    <script src="{{ asset('js/donatur-shipping.js') }}"></script>
@endpush
