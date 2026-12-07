<?php

namespace App\Http\Controllers\Donatur;

use App\Http\Controllers\Controller;
use App\Models\Donation;
use App\Models\Shipment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionScheduleService;
use Carbon\CarbonImmutable;
use DateTimeInterface;

class RiwayatController extends Controller
{
    private const SUPPORTED_FREQUENCIES = ['mingguan', 'bulanan'];

    private const BULAN_INDO = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    public function index(SubscriptionScheduleService $scheduleService)
    {
        $user = getAuthUser();
        if (! $user instanceof User) {
            abort(401);
        }
        if (! $user->isDonatur()) {
            abort(403);
        }

        $this->authorize('viewAny', Donation::class);

        $riwayat = Donation::query()
            ->with([
                'Campaign:id,judul,slug,status',
                'Shipment:id,donation_id,ekspedisi,no_resi,origin_destination_id,destination_id,berat_gram,layanan_kurir,estimasi_ongkir,status,last_tracked_at',
                'Subscription:id,subscription_id,user_id,campaign_id,frequency,status,management_state,next_execution_at,metadata,operation_guard_at,operation_guard_owner',
            ])
            ->where('user_id', $user->id)
            ->latest()
            ->orderByDesc('id')
            ->paginate(10);

        $historyRows = self::prepareHistoryRows($riwayat, $user, $scheduleService);

        return view('donatur.riwayat', compact('riwayat', 'historyRows'));
    }

    /**
     * Build allowlisted presentation rows for paginated donations without exposing raw models or secrets.
     *
     * @param iterable<int, Donation> $donations
     * @return array<int, array<string, mixed>>
     */
    public static function prepareHistoryRows(
        iterable $donations,
        User $donor,
        SubscriptionScheduleService $scheduleService,
        ?DateTimeInterface $evaluationTime = null
    ): array {
        $rows = [];
        foreach ($donations as $donasi) {
            if (! $donasi instanceof Donation) {
                continue;
            }
            $rows[] = self::buildPresentationRow($donasi, $donor, $scheduleService, $evaluationTime);
        }

        return $rows;
    }

    /**
     * Transform a single Donation into a read-only, allowlisted presentation structure.
     *
     * @return array<string, mixed>
     */
    public static function buildPresentationRow(
        Donation $donasi,
        User $donor,
        SubscriptionScheduleService $scheduleService,
        ?DateTimeInterface $evaluationTime = null
    ): array {
        $campaign = $donasi->Campaign;
        $hasCampaign = $campaign !== null && filled($campaign->judul);
        $campaignTitle = $hasCampaign ? trim((string) $campaign->judul) : 'Campaign tidak tersedia';
        $campaignUrl = ($hasCampaign && $campaign->status === 'aktif' && filled($campaign->slug))
            ? route('donatur.campaign.show', $campaign->slug)
            : null;

        $isMoney = $donasi->jenis === 'uang';
        $isGoods = $donasi->jenis === 'barang';
        $jenisLabel = match ($donasi->jenis) {
            'uang' => 'Uang',
            'barang' => 'Barang',
            default => 'Tidak diketahui',
        };

        $classification = $isMoney
            ? self::resolveMoneyRecurringClassification($donasi)
            : [
                'is_recurring' => false,
                'money_kind_label' => null,
                'schedule_eligible' => false,
                'invalid_schedule_fallback' => false,
            ];

        $isRecurring = $classification['is_recurring'];
        $moneyKindLabel = $classification['money_kind_label'];

        $nominalFormatted = $isMoney
            ? 'Rp' . number_format((float) ($donasi->nominal ?? 0), 0, ',', '.')
            : null;

        $goodsSummary = null;
        if ($isGoods) {
            $qty = $donasi->jumlah_barang !== null ? (string) $donasi->jumlah_barang : '-';
            $unit = filled($donasi->satuan_barang) ? ' ' . trim((string) $donasi->satuan_barang) : '';
            $itemName = filled($donasi->nama_barang) ? trim((string) $donasi->nama_barang) : '-';
            $goodsSummary = trim($qty . $unit . ' ' . $itemName);
        }

        [$statusBadgeClass, $statusLabel] = self::resolveStatusPresentation($donasi);

        $rawReceivedAt = $donasi->getRawOriginal('tanggal_diterima') ?? $donasi->tanggal_diterima;
        $receivedWib = $isGoods ? self::formatWibDateTime($rawReceivedAt) : null;
        $hasContradictoryReceipt = $isGoods
            && $donasi->status === 'menunggu_konfirmasi'
            && $rawReceivedAt !== null
            && trim((string) $rawReceivedAt) !== '';

        $receiptNote = null;
        $receiptNoteTone = 'muted';
        if ($isGoods) {
            if (in_array($donasi->status, ['diterima', 'terverifikasi'], true)) {
                $receiptNote = $receivedWib !== null
                    ? 'Diterima: ' . $receivedWib
                    : 'Tanggal penerimaan tidak tercatat.';
            } elseif ($donasi->status === 'menunggu_konfirmasi') {
                if ($hasContradictoryReceipt) {
                    $receiptNote = 'Data konfirmasi perlu diperiksa.';
                    $receiptNoteTone = 'warning';
                } else {
                    $receiptNote = 'Belum dikonfirmasi diterima oleh penerima.';
                }
            }
        }

        $delivery = $isGoods ? self::buildGoodsDeliveryPresentation($donasi) : null;
        if ($classification['schedule_eligible']) {
            $recurringSchedule = self::buildRecurringSchedulePresentation($donasi, $donor, $scheduleService, $evaluationTime);
        } elseif ($classification['invalid_schedule_fallback']) {
            $recurringSchedule = [
                'state' => 'invalid_recurring_metadata',
                'text' => 'Informasi jadwal belum tersedia.',
                'note' => null,
                'is_confirmed_upcoming' => false,
                'tone' => 'muted',
            ];
        } else {
            $recurringSchedule = null;
        }

        $rawCreatedAt = $donasi->getRawOriginal('created_at') ?? $donasi->created_at;
        [$createdDateWib, $createdTimeWib] = self::formatWibSplit($rawCreatedAt);

        return [
            'id' => $donasi->id,
            'campaign_title' => $campaignTitle,
            'campaign_url' => $campaignUrl,
            'is_money' => $isMoney,
            'is_goods' => $isGoods,
            'jenis_label' => $jenisLabel,
            'is_recurring' => $isRecurring,
            'money_kind_label' => $moneyKindLabel,
            'nominal_formatted' => $nominalFormatted,
            'goods_summary' => $goodsSummary,
            'delivery' => $delivery,
            'recurring_schedule' => $recurringSchedule,
            'status_badge_class' => $statusBadgeClass,
            'status_label' => $statusLabel,
            'receipt_note' => $receiptNote,
            'receipt_note_tone' => $receiptNoteTone,
            'created_date_wib' => $createdDateWib ?? '-',
            'created_time_wib' => $createdTimeWib,
        ];
    }

    /**
     * Align presentation classification with accepted payment_kind semantics:
     * - one_time: jenis='uang', is_recurring=false, absent frequency -> 'Sekali donasi'
     * - recurring_initial: jenis='uang', is_recurring=false, supported frequency -> 'Donasi rutin · ... (pembayaran awal)' + schedule
     * - recurring_cycle: jenis='uang', is_recurring=true, supported frequency -> 'Donasi rutin · ...' + schedule
     *
     * @return array{is_recurring: bool, money_kind_label: ?string, schedule_eligible: bool, invalid_schedule_fallback: bool}
     */
    private static function resolveMoneyRecurringClassification(Donation $donasi): array
    {
        $rawFrequency = $donasi->frequency;
        if ($rawFrequency === null || (is_string($rawFrequency) && trim($rawFrequency) === '')) {
            $frequencyState = 'absent';
            $frequencyLabel = null;
        } elseif (is_string($rawFrequency)) {
            $normalized = strtolower(trim($rawFrequency));
            if (in_array($normalized, self::SUPPORTED_FREQUENCIES, true)) {
                $frequencyState = 'supported';
                $frequencyLabel = $normalized === 'mingguan' ? 'Mingguan' : 'Bulanan';
            } else {
                $frequencyState = 'invalid';
                $frequencyLabel = null;
            }
        } else {
            $frequencyState = 'invalid';
            $frequencyLabel = null;
        }

        $isRecurringFlag = (bool) $donasi->is_recurring;

        if (! $isRecurringFlag && $frequencyState === 'absent') {
            return [
                'is_recurring' => false,
                'money_kind_label' => 'Sekali donasi',
                'schedule_eligible' => false,
                'invalid_schedule_fallback' => false,
            ];
        }

        if (! $isRecurringFlag && $frequencyState === 'supported') {
            return [
                'is_recurring' => true,
                'money_kind_label' => 'Donasi rutin · ' . $frequencyLabel . ' (pembayaran awal)',
                'schedule_eligible' => true,
                'invalid_schedule_fallback' => false,
            ];
        }

        if ($isRecurringFlag && $frequencyState === 'supported') {
            return [
                'is_recurring' => true,
                'money_kind_label' => 'Donasi rutin · ' . $frequencyLabel,
                'schedule_eligible' => true,
                'invalid_schedule_fallback' => false,
            ];
        }

        if ($isRecurringFlag) {
            return [
                'is_recurring' => false,
                'money_kind_label' => 'Donasi rutin (frekuensi tidak valid)',
                'schedule_eligible' => false,
                'invalid_schedule_fallback' => true,
            ];
        }

        return [
            'is_recurring' => false,
            'money_kind_label' => 'Jenis donasi tidak diketahui',
            'schedule_eligible' => false,
            'invalid_schedule_fallback' => false,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function resolveStatusPresentation(Donation $donasi): array
    {
        if ($donasi->jenis === 'uang') {
            return match ($donasi->status) {
                'terverifikasi' => ['text-bg-success', 'Pembayaran terverifikasi'],
                'menunggu_pembayaran' => ['text-bg-warning', 'Menunggu pembayaran'],
                'gagal' => ['text-bg-danger', 'Gagal'],
                default => ['wc-riwayat-badge-neutral', 'Status tidak diketahui'],
            };
        }

        if ($donasi->jenis === 'barang') {
            return match ($donasi->status) {
                'diterima' => ['text-bg-success', 'Diterima secara fisik'],
                'terverifikasi' => ['text-bg-success', 'Diterima (terverifikasi)'],
                'menunggu_konfirmasi' => ['text-bg-warning', 'Menunggu konfirmasi fisik'],
                'gagal' => ['text-bg-danger', 'Gagal'],
                default => ['wc-riwayat-badge-neutral', 'Status tidak diketahui'],
            };
        }

        return ['wc-riwayat-badge-neutral', 'Status tidak diketahui'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildGoodsDeliveryPresentation(Donation $donasi): array
    {
        $shipment = $donasi->Shipment;
        $method = $donasi->metode_pengiriman;

        if ($method === 'diantar_langsung') {
            return [
                'method_label' => 'Metode: Diantar langsung',
                'has_shipment' => false,
                'missing_shipment_note' => null,
                'courier_label' => null,
                'awb_label' => null,
                'quotation_summary' => null,
                'transport_status_label' => null,
                'tracking_updated_label' => null,
            ];
        }

        if ($method === 'dikirim_sendiri') {
            if (! $shipment instanceof Shipment) {
                return [
                    'method_label' => 'Metode: Dikirim sendiri',
                    'has_shipment' => false,
                    'missing_shipment_note' => 'Data pengiriman belum tersedia.',
                    'courier_label' => null,
                    'awb_label' => null,
                    'quotation_summary' => null,
                    'transport_status_label' => null,
                    'tracking_updated_label' => null,
                ];
            }

            $shipmentInfo = self::formatShipmentDetails($shipment);
            $shippingMode = $shipmentInfo['has_quotation_meta'] ? 'dengan estimasi ongkir' : 'manual';

            return array_merge($shipmentInfo, [
                'method_label' => 'Metode: Dikirim sendiri (' . $shippingMode . ')',
                'missing_shipment_note' => null,
            ]);
        }

        if ($shipment instanceof Shipment) {
            $shipmentInfo = self::formatShipmentDetails($shipment);

            return array_merge($shipmentInfo, [
                'method_label' => 'Metode pengiriman tidak tercatat.',
                'missing_shipment_note' => null,
            ]);
        }

        return [
            'method_label' => 'Metode pengiriman tidak tercatat.',
            'has_shipment' => false,
            'missing_shipment_note' => null,
            'courier_label' => null,
            'awb_label' => null,
            'quotation_summary' => null,
            'transport_status_label' => null,
            'tracking_updated_label' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function formatShipmentDetails(Shipment $shipment): array
    {
        $hasQuotationMeta = (is_string($shipment->layanan_kurir) && trim($shipment->layanan_kurir) !== '')
            || $shipment->estimasi_ongkir !== null
            || $shipment->origin_destination_id !== null
            || $shipment->destination_id !== null;

        $parts = [];
        if (filled($shipment->layanan_kurir)) {
            $parts[] = 'Layanan: ' . trim((string) $shipment->layanan_kurir);
        }
        if ($shipment->berat_gram !== null) {
            $parts[] = 'Berat: ' . number_format((int) $shipment->berat_gram, 0, ',', '.') . ' gram';
        }
        if ($hasQuotationMeta && $shipment->estimasi_ongkir !== null) {
            $parts[] = 'Estimasi ongkir: Rp' . number_format((float) $shipment->estimasi_ongkir, 0, ',', '.');
        }

        $transportStatusLabel = match ($shipment->status) {
            'dikirim' => 'Dikirim',
            'dalam_perjalanan' => 'Dalam perjalanan',
            'diterima' => 'Diterima menurut ekspedisi',
            default => 'Status pengiriman belum diketahui',
        };

        $trackedWib = self::formatWibDateTime($shipment->getRawOriginal('last_tracked_at') ?? $shipment->last_tracked_at);

        return [
            'has_shipment' => true,
            'has_quotation_meta' => $hasQuotationMeta,
            'courier_label' => filled($shipment->ekspedisi) ? trim((string) $shipment->ekspedisi) : 'Ekspedisi tidak tercatat',
            'awb_label' => filled($shipment->no_resi) ? trim((string) $shipment->no_resi) : 'Belum tersedia',
            'quotation_summary' => ! empty($parts) ? implode(' · ', $parts) : null,
            'transport_status_label' => 'Status pengiriman: ' . $transportStatusLabel,
            'tracking_updated_label' => $trackedWib !== null
                ? 'Pembaruan tracking terakhir: ' . $trackedWib
                : 'Belum ada pembaruan tracking otomatis.',
        ];
    }

    /**
     * Reuse the accepted E6 schedule serializer + Subscription::isOperationInProgress() safely.
     *
     * @return array<string, mixed>
     */
    private static function buildRecurringSchedulePresentation(
        Donation $donasi,
        User $donor,
        SubscriptionScheduleService $scheduleService,
        ?DateTimeInterface $evaluationTime = null
    ): array {
        $sub = $donasi->Subscription;
        $donasiSubId = is_string($donasi->subscription_id) ? trim($donasi->subscription_id) : '';
        $subRecordId = $sub instanceof Subscription && is_string($sub->subscription_id)
            ? trim($sub->subscription_id)
            : '';

        $isTrustedAssociation = (int) $donasi->user_id === (int) $donor->id
            && $donasiSubId !== ''
            && $sub instanceof Subscription
            && (int) $sub->user_id === (int) $donor->id
            && $donasi->campaign_id !== null
            && (int) $sub->campaign_id === (int) $donasi->campaign_id
            && $subRecordId !== ''
            && hash_equals($donasiSubId, $subRecordId);

        if (! $isTrustedAssociation) {
            return [
                'state' => 'subscription_unavailable',
                'text' => 'Informasi jadwal tidak tersedia.',
                'note' => null,
                'is_confirmed_upcoming' => false,
                'tone' => 'muted',
            ];
        }

        $serialized = $scheduleService->serializeForApi($sub, $evaluationTime);
        $schedule = is_array($serialized['schedule'] ?? null) ? $serialized['schedule'] : [];
        $schedStatus = (string) ($schedule['status'] ?? 'unavailable');
        $localStatus = strtolower(trim((string) $sub->status));
        $mgmtState = $sub->management_state;
        $opInProgress = $sub->isOperationInProgress();

        if ($opInProgress) {
            return [
                'state' => 'operation_in_progress',
                'text' => 'Perubahan donasi rutin sedang diproses.',
                'note' => null,
                'is_confirmed_upcoming' => false,
                'tone' => 'warning',
            ];
        }

        if ($schedStatus === 'cancelled_no_upcoming_charge' || $mgmtState === 'cancelled' || $localStatus === 'cancelled') {
            return [
                'state' => 'cancelled_no_upcoming_charge',
                'text' => 'Donasi rutin dibatalkan. Tidak ada jadwal penagihan berikutnya.',
                'note' => null,
                'is_confirmed_upcoming' => false,
                'tone' => 'muted',
            ];
        }

        if ($schedStatus === 'completed_no_upcoming_charge' || $mgmtState === 'completed') {
            return [
                'state' => 'completed_no_upcoming_charge',
                'text' => 'Donasi rutin selesai. Tidak ada jadwal penagihan berikutnya.',
                'note' => null,
                'is_confirmed_upcoming' => false,
                'tone' => 'muted',
            ];
        }

        if ($schedStatus === 'paused_not_scheduled' || $mgmtState === 'paused') {
            return [
                'state' => 'paused_not_scheduled',
                'text' => 'Donasi rutin sedang dijeda.',
                'note' => null,
                'is_confirmed_upcoming' => false,
                'tone' => 'muted',
            ];
        }

        if ($schedStatus === 'pending_reconciliation' || $mgmtState === 'reconciliation') {
            return [
                'state' => 'pending_reconciliation',
                'text' => 'Jadwal sedang menunggu verifikasi.',
                'note' => null,
                'is_confirmed_upcoming' => false,
                'tone' => 'warning',
            ];
        }

        // Fail closed for unknown management states even if serialized status were otherwise active.
        if ($mgmtState !== null && $mgmtState !== 'active') {
            return [
                'state' => 'unknown_management_state',
                'text' => 'Informasi jadwal belum tersedia.',
                'note' => null,
                'is_confirmed_upcoming' => false,
                'tone' => 'muted',
            ];
        }

        $displayWib = is_string($schedule['display_wib'] ?? null) ? trim($schedule['display_wib']) : '';
        $canDisplayConfirmed = $localStatus === 'active'
            && in_array($mgmtState, [null, 'active'], true)
            && $schedStatus === 'confirmed'
            && ($schedule['is_displayable_upcoming'] ?? false) === true
            && ($schedule['is_past'] ?? true) === false
            && $displayWib !== '';

        if ($canDisplayConfirmed) {
            return [
                'state' => 'confirmed',
                'text' => 'Jadwal terakhir tercatat: ' . $displayWib,
                'note' => 'Jadwal tercatat bukan jaminan keberhasilan penagihan otomatis.',
                'is_confirmed_upcoming' => true,
                'tone' => 'confirmed',
            ];
        }

        $fallbackText = match ($schedStatus) {
            'past_awaiting_refresh' => 'Jadwal menunggu pembaruan.',
            'stale_preserved' => 'Jadwal belum dapat dikonfirmasi.',
            'historical_unverified' => 'Jadwal berikutnya belum terverifikasi.',
            'ambiguous_offset_free' => 'Jadwal belum dapat dipastikan.',
            'awaiting_verification' => 'Jadwal menunggu verifikasi.',
            default => 'Informasi jadwal belum tersedia.',
        };

        return [
            'state' => $schedStatus !== '' ? $schedStatus : 'unavailable',
            'text' => $fallbackText,
            'note' => null,
            'is_confirmed_upcoming' => false,
            'tone' => 'muted',
        ];
    }

    private static function parseUtcToWib(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if ($value instanceof DateTimeInterface) {
                return CarbonImmutable::instance($value)->setTimezone('Asia/Jakarta');
            }

            if (is_string($value) && trim($value) !== '') {
                return CarbonImmutable::parse(trim($value), 'UTC')->setTimezone('Asia/Jakarta');
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private static function formatWibDateTime(mixed $value): ?string
    {
        $dt = self::parseUtcToWib($value);
        if (! $dt instanceof CarbonImmutable) {
            return null;
        }

        $bulan = self::BULAN_INDO[(int) $dt->format('n')] ?? $dt->format('M');

        return $dt->format('d') . ' ' . $bulan . ' ' . $dt->format('Y, H.i') . ' WIB';
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private static function formatWibSplit(mixed $value): array
    {
        $dt = self::parseUtcToWib($value);
        if (! $dt instanceof CarbonImmutable) {
            return [null, null];
        }

        $bulan = self::BULAN_INDO[(int) $dt->format('n')] ?? $dt->format('M');

        return [
            $dt->format('d') . ' ' . $bulan . ' ' . $dt->format('Y'),
            $dt->format('H.i') . ' WIB',
        ];
    }
}
