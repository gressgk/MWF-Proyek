(function () {
    'use strict';

    var DEBOUNCE_MS = 400;
    var MIN_SEARCH_LENGTH = 2;

    function formatIdr(amount) {
        if (typeof amount !== 'number' || !Number.isFinite(amount)) {
            return '-';
        }
        return 'Rp' + Math.trunc(amount).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function readCsrfToken(formEl) {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) {
            return meta.getAttribute('content');
        }
        if (formEl) {
            var tokenInput = formEl.querySelector('input[name="_token"]');
            if (tokenInput && tokenInput.value) {
                return tokenInput.value;
            }
        }
        return '';
    }

    function clearElement(el) {
        if (!el) return;
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    }

    function setAlert(el, variant, text) {
        if (!el) return;
        if (!text) {
            el.className = 'd-none';
            el.textContent = '';
            return;
        }
        el.className = 'alert alert-' + variant + ' py-2 px-3 small mb-2';
        el.textContent = text;
    }

    async function safeFetchJson(url, options) {
        var response = await fetch(url, options);
        var contentType = (response.headers.get('content-type') || '').toLowerCase();

        if (response.status === 401 || response.status === 419) {
            return {
                ok: false,
                status: response.status,
                error_code: 'session_expired',
                message: 'Sesi Anda telah berakhir. Silakan muat ulang halaman dan masuk kembali.'
            };
        }

        if (!contentType.includes('application/json')) {
            return {
                ok: false,
                status: response.status,
                error_code: 'unexpected_response',
                message: 'Respons server tidak valid. Anda tetap dapat melanjutkan secara manual.'
            };
        }

        var data;
        try {
            data = await response.json();
        } catch (err) {
            return {
                ok: false,
                status: response.status,
                error_code: 'invalid_json',
                message: 'Respons layanan tidak dapat diproses.'
            };
        }

        if (!data || typeof data !== 'object') {
            return {
                ok: false,
                status: response.status,
                error_code: 'invalid_payload',
                message: 'Format respons layanan tidak valid.'
            };
        }

        data.status = response.status;
        return data;
    }

    function renderLocationList(container, items, onSelect) {
        clearElement(container);
        if (!Array.isArray(items) || items.length === 0) {
            var emptyItem = document.createElement('div');
            emptyItem.className = 'list-group-item small text-secondary';
            emptyItem.textContent = 'Lokasi tidak ditemukan.';
            container.appendChild(emptyItem);
            container.classList.remove('d-none');
            return;
        }

        items.forEach(function (item) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'list-group-item list-group-item-action small text-start';
            btn.setAttribute('role', 'option');
            btn.textContent = typeof item.label === 'string' ? item.label : '';
            btn.addEventListener('click', function () {
                onSelect(item);
            });
            container.appendChild(btn);
        });
        container.classList.remove('d-none');
    }

    function initDonasiBarangShipping() {
        var root = document.getElementById('donasiBarangShippingRoot');
        if (!root) return;

        var form = root.closest('form');
        var radioSelf = document.getElementById('kirimSendiri');
        var radioDirect = document.getElementById('diantarLangsung');
        var selfSection = document.getElementById('shippingSelfSection');
        var ekspedisiSelect = document.getElementById('ekspedisiSelect');
        var noResiInput = document.getElementById('noResiInput');
        var beratGramInput = document.getElementById('beratGramInput');
        var originSearchInput = document.getElementById('originSearchInput');
        var originResults = document.getElementById('originSearchResults');
        var originSelectedBox = document.getElementById('originSelectedBox');
        var originTokenInput = document.getElementById('originSelectionTokenInput');
        var originStatusBox = document.getElementById('originStatusBox');
        var cekOngkirBtn = document.getElementById('cekOngkirBtn');
        var skipQuoteBtn = document.getElementById('skipQuoteBtn');
        var quoteLoading = document.getElementById('quoteLoading');
        var quoteStatusBox = document.getElementById('quoteStatusBox');
        var quoteOptionsList = document.getElementById('quoteOptionsList');
        var selectedQuoteSummary = document.getElementById('selectedQuoteSummary');
        var quoteTokenInput = document.getElementById('shippingQuoteTokenInput');
        var layananKurirInput = document.getElementById('layananKurirInput');
        var jnePhoneGroup = document.getElementById('jneRecipientPhoneGroup');
        var jnePhoneInput = document.getElementById('recipientPhoneLast5Input');
        var submitBtn = document.getElementById('submitDonasiBarangBtn');

        var locationsUrl = root.getAttribute('data-locations-url') || '';
        var quotesUrl = root.getAttribute('data-quotes-url') || '';
        var canQuote = root.getAttribute('data-can-quote') === '1';
        var canCollectJnePhone = root.getAttribute('data-can-collect-jne-phone') === '1';

        var debounceTimer = null;
        var lastSearchedQuery = '';
        var locationAbort = null;
        var quoteAbort = null;
        var locationGen = 0;
        var quoteGen = 0;
        var selectedOriginLabel = '';

        function invalidateLocationSearch() {
            if (debounceTimer) {
                clearTimeout(debounceTimer);
                debounceTimer = null;
            }
            if (locationAbort) {
                locationAbort.abort();
                locationAbort = null;
            }
            locationGen++;
            if (originResults) {
                clearElement(originResults);
                originResults.classList.add('d-none');
            }
        }

        function hasActiveOrVisibleQuoteState() {
            var hasSelected = Boolean(quoteTokenInput && quoteTokenInput.value !== '');
            var hasOptions = Boolean(
                quoteOptionsList
                && !quoteOptionsList.classList.contains('d-none')
                && quoteOptionsList.children.length > 0
            );
            var hasSummary = Boolean(selectedQuoteSummary && !selectedQuoteSummary.classList.contains('d-none'));
            return hasSelected || hasOptions || hasSummary || quoteAbort !== null;
        }

        function invalidateQuote(noticeMessage) {
            if (quoteAbort) {
                quoteAbort.abort();
                quoteAbort = null;
            }
            quoteGen++;
            if (quoteTokenInput) quoteTokenInput.value = '';
            if (layananKurirInput) layananKurirInput.value = '';
            clearElement(quoteOptionsList);
            if (quoteOptionsList) quoteOptionsList.classList.add('d-none');
            if (selectedQuoteSummary) {
                selectedQuoteSummary.classList.add('d-none');
                selectedQuoteSummary.textContent = '';
            }
            if (quoteLoading) {
                quoteLoading.classList.add('d-none');
            }
            if (cekOngkirBtn) {
                cekOngkirBtn.disabled = !isSelfShippingSelected() || !canQuote;
            }
            if (noticeMessage) {
                setAlert(quoteStatusBox, 'info', noticeMessage);
            } else {
                setAlert(quoteStatusBox, 'info', '');
            }
        }

        function clearOriginSelection() {
            if (originTokenInput) originTokenInput.value = '';
            selectedOriginLabel = '';
            if (originSelectedBox) {
                originSelectedBox.classList.add('d-none');
                originSelectedBox.textContent = '';
            }
        }

        function isSelfShippingSelected() {
            return Boolean(radioSelf && radioSelf.checked);
        }

        function syncJneRecipientPhoneVisibility() {
            var show = Boolean(
                canCollectJnePhone
                && isSelfShippingSelected()
                && ekspedisiSelect
                && ekspedisiSelect.value === 'JNE'
            );

            if (jnePhoneGroup) {
                jnePhoneGroup.classList.toggle('d-none', !show);
            }
            if (jnePhoneInput) {
                if (!show) {
                    jnePhoneInput.value = '';
                    jnePhoneInput.disabled = true;
                } else {
                    jnePhoneInput.disabled = false;
                }
            }
        }

        function syncShippingMethodVisibility() {
            var selfSelected = isSelfShippingSelected();

            if (selfSection) {
                selfSection.classList.toggle('d-none', !selfSelected);
                var controls = selfSection.querySelectorAll('input, select, button, textarea');
                controls.forEach(function (ctrl) {
                    if (ctrl.id === 'recipientPhoneLast5Input') {
                        return;
                    }
                    if (ctrl.id === 'cekOngkirBtn') {
                        ctrl.disabled = !selfSelected || !canQuote;
                    } else {
                        ctrl.disabled = !selfSelected;
                    }
                });
            }

            if (ekspedisiSelect) {
                ekspedisiSelect.required = selfSelected;
            }
            if (noResiInput) {
                noResiInput.required = selfSelected;
            }

            syncJneRecipientPhoneVisibility();

            if (!selfSelected) {
                invalidateLocationSearch();
                clearOriginSelection();
                invalidateQuote('');
                setAlert(originStatusBox, 'info', '');
            }
        }

        if (radioSelf) {
            radioSelf.addEventListener('change', syncShippingMethodVisibility);
            radioSelf.addEventListener('click', syncShippingMethodVisibility);
        }
        if (radioDirect) {
            radioDirect.addEventListener('change', syncShippingMethodVisibility);
            radioDirect.addEventListener('click', syncShippingMethodVisibility);
        }

        if (originSearchInput && canQuote) {
            originSearchInput.addEventListener('input', function () {
                var raw = originSearchInput.value || '';
                var normalized = raw.trim().replace(/\s+/g, ' ');

                // Immediately advance location generation and abort stale searches before debounce.
                invalidateLocationSearch();

                // Any manual edit differing from the selected origin clears origin proof & all quote state.
                if (normalized !== selectedOriginLabel) {
                    var hadOrigin = Boolean(originTokenInput && originTokenInput.value !== '');
                    var hadQuote = hasActiveOrVisibleQuoteState();
                    clearOriginSelection();
                    invalidateQuote((hadOrigin || hadQuote)
                        ? 'Asal pengiriman berubah. Silakan pilih lokasi asal dan cek ongkir ulang.'
                        : '');
                }

                if (!isSelfShippingSelected()) {
                    return;
                }

                if (normalized.length < MIN_SEARCH_LENGTH) {
                    lastSearchedQuery = '';
                    setAlert(originStatusBox, 'info', '');
                    return;
                }

                if (normalized === lastSearchedQuery && originTokenInput && originTokenInput.value !== '') {
                    return;
                }

                var scheduledGen = locationGen;
                debounceTimer = setTimeout(async function () {
                    if (scheduledGen !== locationGen || !isSelfShippingSelected()) return;

                    var ctrl = new AbortController();
                    locationAbort = ctrl;
                    lastSearchedQuery = normalized;

                    setAlert(originStatusBox, 'secondary', 'Mencari lokasi asal...');

                    try {
                        var url = locationsUrl + '?q=' + encodeURIComponent(normalized) + '&limit=10&offset=0';
                        var data = await safeFetchJson(url, {
                            method: 'GET',
                            headers: { 'Accept': 'application/json' },
                            signal: ctrl.signal,
                            credentials: 'same-origin'
                        });

                        if (scheduledGen !== locationGen || !isSelfShippingSelected()) {
                            return;
                        }

                        if (!data.ok) {
                            clearElement(originResults);
                            if (originResults) originResults.classList.add('d-none');
                            setAlert(originStatusBox, 'warning', data.message || 'Pencarian lokasi belum tersedia.');
                            return;
                        }

                        setAlert(originStatusBox, 'info', '');
                        renderLocationList(originResults, data.items || [], function (selected) {
                            if (scheduledGen !== locationGen || !isSelfShippingSelected()) {
                                return;
                            }
                            if (originTokenInput) originTokenInput.value = selected.selection_token || '';
                            selectedOriginLabel = typeof selected.label === 'string' ? selected.label : '';
                            if (originSearchInput) originSearchInput.value = selectedOriginLabel;
                            lastSearchedQuery = selectedOriginLabel.trim().replace(/\s+/g, ' ');
                            if (originSelectedBox) {
                                originSelectedBox.classList.remove('d-none');
                                originSelectedBox.textContent = 'Asal terpilih: ' + selectedOriginLabel;
                            }
                            if (originResults) {
                                clearElement(originResults);
                                originResults.classList.add('d-none');
                            }
                            invalidateQuote('');
                        });
                    } catch (err) {
                        if (err && err.name === 'AbortError') {
                            return;
                        }
                        if (scheduledGen !== locationGen || !isSelfShippingSelected()) {
                            return;
                        }
                        setAlert(originStatusBox, 'warning', 'Koneksi pencarian lokasi gagal. Anda tetap dapat mengirim donasi secara manual.');
                    } finally {
                        if (locationAbort === ctrl) {
                            locationAbort = null;
                        }
                    }
                }, DEBOUNCE_MS);
            });
        }

        if (beratGramInput) {
            beratGramInput.addEventListener('input', function () {
                var hadQuote = hasActiveOrVisibleQuoteState();
                invalidateQuote(hadQuote
                    ? 'Berat paket berubah. Silakan cek ongkir ulang atau lanjut tanpa estimasi.'
                    : '');
            });
        }

        if (ekspedisiSelect) {
            ekspedisiSelect.addEventListener('change', function () {
                syncJneRecipientPhoneVisibility();
                var hadQuote = hasActiveOrVisibleQuoteState();
                invalidateQuote(hadQuote
                    ? 'Ekspedisi berubah. Silakan cek ongkir ulang atau lanjut tanpa estimasi.'
                    : '');
            });
        }

        if (skipQuoteBtn) {
            skipQuoteBtn.addEventListener('click', function () {
                invalidateQuote('Melanjutkan tanpa estimasi ongkir. Isi nomor resi untuk mengirim donasi.');
            });
        }

        if (cekOngkirBtn && canQuote) {
            cekOngkirBtn.addEventListener('click', async function () {
                if (!isSelfShippingSelected()) return;

                var originToken = originTokenInput ? originTokenInput.value.trim() : '';
                if (!originToken) {
                    setAlert(quoteStatusBox, 'warning', 'Silakan pilih asal pengiriman dari daftar lokasi terlebih dahulu.');
                    return;
                }

                var rawWeight = beratGramInput ? beratGramInput.value.trim() : '';
                if (!/^[1-9]\d{0,5}$/.test(rawWeight) || Number(rawWeight) > 500000) {
                    setAlert(quoteStatusBox, 'warning', 'Berat paket harus bilangan bulat antara 1 hingga 500.000 gram.');
                    return;
                }

                var courier = ekspedisiSelect ? ekspedisiSelect.value : '';
                if (!courier) {
                    setAlert(quoteStatusBox, 'warning', 'Pilih ekspedisi terlebih dahulu.');
                    return;
                }

                invalidateQuote('');
                var currentGen = ++quoteGen;
                var ctrl = new AbortController();
                quoteAbort = ctrl;
                var reqOrigin = originToken;
                var reqWeight = rawWeight;
                var reqCourier = courier;

                if (quoteLoading) quoteLoading.classList.remove('d-none');
                cekOngkirBtn.disabled = true;

                function matchesActiveQuoteContext() {
                    return currentGen === quoteGen
                        && isSelfShippingSelected()
                        && (originTokenInput ? originTokenInput.value.trim() : '') === reqOrigin
                        && (beratGramInput ? beratGramInput.value.trim() : '') === reqWeight
                        && (ekspedisiSelect ? ekspedisiSelect.value : '') === reqCourier;
                }

                try {
                    var data = await safeFetchJson(quotesUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': readCsrfToken(form)
                        },
                        body: JSON.stringify({
                            origin_selection_token: reqOrigin,
                            weight_grams: Number(reqWeight),
                            courier: reqCourier
                        }),
                        signal: ctrl.signal,
                        credentials: 'same-origin'
                    });

                    if (!matchesActiveQuoteContext()) {
                        return;
                    }

                    if (!data.ok) {
                        setAlert(quoteStatusBox, 'warning', (data.message || 'Estimasi ongkos kirim belum tersedia.') + ' Anda tetap dapat melanjutkan tanpa estimasi ongkir.');
                        return;
                    }

                    var quotes = Array.isArray(data.quotes) ? data.quotes : [];
                    if (quotes.length === 0) {
                        setAlert(quoteStatusBox, 'info', data.message || 'Tidak ada layanan pengiriman tersedia untuk rute dan berat tersebut. Anda tetap dapat melanjutkan tanpa estimasi ongkir.');
                        return;
                    }

                    clearElement(quoteOptionsList);
                    quotes.forEach(function (q, idx) {
                        var label = document.createElement('label');
                        label.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center gap-2';

                        var left = document.createElement('div');
                        left.className = 'd-flex align-items-center gap-2';

                        var radio = document.createElement('input');
                        radio.type = 'radio';
                        radio.name = 'selected_quote_choice';
                        radio.className = 'form-check-input mt-0';
                        radio.value = String(idx);
                        radio.addEventListener('change', function () {
                            if (!matchesActiveQuoteContext()) {
                                return;
                            }
                            if (quoteTokenInput) quoteTokenInput.value = q.quote_token || '';
                            if (layananKurirInput) layananKurirInput.value = q.service || '';
                            if (selectedQuoteSummary) {
                                selectedQuoteSummary.classList.remove('d-none');
                                var etdText = q.etd ? (' (Estimasi ' + q.etd + ' hari)') : '';
                                selectedQuoteSummary.textContent = 'Estimasi dipilih: ' + q.courier + ' ' + q.service + ' — ' + formatIdr(q.cost_idr) + etdText;
                            }
                        });

                        var textWrap = document.createElement('div');
                        var title = document.createElement('div');
                        title.className = 'fw-semibold small';
                        title.textContent = (q.courier || '') + ' ' + (q.service || '');

                        var desc = document.createElement('div');
                        desc.className = 'text-secondary small';
                        desc.textContent = (q.description || '') + (q.etd ? (' · ETD ' + q.etd) : '');

                        textWrap.appendChild(title);
                        textWrap.appendChild(desc);
                        left.appendChild(radio);
                        left.appendChild(textWrap);

                        var price = document.createElement('span');
                        price.className = 'fw-bold text-primary small text-nowrap';
                        price.textContent = formatIdr(q.cost_idr);

                        label.appendChild(left);
                        label.appendChild(price);
                        quoteOptionsList.appendChild(label);
                    });

                    quoteOptionsList.classList.remove('d-none');
                    setAlert(quoteStatusBox, 'success', 'Pilih salah satu layanan pengiriman di bawah ini atau lanjutkan tanpa estimasi.');
                } catch (err) {
                    if (err && err.name === 'AbortError') {
                        return;
                    }
                    if (!matchesActiveQuoteContext()) {
                        return;
                    }
                    setAlert(quoteStatusBox, 'warning', 'Gagal mengambil estimasi ongkos kirim. Anda tetap dapat melanjutkan secara manual.');
                } finally {
                    if (quoteAbort === ctrl) {
                        quoteAbort = null;
                    }
                    if (currentGen === quoteGen) {
                        if (quoteLoading) quoteLoading.classList.add('d-none');
                        if (cekOngkirBtn) cekOngkirBtn.disabled = !isSelfShippingSelected() || !canQuote;
                    }
                }
            });
        }

        if (form && submitBtn) {
            form.addEventListener('submit', function () {
                if (submitBtn.disabled) return;
                submitBtn.disabled = true;
            });
        }

        syncShippingMethodVisibility();
    }

    function initCampaignDestinationPicker() {
        var root = document.getElementById('campaignDestinationPickerRoot');
        if (!root) return;

        var searchInput = document.getElementById('campaignDestinationSearchInput');
        var resultsList = document.getElementById('campaignDestinationResults');
        var tokenInput = document.getElementById('campaignDestinationTokenInput');
        var clearFlagInput = document.getElementById('clearShippingDestinationInput');
        var selectedBadge = document.getElementById('campaignDestinationSelectedLabel');
        var clearBtn = document.getElementById('clearCampaignDestinationBtn');
        var statusBox = document.getElementById('campaignDestinationStatusBox');
        var tipeSelect = document.querySelector('select[name="tipe_bantuan"]');

        var locationsUrl = root.getAttribute('data-locations-url') || '';
        var enabled = root.getAttribute('data-shipping-enabled') === '1';
        var savedLabel = (root.getAttribute('data-saved-label') || '').trim();

        var debounceTimer = null;
        var abortCtrl = null;
        var gen = 0;
        var lastQuery = '';
        var pendingLabel = '';
        var explicitClear = false;

        function renderDestinationBadge() {
            if (!selectedBadge) return;
            if (tokenInput && tokenInput.value !== '' && pendingLabel !== '') {
                selectedBadge.textContent = 'Tujuan terpilih: ' + pendingLabel;
            } else if (!explicitClear && savedLabel !== '') {
                selectedBadge.textContent = 'Tujuan saat ini: ' + savedLabel;
            } else {
                selectedBadge.textContent = 'Belum ada tujuan pengiriman dipilih.';
            }
        }

        function invalidateSearch() {
            if (debounceTimer) {
                clearTimeout(debounceTimer);
                debounceTimer = null;
            }
            if (abortCtrl) {
                abortCtrl.abort();
                abortCtrl = null;
            }
            gen++;
            clearElement(resultsList);
            if (resultsList) resultsList.classList.add('d-none');
        }

        function invalidatePendingSelection() {
            if (tokenInput) tokenInput.value = '';
            pendingLabel = '';
            renderDestinationBadge();
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                invalidateSearch();
                if (tokenInput) tokenInput.value = '';
                pendingLabel = '';
                explicitClear = true;
                if (clearFlagInput) clearFlagInput.value = '1';
                if (searchInput) searchInput.value = '';
                lastQuery = '';
                renderDestinationBadge();
                setAlert(statusBox, 'info', 'Tujuan pengiriman akan dihapus saat campaign disimpan.');
            });
        }

        if (tipeSelect) {
            tipeSelect.addEventListener('change', function () {
                if (tipeSelect.value === 'uang') {
                    invalidateSearch();
                    invalidatePendingSelection();
                    if (searchInput) searchInput.value = '';
                    lastQuery = '';
                    setAlert(statusBox, 'info', '');
                } else {
                    renderDestinationBadge();
                }
            });
        }

        if (searchInput && enabled) {
            searchInput.addEventListener('input', function () {
                var normalized = (searchInput.value || '').trim().replace(/\s+/g, ' ');

                // Immediately invalidate prior debounce/fetch generation before scheduling a new search.
                invalidateSearch();

                // Editing search text clears only pending unsaved selection while preserving any saved destination.
                if (tokenInput && tokenInput.value !== '' && normalized !== pendingLabel) {
                    invalidatePendingSelection();
                }

                if (tipeSelect && tipeSelect.value === 'uang') {
                    return;
                }

                if (normalized.length < MIN_SEARCH_LENGTH) {
                    lastQuery = '';
                    setAlert(statusBox, 'info', '');
                    return;
                }

                if (normalized === lastQuery && tokenInput && tokenInput.value !== '') {
                    return;
                }

                var scheduledGen = gen;
                debounceTimer = setTimeout(async function () {
                    if (scheduledGen !== gen || (tipeSelect && tipeSelect.value === 'uang')) {
                        return;
                    }

                    var ctrl = new AbortController();
                    abortCtrl = ctrl;
                    lastQuery = normalized;

                    setAlert(statusBox, 'secondary', 'Mencari tujuan pengiriman...');

                    try {
                        var url = locationsUrl + '?q=' + encodeURIComponent(normalized) + '&limit=10&offset=0';
                        var data = await safeFetchJson(url, {
                            method: 'GET',
                            headers: { 'Accept': 'application/json' },
                            signal: ctrl.signal,
                            credentials: 'same-origin'
                        });

                        if (scheduledGen !== gen || (tipeSelect && tipeSelect.value === 'uang')) return;

                        if (!data.ok) {
                            clearElement(resultsList);
                            if (resultsList) resultsList.classList.add('d-none');
                            setAlert(statusBox, 'warning', data.message || 'Pencarian lokasi belum tersedia.');
                            return;
                        }

                        setAlert(statusBox, 'info', '');
                        renderLocationList(resultsList, data.items || [], function (selected) {
                            if (scheduledGen !== gen || (tipeSelect && tipeSelect.value === 'uang')) {
                                return;
                            }
                            var label = typeof selected.label === 'string' ? selected.label : '';
                            if (tokenInput) tokenInput.value = selected.selection_token || '';
                            pendingLabel = label;
                            explicitClear = false;
                            if (clearFlagInput) clearFlagInput.value = '0';
                            if (searchInput) searchInput.value = label;
                            lastQuery = label.trim().replace(/\s+/g, ' ');
                            renderDestinationBadge();
                            clearElement(resultsList);
                            if (resultsList) resultsList.classList.add('d-none');
                        });
                    } catch (err) {
                        if (err && err.name === 'AbortError') return;
                        if (scheduledGen !== gen || (tipeSelect && tipeSelect.value === 'uang')) return;
                        setAlert(statusBox, 'warning', 'Koneksi pencarian lokasi gagal.');
                    } finally {
                        if (abortCtrl === ctrl) {
                            abortCtrl = null;
                        }
                    }
                }, DEBOUNCE_MS);
            });
        }

        renderDestinationBadge();
    }

    document.addEventListener('DOMContentLoaded', function () {
        initDonasiBarangShipping();
        initCampaignDestinationPicker();
    });
})();
