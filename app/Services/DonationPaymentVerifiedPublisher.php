<?php

namespace App\Services;

use App\Events\DonationPaymentVerified;
use App\Models\Donation;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Penerbit terpusat untuk event DonationPaymentVerified dengan snapshot skalar,
 * registrasi after-commit pada koneksi transaksi finansial, dan isolasi penuh kegagalan notifikasi.
 */
class DonationPaymentVerifiedPublisher
{
    public const STAGE_PUBLISHER_RESOLUTION = 'publisher_resolution';

    public const STAGE_PAYLOAD_CONSTRUCTION = 'payload_construction';

    public const STAGE_CALLBACK_REGISTRATION = 'callback_registration';

    public const STAGE_AFTER_COMMIT_DISPATCH = 'after_commit_dispatch';

    public function __construct(
        protected MidtransPaymentService $midtransPaymentService
    ) {}

    /**
     * Titik masuk statis aman untuk menyelesaikan dependency publisher dan mendaftarkan
     * publikasi after-commit di dalam batas isolasi khusus notifikasi.
     */
    public static function safelyRegisterAfterCommit(
        Donation $verifiedDonation,
        ?string $explicitPaymentKind = null,
        ?DateTimeInterface $verifiedAt = null,
        ?ConnectionInterface $connection = null
    ): bool {
        try {
            $publisher = app(self::class);
            if (!$publisher instanceof self) {
                throw new RuntimeException('Resolved DonationPaymentVerifiedPublisher instance is invalid.');
            }
        } catch (Throwable $e) {
            self::recordIsolatedFailure(
                self::STAGE_PUBLISHER_RESOLUTION,
                self::extractSafeLocalDonationId($verifiedDonation),
                self::extractSafePaymentKind($explicitPaymentKind),
                $e
            );

            return false;
        }

        try {
            return $publisher->registerAfterCommit(
                $verifiedDonation,
                $explicitPaymentKind,
                $verifiedAt,
                $connection
            );
        } catch (Throwable $e) {
            self::recordIsolatedFailure(
                self::STAGE_CALLBACK_REGISTRATION,
                self::extractSafeLocalDonationId($verifiedDonation),
                self::extractSafePaymentKind($explicitPaymentKind),
                $e
            );

            return false;
        }
    }

    /**
     * Membangun snapshot event immutable dari state Donation uang yang baru saja terverifikasi.
     */
    public function buildEvent(
        Donation $donation,
        ?string $explicitPaymentKind = null,
        ?DateTimeInterface $verifiedAt = null
    ): DonationPaymentVerified {
        if ($donation->jenis !== 'uang') {
            throw new InvalidArgumentException('Only money donations (jenis=uang) are eligible for DonationPaymentVerified.');
        }

        $donationId = $this->parseStrictPositiveInt($donation->id);
        $donorId = $this->parseStrictPositiveInt($donation->user_id);
        $campaignId = $this->parseStrictPositiveInt($donation->campaign_id);

        if ($donationId === null || $donorId === null || $campaignId === null) {
            throw new InvalidArgumentException('Donation identifiers (id, user_id, campaign_id) must be positive integers.');
        }

        $attributes = $donation->getAttributes();
        $rawNominal = array_key_exists('nominal', $attributes) ? $attributes['nominal'] : $donation->nominal;
        $amountIdr = $this->midtransPaymentService->parseStrictWholeIdrInt($rawNominal);
        if ($amountIdr === null) {
            throw new InvalidArgumentException('Donation nominal must be a valid positive whole-IDR amount.');
        }

        [$paymentKind, $frequency] = $this->resolvePaymentKindAndFrequency($donation, $explicitPaymentKind);

        $verifiedUtc = ($verifiedAt !== null
            ? CarbonImmutable::createFromInterface($verifiedAt)->utc()
            : CarbonImmutable::now('UTC'))
            ->toIso8601ZuluString();

        return new DonationPaymentVerified(
            donationId: $donationId,
            donorId: $donorId,
            campaignId: $campaignId,
            paymentKind: $paymentKind,
            amountIdr: $amountIdr,
            currency: DonationPaymentVerified::CURRENCY_IDR,
            frequency: $frequency,
            verifiedAtUtc: $verifiedUtc
        );
    }

    /**
     * Mendaftarkan publikasi event setelah transaksi finansial pada koneksi terkait benar-benar commit.
     * Kegagalan penyusunan payload, registrasi callback, dispatch event, atau logging diisolasi sepenuhnya
     * agar tidak pernah membatalkan atau membalikkan respons transaksi pembayaran yang sudah sah.
     */
    public function registerAfterCommit(
        Donation $verifiedDonation,
        ?string $explicitPaymentKind = null,
        ?DateTimeInterface $verifiedAt = null,
        ?ConnectionInterface $connection = null
    ): bool {
        try {
            $event = $this->buildEvent($verifiedDonation, $explicitPaymentKind, $verifiedAt);
        } catch (Throwable $e) {
            $this->logIsolatedFailure(
                self::STAGE_PAYLOAD_CONSTRUCTION,
                self::extractSafeLocalDonationId($verifiedDonation),
                self::extractSafePaymentKind($explicitPaymentKind),
                $e
            );

            return false;
        }

        try {
            $dbConnection = $connection ?? $verifiedDonation->getConnection() ?? DB::connection();
            $this->registerConnectionAfterCommit($dbConnection, function () use ($event): void {
                $this->dispatchCapturedEvent($event);
            });
        } catch (Throwable $e) {
            $this->logIsolatedFailure(
                self::STAGE_CALLBACK_REGISTRATION,
                $event->donationId,
                $event->paymentKind,
                $e
            );

            return false;
        }

        return true;
    }

    protected function registerConnectionAfterCommit(ConnectionInterface $connection, callable $callback): void
    {
        if (!method_exists($connection, 'afterCommit')) {
            throw new RuntimeException('Database connection does not support afterCommit callbacks.');
        }

        $connection->afterCommit($callback);
    }

    protected function dispatchCapturedEvent(DonationPaymentVerified $event): void
    {
        try {
            Event::dispatch($event);
        } catch (Throwable $e) {
            $this->logIsolatedFailure(
                self::STAGE_AFTER_COMMIT_DISPATCH,
                $event->donationId,
                $event->paymentKind,
                $e
            );
        }
    }

    protected function logIsolatedFailure(
        string $stage,
        ?int $localDonationId,
        ?string $paymentKind,
        Throwable $exception
    ): void {
        self::recordIsolatedFailure($stage, $localDonationId, $paymentKind, $exception);
    }

    /**
     * Mencatat kegagalan terisolasi secara sanitasi tanpa bergantung pada resolusi instance publisher.
     */
    protected static function recordIsolatedFailure(
        string $stage,
        ?int $localDonationId,
        ?string $paymentKind,
        Throwable $exception
    ): void {
        try {
            Log::warning('DonationPaymentVerified publication isolated after failure', [
                'event_type' => DonationPaymentVerified::EVENT_TYPE,
                'local_donation_id' => $localDonationId,
                'payment_kind' => $paymentKind,
                'failure_stage' => $stage,
                'error_class' => get_class($exception),
            ]);
        } catch (Throwable) {
            // Kegagalan sink log tidak boleh pernah memengaruhi transaksi atau respons finansial yang berhasil.
        }
    }

    protected static function extractSafeLocalDonationId(Donation $donation): ?int
    {
        try {
            return self::parseStrictPositiveIntValue($donation->id);
        } catch (Throwable) {
            return null;
        }
    }

    protected static function extractSafePaymentKind(?string $explicitPaymentKind): ?string
    {
        if (is_string($explicitPaymentKind) && in_array($explicitPaymentKind, DonationPaymentVerified::SUPPORTED_PAYMENT_KINDS, true)) {
            return $explicitPaymentKind;
        }

        return null;
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function resolvePaymentKindAndFrequency(Donation $donation, ?string $explicitPaymentKind): array
    {
        $rawFrequency = $donation->frequency;
        if ($rawFrequency === null || (is_string($rawFrequency) && trim($rawFrequency) === '')) {
            $normalizedFrequency = null;
        } elseif (is_string($rawFrequency)) {
            $candidate = strtolower(trim($rawFrequency));
            if (!in_array($candidate, DonationPaymentVerified::SUPPORTED_FREQUENCIES, true)) {
                throw new InvalidArgumentException('Unsupported donation frequency for payment notification.');
            }
            $normalizedFrequency = $candidate;
        } else {
            throw new InvalidArgumentException('Invalid donation frequency type.');
        }

        $isRecurring = (bool) $donation->is_recurring;

        if ($explicitPaymentKind !== null) {
            if (!in_array($explicitPaymentKind, DonationPaymentVerified::SUPPORTED_PAYMENT_KINDS, true)) {
                throw new InvalidArgumentException('Unsupported explicit payment kind.');
            }

            if ($explicitPaymentKind === DonationPaymentVerified::KIND_ONE_TIME) {
                if ($isRecurring || $normalizedFrequency !== null) {
                    throw new InvalidArgumentException('Explicit one_time classification conflicts with recurring donation fields.');
                }

                return [DonationPaymentVerified::KIND_ONE_TIME, null];
            }

            if ($normalizedFrequency === null) {
                throw new InvalidArgumentException('Recurring payment kind requires mingguan or bulanan frequency.');
            }

            return [$explicitPaymentKind, $normalizedFrequency];
        }

        if (!$isRecurring && $normalizedFrequency === null) {
            $hasSubscriptionId = is_string($donation->subscription_id) && trim($donation->subscription_id) !== '';
            $hasInitialPrefix = is_string($donation->order_id) && str_starts_with($donation->order_id, 'INIT-SUB-');
            if ($hasSubscriptionId || $hasInitialPrefix) {
                throw new InvalidArgumentException('Ambiguous donation record carries recurring indicators without frequency.');
            }

            return [DonationPaymentVerified::KIND_ONE_TIME, null];
        }

        if (!$isRecurring && $normalizedFrequency !== null) {
            return [DonationPaymentVerified::KIND_RECURRING_INITIAL, $normalizedFrequency];
        }

        if ($isRecurring && $normalizedFrequency !== null) {
            return [DonationPaymentVerified::KIND_RECURRING_CYCLE, $normalizedFrequency];
        }

        throw new InvalidArgumentException('Recurring donation record is missing required frequency.');
    }

    private function parseStrictPositiveInt(mixed $value): ?int
    {
        return self::parseStrictPositiveIntValue($value);
    }

    private static function parseStrictPositiveIntValue(mixed $value): ?int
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
}
