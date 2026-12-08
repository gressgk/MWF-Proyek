<?php

namespace App\Http\Controllers\Donatur;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Services\CourierMapper;
use App\Services\GoodsReceiptService;
use App\Services\ShipmentTrackingService;
use App\Services\ShippingQuoteService;
use App\Support\ExactShippingInput;
use Illuminate\Contracts\Encryption\EncryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DonasiBarangController extends Controller
{
    private const EXCLUDED_OLD_INPUT = [
        'shipping_quote_token',
        'origin_selection_token',
        'recipient_phone_last5',
    ];

    public function __construct(
        private ShippingQuoteService $quoteService,
        private CourierMapper $courierMapper,
        private ShipmentTrackingService $trackingService
    ) {}

    public function index(Campaign $campaign)
    {
        abort_unless(
            $campaign->status === 'aktif' &&
            in_array($campaign->tipe_bantuan, ['barang', 'keduanya']),
            404
        );

        $itemKategori = ItemCategory::all();
        $couriers = $this->courierMapper->supportedLocalCouriers();
        $shippingEnabled = $this->quoteService->isShippingEnabled();
        $shippingSchemaReady = $this->quoteService->hasCampaignDestinationSchema()
            && $this->quoteService->hasShipmentQuotationSchema();
        $canCollectJneTrackingPhone = $this->trackingService->isTrackingEnabled()
            && $this->trackingService->hasTrackingSchema();
        $shippingLocationsUrl = route('donatur.donasi.barang.shipping.locations', $campaign->slug);
        $shippingQuotesUrl = route('donatur.donasi.barang.shipping.quotes', $campaign->slug);

        return view('donatur.donasi-barang', compact(
            'campaign',
            'itemKategori',
            'couriers',
            'shippingEnabled',
            'shippingSchemaReady',
            'canCollectJneTrackingPhone',
            'shippingLocationsUrl',
            'shippingQuotesUrl'
        ));
    }

    public function store(Request $request, Campaign $campaign)
    {
        $this->authorize('create', Donation::class);

        $validated = $request->validate([
            'nama_barang' => 'required|string|max:255',
            'item_category_id' => [
                'required',
                Rule::exists('item_categories', 'id')->whereNull('deleted_at'),
            ],
            'jumlah_barang' => [
                'required',
                'integer',
                'min:1',
                'max:' . GoodsReceiptService::MAX_UNSIGNED_INT,
            ],
            'foto_barang' => 'required|image|mimes:jpg,jpeg,png,webp|max:2048',
            'catatan' => 'nullable|string',
            'is_anonim' => 'nullable|boolean',
            'metode_pengiriman' => 'required|in:dikirim_sendiri,diantar_langsung',
            'ekspedisi' => [
                'required_if:metode_pengiriman,dikirim_sendiri',
                'nullable',
                Rule::in($this->courierMapper->supportedLocalCouriers()),
            ],
            'no_resi' => 'required_if:metode_pengiriman,dikirim_sendiri|nullable|string|max:255',
            'layanan_kurir' => 'nullable|string|max:100',
            'shipping_quote_token' => 'nullable|string',
            'origin_selection_token' => 'nullable|string',
        ]);

        // Find an active campaign that accepts goods donations
        abort_unless(
            $campaign->status === 'aktif' &&
            in_array($campaign->tipe_bantuan, ['barang', 'keduanya']),
            404
        );

        // Verify the selected item category
        $itemKategori = ItemCategory::findOrFail(
            $validated['item_category_id']
        );

        if (strtolower($itemKategori->slug) === 'makanan') {
            return back()
                ->withErrors(['item_category_id' => 'Donasi makanan tidak diterima.'])
                ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
        }

        $rawRecipientPhone = ExactShippingInput::extractFormField($request, 'recipient_phone_last5');
        if ($rawRecipientPhone['conflict']) {
            return back()
                ->withErrors(['recipient_phone_last5' => 'Parameter verifikasi nomor telepon penerima tidak konsisten.'])
                ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
        }

        $donor = getAuthUser();
        $isSelfShipped = $validated['metode_pengiriman'] === 'dikirim_sendiri';
        $quoteRecord = null;
        $shipmentPayload = null;

        if ($isSelfShipped) {
            $rawWeight = ExactShippingInput::extractFormField($request, 'berat_gram');
            if ($rawWeight['conflict']) {
                return back()
                    ->withErrors(['berat_gram' => 'Parameter berat paket tidak konsisten.'])
                    ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
            }

            $validatedWeightGrams = null;
            if ($rawWeight['present'] && $rawWeight['value'] !== null && $rawWeight['value'] !== '') {
                $validatedWeightGrams = ExactShippingInput::parseWeightGrams($rawWeight['value']);
                if ($validatedWeightGrams === null) {
                    return back()
                        ->withErrors(['berat_gram' => 'Berat paket harus berupa bilangan bulat antara 1 hingga 500.000 gram.'])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }
            }

            $formCourier = ExactShippingInput::extractFormField($request, 'ekspedisi');
            if ($formCourier['conflict'] || !$formCourier['present'] || !is_string($formCourier['value'])) {
                return back()
                    ->withErrors(['ekspedisi' => 'Ekspedisi pengiriman wajib dipilih dari formulir.'])
                    ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
            }
            $submittedCourier = $formCourier['value'];
            $canonicalCourier = $this->courierMapper->normalizeLocalName($submittedCourier);

            $validatedRecipientPhoneLast5 = null;
            $hasSubmittedPhone = $rawRecipientPhone['present']
                && $rawRecipientPhone['value'] !== null
                && $rawRecipientPhone['value'] !== '';

            if ($this->courierMapper->requiresRecipientPhoneLast5($canonicalCourier) && $hasSubmittedPhone) {
                if (!$this->trackingService->isTrackingEnabled() || !$this->trackingService->hasTrackingSchema()) {
                    return back()
                        ->withErrors(['recipient_phone_last5' => 'Verifikasi tracking otomatis JNE sedang tidak tersedia. Kosongkan kolom tersebut untuk melanjutkan donasi secara manual.'])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }

                if (!is_string($rawRecipientPhone['value']) || preg_match('/\A[0-9]{5}\z/', $rawRecipientPhone['value']) !== 1) {
                    return back()
                        ->withErrors(['recipient_phone_last5' => '5 digit terakhir nomor telepon penerima harus terdiri dari tepat 5 angka.'])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }

                $validatedRecipientPhoneLast5 = $rawRecipientPhone['value'];
            }

            $formQuoteToken = ExactShippingInput::extractFormField($request, 'shipping_quote_token');
            if ($formQuoteToken['conflict']) {
                return back()
                    ->withErrors(['shipping_quote_token' => 'Token estimasi ongkos kirim tidak valid.'])
                    ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
            }

            $shipmentSchemaReady = $this->quoteService->hasShipmentQuotationSchema();
            $campaignSchemaReady = $this->quoteService->hasCampaignDestinationSchema();
            $submittedQuoteToken = $formQuoteToken['present'] ? $formQuoteToken['value'] : null;
            $hasQuoteToken = is_string($submittedQuoteToken) && trim($submittedQuoteToken) !== '';

            if ($hasQuoteToken) {
                if (!$shipmentSchemaReady || !$campaignSchemaReady) {
                    return back()
                        ->withErrors(['shipping_quote_token' => 'Skema estimasi ongkos kirim belum tersedia.'])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }

                // Require authoritative user-and-campaign-bound origin selection proof.
                $formOriginToken = ExactShippingInput::extractFormField($request, 'origin_selection_token');
                $submittedOriginToken = ($formOriginToken['present'] && !$formOriginToken['conflict']) ? $formOriginToken['value'] : null;
                if ($formOriginToken['conflict'] || !is_string($submittedOriginToken) || trim($submittedOriginToken) === '') {
                    return back()
                        ->withErrors(['shipping_quote_token' => 'Asal pengiriman wajib dipilih untuk menggunakan estimasi ongkos kirim. Silakan pilih asal pengiriman dan cek ongkir ulang, atau lanjut tanpa estimasi ongkir.'])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }

                $resolvedOrigin = $this->quoteService->resolveLocationSelectionToken(
                    trim($submittedOriginToken),
                    $donor,
                    ShippingQuoteService::PURPOSE_DONOR_ORIGIN,
                    (int) $campaign->id
                );
                if ($resolvedOrigin === null) {
                    return back()
                        ->withErrors(['shipping_quote_token' => 'Asal pengiriman tidak valid atau sudah kedaluwarsa. Silakan pilih ulang asal pengiriman dan cek ongkir ulang, atau lanjut tanpa estimasi ongkir.'])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }

                // Raw origin_destination_id must never override the verified proof and must match if supplied.
                $rawOriginIdField = ExactShippingInput::extractFormField($request, 'origin_destination_id');
                if ($rawOriginIdField['conflict']) {
                    return back()
                        ->withErrors(['shipping_quote_token' => 'Asal pengiriman tidak konsisten. Silakan cek ongkir ulang.'])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }
                if ($rawOriginIdField['present'] && $rawOriginIdField['value'] !== null && $rawOriginIdField['value'] !== '') {
                    $parsedRawOriginId = ExactShippingInput::parsePositiveLocationId($rawOriginIdField['value']);
                    if ($parsedRawOriginId === null || $parsedRawOriginId !== $resolvedOrigin['destination_id']) {
                        return back()
                            ->withErrors(['shipping_quote_token' => 'Asal pengiriman tidak konsisten dengan bukti lokasi terpilih. Silakan cek ongkir ulang.'])
                            ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                    }
                }

                $formService = ExactShippingInput::extractFormField($request, 'layanan_kurir');
                if ($formService['conflict']) {
                    return back()
                        ->withErrors(['shipping_quote_token' => 'Layanan kurir tidak konsisten.'])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }
                $submittedService = ($formService['present'] && is_string($formService['value']))
                    ? trim($formService['value'])
                    : null;

                $quoteCheck = $this->quoteService->validateQuoteToken(
                    trim($submittedQuoteToken),
                    $donor,
                    $campaign,
                    [
                        'courier' => $submittedCourier,
                        'berat_gram' => $validatedWeightGrams,
                        'origin_destination_id' => $resolvedOrigin['destination_id'],
                        'layanan_kurir' => $submittedService,
                    ]
                );

                if (!$quoteCheck['ok']) {
                    return back()
                        ->withErrors(['shipping_quote_token' => $quoteCheck['message']])
                        ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
                }

                $quoteRecord = $quoteCheck['quote'];
                $shipmentPayload = [
                    'ekspedisi' => $quoteRecord['courier'],
                    'no_resi' => $validated['no_resi'],
                    'origin_destination_id' => $quoteRecord['origin_destination_id'],
                    'destination_id' => $quoteRecord['destination_id'],
                    'berat_gram' => $quoteRecord['weight_grams'],
                    'layanan_kurir' => $quoteRecord['service'],
                    'estimasi_ongkir' => number_format($quoteRecord['cost_idr'], 2, '.', ''),
                    'status' => 'dikirim',
                ];
            } else {
                $shipmentPayload = [
                    'ekspedisi' => $canonicalCourier,
                    'no_resi' => $validated['no_resi'],
                    'status' => 'dikirim',
                ];

                if ($shipmentSchemaReady) {
                    $shipmentPayload['origin_destination_id'] = null;
                    $shipmentPayload['destination_id'] = null;
                    $shipmentPayload['berat_gram'] = $validatedWeightGrams;
                    $shipmentPayload['layanan_kurir'] = null;
                    $shipmentPayload['estimasi_ongkir'] = null;
                }
            }

            if ($validatedRecipientPhoneLast5 !== null && $this->trackingService->hasTrackingSchema()) {
                $shipmentPayload['recipient_phone_last5'] = $validatedRecipientPhoneLast5;
            }
        }

        // Store the uploaded item photo safely before opening the DB transaction
        try {
            $fotoPath = $request->file('foto_barang')
                ->store('donations/items', 'public');
        } catch (\Throwable) {
            return back()
                ->withErrors(['foto_barang' => 'Gagal menyimpan foto barang. Silakan coba lagi.'])
                ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
        }

        if (!is_string($fotoPath) || trim($fotoPath) === '') {
            return back()
                ->withErrors(['foto_barang' => 'Gagal menyimpan foto barang. Silakan coba lagi.'])
                ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
        }

        try {
            DB::transaction(function () use ($validated, $campaign, $fotoPath, $request, $donor, $isSelfShipped, $quoteRecord, $shipmentPayload) {
                $lockedCampaign = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();

                abort_unless(
                    $lockedCampaign->status === 'aktif' &&
                    in_array($lockedCampaign->tipe_bantuan, ['barang', 'keduanya']),
                    404
                );

                if ($quoteRecord !== null) {
                    $recheck = $this->quoteService->revalidateLockedCampaignQuote($quoteRecord, $lockedCampaign);
                    if (!$recheck['ok']) {
                        throw ValidationException::withMessages([
                            'shipping_quote_token' => [$recheck['message']],
                        ]);
                    }
                }

                // Create donation record
                $donation = Donation::create([
                    'campaign_id' => $lockedCampaign->id,
                    'user_id' => $donor->id,
                    'jenis' => 'barang',
                    'is_anonim' => $request->boolean('is_anonim'),
                    'item_category_id' => $validated['item_category_id'],
                    'nama_barang' => $validated['nama_barang'],
                    'jumlah_barang' => $validated['jumlah_barang'],
                    'satuan_barang' => $lockedCampaign->satuan_barang ?? 'pcs',
                    'foto_barang' => $fotoPath,
                    'catatan' => $validated['catatan'] ?? null,
                    'metode_pengiriman' => $validated['metode_pengiriman'],
                    'status' => 'menunggu_konfirmasi',
                ]);

                // Create shipment record ONLY for self-delivery
                if ($isSelfShipped && $shipmentPayload !== null) {
                    $donation->Shipment()->create($shipmentPayload);
                }
            });
        } catch (\Throwable $e) {
            try {
                Storage::disk('public')->delete($fotoPath);
            } catch (\Throwable) {
                // Cleanup failure must never hide the original persistence or validation failure.
            }

            if ($e instanceof EncryptException) {
                return back()
                    ->withErrors(['recipient_phone_last5' => 'Gagal mengamankan data verifikasi pengiriman. Silakan coba lagi atau kosongkan kolom verifikasi.'])
                    ->withInput($request->except(self::EXCLUDED_OLD_INPUT));
            }

            throw $e;
        }

        return redirect()
            ->route('donatur.campaign.show', $campaign->slug)
            ->with('success', 'Donasi barang berhasil dikirim!');
    }
}
