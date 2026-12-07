<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\Donation;
use App\Services\CourierMapper;
use App\Services\ShippingQuoteService;
use App\Support\ExactShippingInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShippingQuotationController extends Controller
{
    public function __construct(
        private ShippingQuoteService $quoteService,
        private CourierMapper $courierMapper
    ) {}

    public function donorLocations(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorize('create', Donation::class);

        abort_unless(
            $campaign->status === 'aktif' &&
            in_array($campaign->tipe_bantuan, ['barang', 'keduanya'], true),
            404
        );

        return $this->handleLocationSearch(
            $request,
            getAuthUser(),
            ShippingQuoteService::PURPOSE_DONOR_ORIGIN,
            (int) $campaign->id
        );
    }

    public function donorQuotes(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorize('create', Donation::class);

        abort_unless(
            $campaign->status === 'aktif' &&
            in_array($campaign->tipe_bantuan, ['barang', 'keduanya'], true),
            404
        );

        $rawWeight = ExactShippingInput::extractJsonOrFormPostField($request, 'weight_grams');
        $weightGrams = ($rawWeight['present'] && empty($rawWeight['conflict']) && empty($rawWeight['malformed']))
            ? ExactShippingInput::parseWeightGrams($rawWeight['value'])
            : null;

        if ($weightGrams === null) {
            return response()->json([
                'ok' => false,
                'error_code' => 'invalid_input',
                'message' => 'Berat paket harus berupa bilangan bulat antara 1 hingga 500.000 gram.',
                'quotes' => [],
            ], 422);
        }

        $rawOriginToken = ExactShippingInput::extractJsonOrFormPostField($request, 'origin_selection_token');
        if (!empty($rawOriginToken['conflict']) || !empty($rawOriginToken['malformed'])) {
            return response()->json([
                'ok' => false,
                'error_code' => 'invalid_input',
                'message' => 'Format permintaan estimasi ongkos kirim tidak valid.',
                'quotes' => [],
            ], 422);
        }

        $originToken = ($rawOriginToken['present'] && is_string($rawOriginToken['value']))
            ? trim($rawOriginToken['value'])
            : '';

        if ($originToken === '') {
            return response()->json([
                'ok' => false,
                'error_code' => 'invalid_origin_selection',
                'message' => 'Silakan pilih asal pengiriman terlebih dahulu.',
                'quotes' => [],
            ], 422);
        }

        $rawCourier = ExactShippingInput::extractJsonOrFormPostField($request, 'courier');
        if (!empty($rawCourier['conflict']) || !empty($rawCourier['malformed'])) {
            return response()->json([
                'ok' => false,
                'error_code' => 'invalid_input',
                'message' => 'Format permintaan estimasi ongkos kirim tidak valid.',
                'quotes' => [],
            ], 422);
        }

        $courier = ($rawCourier['present'] && is_string($rawCourier['value']))
            ? trim($rawCourier['value'])
            : '';

        if ($courier === '' || !$this->courierMapper->supportsCost($courier)) {
            return response()->json([
                'ok' => false,
                'error_code' => 'unsupported_courier',
                'message' => 'Ekspedisi yang dipilih tidak didukung untuk estimasi ongkos kirim.',
                'quotes' => [],
            ], 422);
        }

        $result = $this->quoteService->requestQuotesForCampaign(
            getAuthUser(),
            $campaign,
            $originToken,
            $weightGrams,
            $courier
        );

        return response()->json([
            'ok' => $result['ok'],
            'error_code' => $result['error_code'],
            'message' => $result['message'],
            'destination_label' => $result['destination_label'],
            'quotes' => $result['quotes'],
        ], $result['http_status']);
    }

    public function recipientCreateLocations(Request $request): JsonResponse
    {
        $this->authorize('create', Campaign::class);

        return $this->handleLocationSearch(
            $request,
            getAuthUser(),
            ShippingQuoteService::PURPOSE_CAMPAIGN_CREATE,
            null
        );
    }

    public function recipientEditLocations(Request $request, Campaign $campaign): JsonResponse
    {
        $user = getAuthUser();
        $this->authorize('update', $campaign);
        abort_unless((int) $campaign->user_id === (int) $user->id, 403);

        return $this->handleLocationSearch(
            $request,
            $user,
            ShippingQuoteService::PURPOSE_CAMPAIGN_EDIT,
            (int) $campaign->id
        );
    }

    private function handleLocationSearch(
        Request $request,
        $user,
        string $purpose,
        ?int $campaignId
    ): JsonResponse {
        $rawSearch = ExactShippingInput::extractQueryField($request, 'q');
        if (!$rawSearch['present']) {
            $rawSearch = ExactShippingInput::extractQueryField($request, 'search');
        }

        if (!$rawSearch['present'] || !is_string($rawSearch['value'])) {
            return response()->json([
                'ok' => false,
                'error_code' => 'invalid_input',
                'message' => 'Kata kunci lokasi harus berupa teks.',
                'items' => [],
            ], 422);
        }

        $rawLimit = ExactShippingInput::extractQueryField($request, 'limit');
        $limit = $rawLimit['present']
            ? ExactShippingInput::parseInt($rawLimit['value'], 1, 50, false)
            : 10;

        $rawOffset = ExactShippingInput::extractQueryField($request, 'offset');
        $offset = $rawOffset['present']
            ? ExactShippingInput::parseInt($rawOffset['value'], 0, 1000, true)
            : 0;

        if ($limit === null || $offset === null) {
            return response()->json([
                'ok' => false,
                'error_code' => 'invalid_input',
                'message' => 'Parameter paginasi pencarian lokasi tidak valid.',
                'items' => [],
            ], 422);
        }

        $result = $this->quoteService->searchLocationsForContext(
            $user,
            $purpose,
            $campaignId,
            $rawSearch['value'],
            $limit,
            $offset
        );

        return response()->json([
            'ok' => $result['ok'],
            'error_code' => $result['error_code'],
            'message' => $result['message'],
            'items' => $result['items'],
        ], $result['http_status']);
    }
}
