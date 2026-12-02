<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use InvalidArgumentException;

/**
 * Domain event otoritatif untuk donasi uang yang baru saja terverifikasi dan berkomit di database.
 *
 * Seluruh properti bersifat immutable dan skalar murni tanpa model Eloquent, kredensial provider,
 * token kartu tersimpan, alamat email donatur, maupun payload webhook mentah.
 */
class DonationPaymentVerified
{
    use Dispatchable;

    public const EVENT_TYPE = 'donation.payment_verified';

    public const KIND_ONE_TIME = 'one_time';

    public const KIND_RECURRING_INITIAL = 'recurring_initial';

    public const KIND_RECURRING_CYCLE = 'recurring_cycle';

    /**
     * @var list<string>
     */
    public const SUPPORTED_PAYMENT_KINDS = [
        self::KIND_ONE_TIME,
        self::KIND_RECURRING_INITIAL,
        self::KIND_RECURRING_CYCLE,
    ];

    /**
     * @var list<string>
     */
    public const SUPPORTED_FREQUENCIES = [
        'mingguan',
        'bulanan',
    ];

    public const CURRENCY_IDR = 'IDR';

    public readonly string $eventType;

    public readonly string $eventKey;

    public function __construct(
        public readonly int $donationId,
        public readonly int $donorId,
        public readonly int $campaignId,
        public readonly string $paymentKind,
        public readonly int $amountIdr,
        public readonly string $currency,
        public readonly ?string $frequency,
        public readonly string $verifiedAtUtc
    ) {
        if ($donationId <= 0) {
            throw new InvalidArgumentException('donationId must be a positive integer.');
        }

        if ($donorId <= 0) {
            throw new InvalidArgumentException('donorId must be a positive integer.');
        }

        if ($campaignId <= 0) {
            throw new InvalidArgumentException('campaignId must be a positive integer.');
        }

        if (!in_array($paymentKind, self::SUPPORTED_PAYMENT_KINDS, true)) {
            throw new InvalidArgumentException('Unsupported paymentKind for DonationPaymentVerified.');
        }

        if ($amountIdr <= 0) {
            throw new InvalidArgumentException('amountIdr must be a positive whole-IDR integer.');
        }

        if ($currency !== self::CURRENCY_IDR) {
            throw new InvalidArgumentException('currency must be IDR.');
        }

        if ($paymentKind === self::KIND_ONE_TIME) {
            if ($frequency !== null) {
                throw new InvalidArgumentException('One-time payment verification must have null frequency.');
            }
        } elseif (!in_array($frequency, self::SUPPORTED_FREQUENCIES, true)) {
            throw new InvalidArgumentException('Recurring payment verification requires mingguan or bulanan frequency.');
        }

        if (!self::isValidCanonicalUtcString($verifiedAtUtc)) {
            throw new InvalidArgumentException('verifiedAtUtc must be a valid canonical ISO-8601 Zulu UTC string.');
        }

        $this->eventType = self::EVENT_TYPE;
        $this->eventKey = self::buildEventKey($donationId);
    }

    public static function buildEventKey(int $donationId): string
    {
        if ($donationId <= 0) {
            throw new InvalidArgumentException('donationId must be a positive integer.');
        }

        return 'donation-payment-verified:' . $donationId;
    }

    /**
     * @return array{
     *     event_type: string,
     *     event_key: string,
     *     donation_id: int,
     *     donor_id: int,
     *     campaign_id: int,
     *     payment_kind: string,
     *     amount_idr: int,
     *     currency: string,
     *     frequency: ?string,
     *     verified_at_utc: string
     * }
     */
    public function toPayload(): array
    {
        return [
            'event_type' => $this->eventType,
            'event_key' => $this->eventKey,
            'donation_id' => $this->donationId,
            'donor_id' => $this->donorId,
            'campaign_id' => $this->campaignId,
            'payment_kind' => $this->paymentKind,
            'amount_idr' => $this->amountIdr,
            'currency' => $this->currency,
            'frequency' => $this->frequency,
            'verified_at_utc' => $this->verifiedAtUtc,
        ];
    }

    private static function isValidCanonicalUtcString(string $value): bool
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})Z\z/', $value, $matches) !== 1) {
            return false;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $second = (int) $matches[6];

        return checkdate($month, $day, $year)
            && $hour <= 23
            && $minute <= 59
            && $second <= 59;
    }
}
