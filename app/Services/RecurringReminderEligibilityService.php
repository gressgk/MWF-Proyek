<?php

namespace App\Services;

use App\Models\Subscription;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;
use Throwable;

/**
 * Layanan eligibilitas domain jadwal (Layer 1) untuk reminder H-1 berbasis tanggal kalender WIB.
 *
 * Layanan ini bersifat strictly read-only: tidak pernah menulis ke database, tidak mengakuisisi/melepas
 * operation guard, tidak memanggil API provider, tidak mengirim email, dan tidak melakukan penagihan.
 *
 * Hasil `eligible = true` hanya menyatakan bahwa jadwal penagihan berikutnya di domain pembayaran valid,
 * terkonfirmasi provider, eksplisit fresh, konsisten dengan kolom fisik UTC, dan berada di masa depan.
 * Kebijakan penerima/preferensi notifikasi (Layer 2) dan idempotensi pengiriman (Layer 3) tetap dimiliki
 * atau dikoordinasikan di luar layanan ini.
 */
class RecurringReminderEligibilityService
{
    public const DISPLAY_TIMEZONE = SubscriptionScheduleService::DISPLAY_TIMEZONE;

    public const REMINDER_TYPE_H1_WIB = 'h_minus_1_wib';

    public const SUPPORTED_FREQUENCIES = ['mingguan', 'bulanan'];

    public const DEFAULT_CHUNK_SIZE = 200;

    public const OPERATION_GUARD_LEASE_MINUTES = 5;

    private const PERSISTENCE_SAFE_MYSQL_TIMESTAMP_MIN_EPOCH = 86400;

    private const MYSQL_TIMESTAMP_MAX_EPOCH = 2147483647;

    public const REASON_CONFIRMED_FUTURE_SCHEDULE = 'confirmed_future_schedule';

    public const REASON_SUBSCRIPTION_NOT_FOUND = 'subscription_not_found';

    public const REASON_SUBSCRIPTION_COMPLETED = 'subscription_completed';

    public const REASON_SUBSCRIPTION_CANCELLED = 'subscription_cancelled';

    public const REASON_SUBSCRIPTION_PAUSED = 'subscription_paused';

    public const REASON_SUBSCRIPTION_RECONCILIATION = 'subscription_reconciliation';

    public const REASON_UNSUPPORTED_MANAGEMENT_STATE = 'unsupported_management_state';

    public const REASON_SUBSCRIPTION_INACTIVE = 'subscription_inactive';

    public const REASON_OPERATION_GUARD_ACTIVE = 'operation_guard_active';

    public const REASON_OPERATION_GUARD_UNRESOLVED = 'operation_guard_unresolved';

    public const REASON_INVALID_SUBSCRIPTION_RECORD = 'invalid_subscription_record';

    public const REASON_SCHEDULE_METADATA_MISSING = 'schedule_metadata_missing';

    public const REASON_SCHEDULE_PROVENANCE_UNVERIFIED = 'schedule_provenance_unverified';

    public const REASON_SCHEDULE_FRESHNESS_MISSING = 'schedule_freshness_missing';

    public const REASON_SCHEDULE_NOT_FRESH = 'schedule_not_fresh';

    public const REASON_CANONICAL_TIMESTAMP_INVALID = 'canonical_timestamp_invalid';

    public const REASON_PHYSICAL_TIMESTAMP_MISSING = 'physical_timestamp_missing';

    public const REASON_CANONICAL_TIMESTAMP_MISMATCH = 'canonical_timestamp_mismatch';

    public const REASON_SCHEDULE_NOT_FUTURE = 'schedule_not_future';

    public const REASON_SCHEDULE_NOT_DISPLAYABLE = 'schedule_not_displayable';

    public const REASON_EXPECTED_TARGET_INVALID = 'expected_target_invalid';

    public const REASON_TARGET_SCHEDULE_CHANGED = 'target_schedule_changed';

    public const REASON_OUTSIDE_H1_WINDOW = 'outside_h1_window';

    /**
     * Daftar kolom non-sensitif yang aman dipilih untuk seleksi dan revalidasi read-only (tanpa token).
     *
     * @var list<string>
     */
    private const READ_ONLY_COLUMNS = [
        'id',
        'user_id',
        'campaign_id',
        'nominal',
        'frequency',
        'status',
        'management_state',
        'operation_guard_at',
        'operation_guard_owner',
        'next_execution_at',
        'metadata',
        'deleted_at',
    ];

    public function __construct(
        protected SubscriptionScheduleService $scheduleService,
        protected MidtransPaymentService $midtransPaymentService
    ) {}

    /**
     * Mengevaluasi eligibilitas jadwal domain pembayaran untuk satu subscription pada instants evaluasi tertentu.
     *
     * Presedensi deterministik penolakan:
     * 1. Lifecycle terminal/manajemen (completed, cancelled, paused, reconciliation, unsupported_management_state)
     * 2. Status lokal non-aktif / soft-deleted (subscription_inactive)
     * 3. Konflik atau residu operation guard (operation_guard_active / operation_guard_unresolved)
     * 4. Invarian record lokal (ID, user_id, campaign_id, frequency, nominal whole-IDR)
     * 5. Keberadaan metadata.schedule & provenance provider_confirmed
     * 6. Freshness eksplisit === 'fresh' (tidak mengandalkan default serializer)
     * 7. Validitas timestamp kanonik UTC (tanpa fallback GMT+7)
     * 8. Keberadaan & konsistensi kolom fisik next_execution_at UTC
     * 9. Eksekusi strictly future (> evaluation_time_utc)
     * 10. Konsistensi penuh dengan serializer jadwal tepercaya
     *
     * @return array{
     *     eligible: bool,
     *     reason: string,
     *     local_subscription_id: ?int,
     *     target_execution_utc: ?string,
     *     target_execution_wib: ?string,
     *     target_date_wib: ?string,
     *     display_wib: ?string,
     *     schedule_status: string,
     *     evaluation_time_utc: string
     * }
     */
    public function evaluate(Subscription $subscription, DateTimeInterface $evaluationTime): array
    {
        $evaluationUtc = CarbonImmutable::createFromInterface($evaluationTime)->utc();
        $localSubscriptionId = $this->parseStrictPositiveInt($subscription->id);
        $scheduleStatus = $this->resolveScheduleStatusSafely($subscription, $evaluationUtc);

        $mgmtState = $subscription->management_state;
        $localStatus = is_string($subscription->status)
            ? strtolower(trim($subscription->status))
            : '';

        if ($mgmtState === 'completed') {
            return $this->ineligibleResult(self::REASON_SUBSCRIPTION_COMPLETED, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if ($mgmtState === 'cancelled' || $localStatus === 'cancelled') {
            return $this->ineligibleResult(self::REASON_SUBSCRIPTION_CANCELLED, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if ($mgmtState === 'paused') {
            return $this->ineligibleResult(self::REASON_SUBSCRIPTION_PAUSED, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if ($mgmtState === 'reconciliation') {
            return $this->ineligibleResult(self::REASON_SUBSCRIPTION_RECONCILIATION, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if ($mgmtState !== null && $mgmtState !== 'active') {
            return $this->ineligibleResult(self::REASON_UNSUPPORTED_MANAGEMENT_STATE, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if ($subscription->deleted_at !== null || $localStatus !== 'active') {
            return $this->ineligibleResult(self::REASON_SUBSCRIPTION_INACTIVE, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        $guardInspection = $this->inspectOperationGuard($subscription, $evaluationUtc);
        if ($guardInspection['blocked']) {
            return $this->ineligibleResult($guardInspection['reason'], $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if (!$this->hasValidRecordInvariants($subscription, $localSubscriptionId)) {
            return $this->ineligibleResult(self::REASON_INVALID_SUBSCRIPTION_RECORD, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        $metadata = $subscription->metadata;
        if (
            !is_array($metadata)
            || !array_key_exists('schedule', $metadata)
            || !is_array($metadata['schedule'])
            || $metadata['schedule'] === []
        ) {
            return $this->ineligibleResult(self::REASON_SCHEDULE_METADATA_MISSING, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        $scheduleMeta = $metadata['schedule'];
        if (($scheduleMeta['next_execution_source'] ?? null) !== 'provider_confirmed') {
            return $this->ineligibleResult(self::REASON_SCHEDULE_PROVENANCE_UNVERIFIED, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if (
            !array_key_exists('freshness', $scheduleMeta)
            || $scheduleMeta['freshness'] === null
            || (is_string($scheduleMeta['freshness']) && trim($scheduleMeta['freshness']) === '')
        ) {
            return $this->ineligibleResult(self::REASON_SCHEDULE_FRESHNESS_MISSING, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if ($scheduleMeta['freshness'] !== 'fresh') {
            return $this->ineligibleResult(self::REASON_SCHEDULE_NOT_FRESH, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        $canonicalUtc = $this->parseCanonicalUtcTimestamp($scheduleMeta['next_execution_utc'] ?? null);
        if ($canonicalUtc === null) {
            return $this->ineligibleResult(self::REASON_CANONICAL_TIMESTAMP_INVALID, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        $physicalTimestamp = $this->resolvePhysicalNextExecutionUtc($subscription);
        if ($physicalTimestamp['missing']) {
            return $this->ineligibleResult(self::REASON_PHYSICAL_TIMESTAMP_MISSING, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if ($physicalTimestamp['utc'] === null || $physicalTimestamp['utc']->getTimestamp() !== $canonicalUtc->getTimestamp()) {
            return $this->ineligibleResult(self::REASON_CANONICAL_TIMESTAMP_MISMATCH, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        if (!$canonicalUtc->gt($evaluationUtc)) {
            return $this->ineligibleResult(self::REASON_SCHEDULE_NOT_FUTURE, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        $serialized = $this->scheduleService->serializeForApi($subscription, $evaluationUtc);
        $serializedSchedule = is_array($serialized['schedule'] ?? null) ? $serialized['schedule'] : [];
        $canonicalIsoUtc = $canonicalUtc->toIso8601ZuluString();

        $serializerConsistent = ($serializedSchedule['status'] ?? null) === 'confirmed'
            && ($serializedSchedule['is_displayable_upcoming'] ?? false) === true
            && ($serializedSchedule['freshness'] ?? null) === 'fresh'
            && ($serializedSchedule['is_past'] ?? true) === false
            && ($serializedSchedule['next_execution_at_utc'] ?? null) === $canonicalIsoUtc;

        if (!$serializerConsistent) {
            return $this->ineligibleResult(self::REASON_SCHEDULE_NOT_DISPLAYABLE, $localSubscriptionId, $scheduleStatus, $evaluationUtc);
        }

        $targetWib = $canonicalUtc->setTimezone(self::DISPLAY_TIMEZONE);
        $displayWib = is_string($serializedSchedule['display_wib'] ?? null)
            ? $serializedSchedule['display_wib']
            : $this->scheduleService->formatWibDisplay(Carbon::createFromInterface($canonicalUtc));

        return [
            'eligible' => true,
            'reason' => self::REASON_CONFIRMED_FUTURE_SCHEDULE,
            'local_subscription_id' => $localSubscriptionId,
            'target_execution_utc' => $canonicalIsoUtc,
            'target_execution_wib' => $targetWib->toIso8601String(),
            'target_date_wib' => $targetWib->format('Y-m-d'),
            'display_wib' => $displayWib,
            'schedule_status' => 'confirmed',
            'evaluation_time_utc' => $evaluationUtc->toIso8601ZuluString(),
        ];
    }

    /**
     * Menghitung jendela kalender H-1 WIB (tanggal kalender WIB hari berikutnya) dalam batas half-open UTC [start_utc, end_utc_exclusive).
     *
     * @return array{
     *     evaluation_time_utc: string,
     *     evaluation_date_wib: string,
     *     target_date_wib: string,
     *     start_utc: string,
     *     end_utc_exclusive: string,
     *     start_wib: string,
     *     end_wib_exclusive: string,
     *     timezone: string
     * }
     */
    public function h1Window(DateTimeInterface $evaluationTime): array
    {
        $evaluationUtc = CarbonImmutable::createFromInterface($evaluationTime)->utc();
        $evaluationWib = $evaluationUtc->setTimezone(self::DISPLAY_TIMEZONE);
        $targetStartWib = $evaluationWib->startOfDay()->addDay();
        $targetEndWibExclusive = $targetStartWib->addDay();
        $startUtc = $targetStartWib->utc();
        $endUtcExclusive = $targetEndWibExclusive->utc();

        return [
            'evaluation_time_utc' => $evaluationUtc->toIso8601ZuluString(),
            'evaluation_date_wib' => $evaluationWib->format('Y-m-d'),
            'target_date_wib' => $targetStartWib->format('Y-m-d'),
            'start_utc' => $startUtc->toIso8601ZuluString(),
            'end_utc_exclusive' => $endUtcExclusive->toIso8601ZuluString(),
            'start_wib' => $targetStartWib->toIso8601String(),
            'end_wib_exclusive' => $targetEndWibExclusive->toIso8601String(),
            'timezone' => self::DISPLAY_TIMEZONE,
        ];
    }

    /**
     * Memeriksa apakah suatu instan target berada dalam jendela half-open H-1 WIB [start_utc, end_utc_exclusive).
     */
    public function isWithinH1Window(DateTimeInterface $targetTime, DateTimeInterface $evaluationTime): bool
    {
        $window = $this->h1Window($evaluationTime);
        $targetUtc = CarbonImmutable::createFromInterface($targetTime)->utc();
        $startUtc = CarbonImmutable::parse($window['start_utc'], 'UTC');
        $endUtcExclusive = CarbonImmutable::parse($window['end_utc_exclusive'], 'UTC');

        return $targetUtc->gte($startUtc) && $targetUtc->lt($endUtcExclusive);
    }

    /**
     * Membangun identitas logis reminder H-1 WIB yang stabil untuk keperluan deduplikasi di masa mendatang.
     */
    public function buildReminderIdentity(int $localSubscriptionId, string $targetExecutionUtc): string
    {
        if ($localSubscriptionId <= 0) {
            throw new InvalidArgumentException('localSubscriptionId must be a positive integer.');
        }

        $parsed = $this->parseCanonicalUtcTimestamp($targetExecutionUtc);
        if ($parsed === null) {
            throw new InvalidArgumentException('targetExecutionUtc must be a valid canonical UTC timestamp.');
        }

        return sprintf(
            'subscription-reminder:%d:%s:%s',
            $localSubscriptionId,
            $parsed->toIso8601ZuluString(),
            self::REMINDER_TYPE_H1_WIB
        );
    }

    /**
     * Memilih kandidat reminder H-1 WIB secara read-only, terurut deterministik, dan bounded dengan lazyById().
     *
     * Catatan: Hasil metode ini baru merupakan kandidat domain jadwal (Layer 1), bukan penerima yang sudah
     * disetujui untuk pengiriman email. Konsumen tetap wajib menerapkan preferensi notifikasi dan kebijakan
     * penerima (Layer 2) serta deduplikasi pengiriman (Layer 3).
     *
     * @return LazyCollection<int, array{
     *     local_subscription_id: int,
     *     donor_id: int,
     *     campaign_id: int,
     *     amount_idr: int,
     *     frequency: string,
     *     target_execution_utc: string,
     *     target_execution_wib: string,
     *     target_date_wib: string,
     *     display_wib: string,
     *     schedule_status: string,
     *     reminder_type: string,
     *     reminder_identity: string,
     *     evaluation_time_utc: string
     * }>
     */
    public function candidatesForH1(DateTimeInterface $evaluationTime, int $chunkSize = self::DEFAULT_CHUNK_SIZE): LazyCollection
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('chunkSize must be at least 1.');
        }

        $evaluationUtc = CarbonImmutable::createFromInterface($evaluationTime)->utc();
        $window = $this->h1Window($evaluationUtc);
        $startUtc = CarbonImmutable::parse($window['start_utc'], 'UTC');
        $endUtcExclusive = CarbonImmutable::parse($window['end_utc_exclusive'], 'UTC');

        return LazyCollection::make(function () use ($chunkSize, $evaluationUtc, $startUtc, $endUtcExclusive): \Generator {
            $query = Subscription::query()
                ->select(self::READ_ONLY_COLUMNS)
                ->where('status', 'active')
                ->where(function ($q): void {
                    $q->whereNull('management_state')
                        ->orWhere('management_state', 'active');
                })
                ->whereNull('operation_guard_owner')
                ->whereNull('operation_guard_at')
                ->whereNotNull('next_execution_at')
                ->where('next_execution_at', '>=', $startUtc->format('Y-m-d H:i:s'))
                ->where('next_execution_at', '<', $endUtcExclusive->format('Y-m-d H:i:s'));

            foreach ($query->lazyById($chunkSize, 'id') as $subscription) {
                $evaluation = $this->evaluate($subscription, $evaluationUtc);
                if (!$evaluation['eligible']) {
                    continue;
                }

                $targetUtc = CarbonImmutable::parse((string) $evaluation['target_execution_utc'], 'UTC');
                if (!$targetUtc->gte($startUtc) || !$targetUtc->lt($endUtcExclusive)) {
                    continue;
                }

                $amountIdr = $this->midtransPaymentService->parseStrictWholeIdrInt($subscription->nominal);
                $frequency = strtolower(trim((string) $subscription->frequency));
                $localId = (int) $evaluation['local_subscription_id'];
                $targetIsoUtc = (string) $evaluation['target_execution_utc'];

                if ($amountIdr === null) {
                    continue;
                }

                yield [
                    'local_subscription_id' => $localId,
                    'donor_id' => (int) $subscription->user_id,
                    'campaign_id' => (int) $subscription->campaign_id,
                    'amount_idr' => $amountIdr,
                    'frequency' => $frequency,
                    'target_execution_utc' => $targetIsoUtc,
                    'target_execution_wib' => (string) $evaluation['target_execution_wib'],
                    'target_date_wib' => (string) $evaluation['target_date_wib'],
                    'display_wib' => (string) $evaluation['display_wib'],
                    'schedule_status' => (string) $evaluation['schedule_status'],
                    'reminder_type' => self::REMINDER_TYPE_H1_WIB,
                    'reminder_identity' => $this->buildReminderIdentity($localId, $targetIsoUtc),
                    'evaluation_time_utc' => (string) $evaluation['evaluation_time_utc'],
                ];
            }
        });
    }

    /**
     * Memvalidasi ulang secara read-only apakah target jadwal reminder yang dipilih sebelumnya masih sah,
     * tidak bergeser ke instants lain, dan masih berada dalam jendela kalender H-1 WIB pada evaluationTime terbaru.
     *
     * @return array{
     *     eligible: bool,
     *     reason: string,
     *     local_subscription_id: ?int,
     *     target_execution_utc: ?string,
     *     target_execution_wib: ?string,
     *     target_date_wib: ?string,
     *     display_wib: ?string,
     *     schedule_status: string,
     *     evaluation_time_utc: string
     * }
     */
    public function revalidateTarget(
        int $localSubscriptionId,
        string $expectedTargetExecutionUtc,
        DateTimeInterface $evaluationTime
    ): array {
        $evaluationUtc = CarbonImmutable::createFromInterface($evaluationTime)->utc();
        $safeId = $localSubscriptionId > 0 ? $localSubscriptionId : null;

        $expectedTargetUtc = $this->parseCanonicalUtcTimestamp($expectedTargetExecutionUtc);
        if ($expectedTargetUtc === null) {
            return $this->ineligibleResult(self::REASON_EXPECTED_TARGET_INVALID, $safeId, 'unavailable', $evaluationUtc);
        }

        if ($safeId === null) {
            return $this->ineligibleResult(self::REASON_SUBSCRIPTION_NOT_FOUND, null, 'unavailable', $evaluationUtc);
        }

        $subscription = Subscription::query()
            ->select(self::READ_ONLY_COLUMNS)
            ->whereKey($safeId)
            ->first();

        if ($subscription === null) {
            return $this->ineligibleResult(self::REASON_SUBSCRIPTION_NOT_FOUND, $safeId, 'unavailable', $evaluationUtc);
        }

        $evaluation = $this->evaluate($subscription, $evaluationUtc);
        if (!$evaluation['eligible']) {
            return $evaluation;
        }

        $currentTargetUtc = CarbonImmutable::parse((string) $evaluation['target_execution_utc'], 'UTC');
        if ($currentTargetUtc->getTimestamp() !== $expectedTargetUtc->getTimestamp()) {
            return $this->ineligibleResult(
                self::REASON_TARGET_SCHEDULE_CHANGED,
                $evaluation['local_subscription_id'],
                $evaluation['schedule_status'],
                $evaluationUtc
            );
        }

        if (!$this->isWithinH1Window($currentTargetUtc, $evaluationUtc)) {
            return $this->ineligibleResult(
                self::REASON_OUTSIDE_H1_WINDOW,
                $evaluation['local_subscription_id'],
                $evaluation['schedule_status'],
                $evaluationUtc
            );
        }

        return $evaluation;
    }

    /**
     * Memeriksa operation guard secara strictly read-only tanpa mengubah atau membersihkan lease yang kedaluwarsa.
     *
     * @return array{blocked: bool, reason: string}
     */
    private function inspectOperationGuard(Subscription $subscription, CarbonImmutable $evaluationUtc): array
    {
        $attributes = $subscription->getAttributes();
        $rawOwner = array_key_exists('operation_guard_owner', $attributes)
            ? $attributes['operation_guard_owner']
            : $subscription->operation_guard_owner;
        $rawGuardAt = array_key_exists('operation_guard_at', $attributes)
            ? $attributes['operation_guard_at']
            : $subscription->operation_guard_at;

        if ($rawOwner === null && $rawGuardAt === null) {
            return ['blocked' => false, 'reason' => ''];
        }

        if (!is_string($rawOwner) || trim($rawOwner) === '' || $rawGuardAt === null) {
            return ['blocked' => true, 'reason' => self::REASON_OPERATION_GUARD_UNRESOLVED];
        }

        $guardAtUtc = $this->parseGuardTimestampSafely($subscription, $rawGuardAt);
        if ($guardAtUtc === null) {
            return ['blocked' => true, 'reason' => self::REASON_OPERATION_GUARD_UNRESOLVED];
        }

        if ($guardAtUtc->gt($evaluationUtc->subMinutes(self::OPERATION_GUARD_LEASE_MINUTES))) {
            return ['blocked' => true, 'reason' => self::REASON_OPERATION_GUARD_ACTIVE];
        }

        // Lease telah melewati batas 5 menit terhadap evaluationTime, namun owner belum dibersihkan.
        return ['blocked' => true, 'reason' => self::REASON_OPERATION_GUARD_UNRESOLVED];
    }

    private function parseGuardTimestampSafely(Subscription $subscription, mixed $rawGuardAt): ?CarbonImmutable
    {
        try {
            if ($rawGuardAt instanceof DateTimeInterface) {
                return CarbonImmutable::createFromInterface($rawGuardAt)->utc();
            }

            if (is_string($rawGuardAt) && trim($rawGuardAt) !== '') {
                $castValue = $subscription->operation_guard_at;
                if ($castValue instanceof DateTimeInterface) {
                    return CarbonImmutable::createFromInterface($castValue)->utc();
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function hasValidRecordInvariants(Subscription $subscription, ?int $localSubscriptionId): bool
    {
        if ($localSubscriptionId === null) {
            return false;
        }

        if ($this->parseStrictPositiveInt($subscription->user_id) === null) {
            return false;
        }

        if ($this->parseStrictPositiveInt($subscription->campaign_id) === null) {
            return false;
        }

        if (!is_string($subscription->frequency)) {
            return false;
        }

        $frequency = strtolower(trim($subscription->frequency));
        if (!in_array($frequency, self::SUPPORTED_FREQUENCIES, true)) {
            return false;
        }

        $attributes = $subscription->getAttributes();
        $rawNominal = array_key_exists('nominal', $attributes)
            ? $attributes['nominal']
            : $subscription->nominal;

        return $this->midtransPaymentService->parseStrictWholeIdrInt($rawNominal) !== null;
    }

    /**
     * Memvalidasi string timestamp UTC kanonik secara ketat tanpa fallback GMT+7 Midtrans.
     */
    private function parseCanonicalUtcTimestamp(mixed $raw): ?CarbonImmutable
    {
        if (!is_string($raw) || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            return null;
        }

        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.0{1,6})?(?:Z|\+00:00)\z/', $raw) !== 1) {
            return null;
        }

        $parsed = $this->scheduleService->parseProviderTimestamp($raw);
        if (($parsed['valid'] ?? false) !== true || !($parsed['utc'] instanceof DateTimeInterface)) {
            return null;
        }

        $utc = CarbonImmutable::createFromInterface($parsed['utc'])->utc();
        $epoch = $utc->getTimestamp();
        if ($epoch < self::PERSISTENCE_SAFE_MYSQL_TIMESTAMP_MIN_EPOCH || $epoch > self::MYSQL_TIMESTAMP_MAX_EPOCH) {
            return null;
        }

        return $utc;
    }

    /**
     * @return array{missing: bool, utc: ?CarbonImmutable}
     */
    private function resolvePhysicalNextExecutionUtc(Subscription $subscription): array
    {
        $attributes = $subscription->getAttributes();
        if (array_key_exists('next_execution_at', $attributes) && $attributes['next_execution_at'] === null) {
            return ['missing' => true, 'utc' => null];
        }

        try {
            $physical = $subscription->next_execution_at;
        } catch (Throwable) {
            return ['missing' => false, 'utc' => null];
        }

        if ($physical === null) {
            return ['missing' => true, 'utc' => null];
        }

        return [
            'missing' => false,
            'utc' => CarbonImmutable::createFromInterface($physical)->utc(),
        ];
    }

    private function resolveScheduleStatusSafely(Subscription $subscription, CarbonImmutable $evaluationUtc): string
    {
        try {
            $serialized = $this->scheduleService->serializeForApi($subscription, $evaluationUtc);
            $status = $serialized['schedule']['status'] ?? null;

            return is_string($status) && $status !== '' ? $status : 'unavailable';
        } catch (Throwable) {
            return 'unavailable';
        }
    }

    private function parseStrictPositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/\A[1-9][0-9]*\z/', $value) === 1) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT);

            return is_int($parsed) && $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    /**
     * @return array{
     *     eligible: false,
     *     reason: string,
     *     local_subscription_id: ?int,
     *     target_execution_utc: null,
     *     target_execution_wib: null,
     *     target_date_wib: null,
     *     display_wib: null,
     *     schedule_status: string,
     *     evaluation_time_utc: string
     * }
     */
    private function ineligibleResult(
        string $reason,
        ?int $localSubscriptionId,
        string $scheduleStatus,
        CarbonImmutable $evaluationUtc
    ): array {
        return [
            'eligible' => false,
            'reason' => $reason,
            'local_subscription_id' => $localSubscriptionId,
            'target_execution_utc' => null,
            'target_execution_wib' => null,
            'target_date_wib' => null,
            'display_wib' => null,
            'schedule_status' => $scheduleStatus,
            'evaluation_time_utc' => $evaluationUtc->toIso8601ZuluString(),
        ];
    }
}
