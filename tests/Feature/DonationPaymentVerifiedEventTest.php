<?php

use App\Events\DonationPaymentVerified;
use App\Jobs\SendWeCareNotification;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\ItemCategory;
use App\Models\Subscription;
use App\Models\User;
use App\Services\CampaignProgressService;
use App\Services\DonationPaymentVerifiedPublisher;
use App\Services\MidtransPaymentService;
use App\Services\RecurringReminderEligibilityService;
use App\Services\RetiredSandboxCheckoutGuard;
use App\Services\SubscriptionManagementService;
use App\Services\SubscriptionScheduleService;
use Carbon\CarbonImmutable;
use Database\Factories\DonationFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    $configuredDb = config('database.connections.mysql.database');
    $effectiveDb = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
    if ($configuredDb !== 'wecare_testing' || $effectiveDb !== 'wecare_testing') {
        throw new \RuntimeException(
            "SAFETY VIOLATION: Tests must run exclusively on wecare_testing, got {$configuredDb} / {$effectiveDb}."
        );
    }

    $tzRow = DB::selectOne('SELECT @@session.time_zone AS stz');
    if (($tzRow->stz ?? null) !== '+00:00') {
        throw new \RuntimeException('SAFETY VIOLATION: MySQL session time_zone must be +00:00.');
    }

    Config::set('services.midtrans.server_key', 'TEST_ONLY_SERVER_KEY_E6C');
    Config::set('services.midtrans.client_key', 'TEST_ONLY_CLIENT_KEY_E6C');
    Config::set('services.midtrans.signature_secret_key', 'TEST_ONLY_SIG_KEY_E6C');
    Config::set('services.midtrans.is_production', false);
    Config::set('services.midtrans.min_amount', 1000);
    Config::set('services.midtrans.max_amount', 100000000);
    Config::set('services.midtrans.api_url', 'https://app.sandbox.midtrans.com/snap/v1');
    Config::set('services.midtrans.status_api_url', 'https://api.sandbox.midtrans.com/v2');
    Config::set('services.midtrans.subscription_api_url', 'https://api.sandbox.midtrans.com/v1/subscriptions');

    Http::preventStrayRequests();
});

afterEach(function () {
    Event::forget(DonationPaymentVerified::class);
    app()->offsetUnset(DonationPaymentVerifiedPublisher::class);
    app()->forgetInstance(CampaignProgressService::class);
    Log::clearResolvedInstances();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

function e6c_createCampaign(array $overrides = []): Campaign
{
    static $seq = 0;
    $seq++;
    $penerima = $overrides['penerima'] ?? User::factory()->penerima()->create([
        'email' => "penerima-e6c-{$seq}-" . Str::lower(Str::random(5)) . '@wecare.test',
    ]);
    unset($overrides['penerima']);

    return Campaign::create(array_merge([
        'user_id' => $penerima->id,
        'judul' => 'Campaign E6-C Uji #' . $seq,
        'slug' => 'campaign-e6c-' . $seq . '-' . Str::lower(Str::random(5)),
        'deskripsi' => 'Campaign uji event DonationPaymentVerified',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 10000000,
        'terkumpul_nominal' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => '2026-11-01',
        'tanggal_selesai' => '2027-12-31',
        'status' => 'aktif',
    ], $overrides));
}

function e6c_createDonor(): User
{
    static $seq = 0;
    $seq++;

    return User::factory()->donatur()->create([
        'email' => "donatur-e6c-{$seq}-" . Str::lower(Str::random(5)) . '@wecare.test',
    ]);
}

function e6c_makeSig(string $orderId, string $statusCode, string $grossAmount): string
{
    return hash('sha512', $orderId . $statusCode . $grossAmount . config('services.midtrans.signature_secret_key'));
}

function e6c_webhookPayload(array $overrides = []): array
{
    $orderId = $overrides['order_id'] ?? ('DON-E6C-' . Str::upper(Str::random(6)));
    $statusCode = (string) ($overrides['status_code'] ?? '200');
    $grossAmount = (string) ($overrides['gross_amount'] ?? '50000.00');

    return array_merge([
        'order_id' => $orderId,
        'status_code' => $statusCode,
        'gross_amount' => $grossAmount,
        'transaction_status' => 'settlement',
        'fraud_status' => 'accept',
        'signature_key' => e6c_makeSig($orderId, $statusCode, $grossAmount),
    ], $overrides);
}

function e6c_createSubscription(User $donor, Campaign $campaign, array $overrides = []): Subscription
{
    static $seq = 0;
    $seq++;

    return Subscription::create(array_merge([
        'subscription_id' => 'sub-e6c-' . $seq . '-' . Str::lower(Str::random(6)),
        'user_id' => $donor->id,
        'campaign_id' => $campaign->id,
        'nominal' => 50000,
        'frequency' => 'bulanan',
        'interval' => 1,
        'interval_unit' => 'month',
        'payment_type' => 'credit_card',
        'token' => 'TEST_ONLY_SAVED_TOKEN_' . $seq,
        'status' => 'active',
        'management_state' => null,
        'is_anonim' => false,
        'idempotency_key' => 'sub-idem-e6c-' . Str::uuid()->toString(),
        'next_execution_at' => Carbon::parse('2026-12-10T08:00:00Z', 'UTC'),
    ], $overrides));
}

function e6c_makeScopedLoggerDecorator(mixed $delegate, callable $onWarning): object
{
    return new class($delegate, $onWarning) {
        /** @var callable */
        private $onWarning;

        public function __construct(
            private mixed $delegate,
            callable $onWarning
        ) {
            $this->onWarning = $onWarning;
        }

        public function warning(string|\Stringable $message, array $context = []): mixed
        {
            return ($this->onWarning)((string) $message, $context, $this->delegate);
        }

        public function __call(string $method, array $arguments): mixed
        {
            return $this->delegate->{$method}(...$arguments);
        }
    };
}

// ============================================================
// GROUP A — EVENT CONTRACT AND IDENTITY
// ============================================================

test('Group A: constructs sanitized immutable DonationPaymentVerified contracts for one_time, recurring_initial, and recurring_cycle', function () {
    $verifiedAt = CarbonImmutable::parse('2026-12-01T12:30:00Z');
    $publisher = app(DonationPaymentVerifiedPublisher::class);

    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $oneTime = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => '50000.00',
        'is_recurring' => false,
        'frequency' => null,
        'order_id' => 'DON-E6C-A1-' . Str::random(4),
        'snap_token' => 'secret-snap-token-1',
        'snap_redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/secret',
        'status' => 'terverifikasi',
    ]);
    $initial = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => '100000.00',
        'is_recurring' => false,
        'frequency' => 'bulanan',
        'order_id' => 'INIT-SUB-E6C-A2-' . Str::random(4),
        'subscription_id' => null,
        'status' => 'terverifikasi',
    ]);
    $cycle = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => '25000.00',
        'is_recurring' => true,
        'frequency' => 'mingguan',
        'order_id' => 'SUB-ORD-E6C-A3-' . Str::random(4),
        'subscription_id' => 'sub-provider-secret-uuid',
        'status' => 'terverifikasi',
    ]);

    $e1 = $publisher->buildEvent($oneTime, DonationPaymentVerified::KIND_ONE_TIME, $verifiedAt);
    $e2 = $publisher->buildEvent($initial, DonationPaymentVerified::KIND_RECURRING_INITIAL, $verifiedAt);
    $e3 = $publisher->buildEvent($cycle, DonationPaymentVerified::KIND_RECURRING_CYCLE, $verifiedAt);

    expect($e1->toPayload())->toBe([
        'event_type' => 'donation.payment_verified',
        'event_key' => 'donation-payment-verified:' . $oneTime->id,
        'donation_id' => $oneTime->id,
        'donor_id' => $donor->id,
        'campaign_id' => $campaign->id,
        'payment_kind' => 'one_time',
        'amount_idr' => 50000,
        'currency' => 'IDR',
        'frequency' => null,
        'verified_at_utc' => '2026-12-01T12:30:00Z',
    ]);

    expect($e2->toPayload()['payment_kind'])->toBe('recurring_initial');
    expect($e2->toPayload()['frequency'])->toBe('bulanan');
    expect($e2->toPayload()['amount_idr'])->toBe(100000);
    expect($e2->eventKey)->toBe('donation-payment-verified:' . $initial->id);

    expect($e3->toPayload()['payment_kind'])->toBe('recurring_cycle');
    expect($e3->toPayload()['frequency'])->toBe('mingguan');
    expect($e3->toPayload()['amount_idr'])->toBe(25000);
    expect($e3->eventKey)->toBe('donation-payment-verified:' . $cycle->id);

    // Distinct donations produce distinct event keys; same donation produces identical logical key regardless of path
    expect($e1->eventKey)->not->toBe($e2->eventKey);
    expect(DonationPaymentVerified::buildEventKey($initial->id))->toBe($e2->eventKey);

    // Mutating the underlying Donation model after building event leaves snapshot untouched
    $oneTime->update(['nominal' => 999999, 'status' => 'gagal']);
    expect($e1->amountIdr)->toBe(50000);
    expect($e1->verifiedAtUtc)->toBe('2026-12-01T12:30:00Z');

    // Verify no sensitive fields or Eloquent models exist on serialized payload
    $serialized = serialize($e1);
    expect($serialized)->not->toContain('secret-snap-token-1');
    expect($serialized)->not->toContain($donor->email);
    expect($serialized)->not->toContain($oneTime->order_id);
    expect($serialized)->not->toContain('App\\Models\\Donation');

    $payloadKeys = array_keys($e1->toPayload());
    foreach (['token', 'snap_token', 'snap_redirect_url', 'order_id', 'subscription_id', 'email', 'password', 'donation'] as $forbiddenKey) {
        expect($payloadKeys)->not->toContain($forbiddenKey);
    }
});

test('Group A: rejects invalid event constructor arguments and ambiguous/non-money publisher payloads', function () {
    expect(fn () => new DonationPaymentVerified(0, 1, 1, 'one_time', 10000, 'IDR', null, '2026-12-01T12:30:00Z'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn () => new DonationPaymentVerified(1, 0, 1, 'one_time', 10000, 'IDR', null, '2026-12-01T12:30:00Z'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn () => new DonationPaymentVerified(1, 1, 0, 'one_time', 10000, 'IDR', null, '2026-12-01T12:30:00Z'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn () => new DonationPaymentVerified(1, 1, 1, 'unknown_kind', 10000, 'IDR', null, '2026-12-01T12:30:00Z'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn () => new DonationPaymentVerified(1, 1, 1, 'one_time', 0, 'IDR', null, '2026-12-01T12:30:00Z'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn () => new DonationPaymentVerified(1, 1, 1, 'one_time', 10000, 'USD', null, '2026-12-01T12:30:00Z'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn () => new DonationPaymentVerified(1, 1, 1, 'one_time', 10000, 'IDR', 'bulanan', '2026-12-01T12:30:00Z'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn () => new DonationPaymentVerified(1, 1, 1, 'recurring_initial', 10000, 'IDR', null, '2026-12-01T12:30:00Z'))
        ->toThrow(\InvalidArgumentException::class);
    expect(fn () => new DonationPaymentVerified(1, 1, 1, 'one_time', 10000, 'IDR', null, '2026-12-01 12:30:00'))
        ->toThrow(\InvalidArgumentException::class);

    $publisher = app(DonationPaymentVerifiedPublisher::class);
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $goods = new Donation([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'barang',
        'nominal' => 10000,
    ]);
    $goods->id = 999001;
    expect(fn () => $publisher->buildEvent($goods))->toThrow(\InvalidArgumentException::class);

    $ambiguousInit = new Donation([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => null,
        'order_id' => 'INIT-SUB-AMBIGUOUS',
    ]);
    $ambiguousInit->id = 999002;
    expect(fn () => $publisher->buildEvent($ambiguousInit))->toThrow(\InvalidArgumentException::class);
});

// ============================================================
// GROUP B — ORDINARY ONE-TIME PAYMENT
// ============================================================

test('Group B: ordinary one-time settlement and capture-accept emit once, while Snap, pending, challenge, deny, expire, invalid amount/sig, and duplicates emit zero', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    // 1. Snap checkout creation -> 0 events
    Http::fake([
        'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
            'token' => 'TEST_ONLY_SNAP_TOKEN',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/test',
        ], 201),
    ]);
    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 50000,
        'is_recurring' => '0',
    ])->assertOk();
    expect($events)->toHaveCount(0);

    $pendingDonation = Donation::where('user_id', $donor->id)->latest('id')->firstOrFail();

    // 2. Non-verified webhook outcomes -> 0 events
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $pendingDonation->order_id,
        'status_code' => '201',
        'gross_amount' => '50000.00',
        'transaction_status' => 'pending',
        'fraud_status' => null,
    ]))->assertOk();
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $pendingDonation->order_id,
        'status_code' => '200',
        'gross_amount' => '50000.00',
        'transaction_status' => 'capture',
        'fraud_status' => 'challenge',
    ]))->assertOk();
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $pendingDonation->order_id,
        'status_code' => '200',
        'gross_amount' => '99999.00',
        'transaction_status' => 'settlement',
    ]))->assertStatus(422); // amount mismatch
    $this->postJson(route('midtrans.webhook'), array_merge(e6c_webhookPayload([
        'order_id' => $pendingDonation->order_id,
        'gross_amount' => '50000.00',
    ]), ['signature_key' => 'invalid-sig']))->assertStatus(403);
    expect($events)->toHaveCount(0);

    // 3. Valid settlement -> exactly 1 one_time event
    Carbon::setTestNow(Carbon::parse('2026-12-01T10:00:00Z'));
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $pendingDonation->order_id,
        'status_code' => '200',
        'gross_amount' => '50000.00',
        'transaction_status' => 'settlement',
        'fraud_status' => 'accept',
    ]))->assertOk();
    expect($events)->toHaveCount(1);
    expect($events[0]->paymentKind)->toBe('one_time');
    expect($events[0]->donationId)->toBe($pendingDonation->id);
    expect($events[0]->amountIdr)->toBe(50000);
    expect($events[0]->verifiedAtUtc)->toBe('2026-12-01T10:00:00Z');
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(50000);

    // 4. Duplicate settlement webhook -> 0 new events
    Carbon::setTestNow(Carbon::parse('2026-12-01T10:05:00Z'));
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $pendingDonation->order_id,
        'status_code' => '200',
        'gross_amount' => '50000.00',
        'transaction_status' => 'settlement',
        'fraud_status' => 'accept',
    ]))->assertOk();
    expect($events)->toHaveCount(1);

    // 5. Capture + accept on a fresh donation -> emits 1 event
    $captureDonation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 25000,
        'is_recurring' => false,
        'frequency' => null,
        'order_id' => 'DON-E6C-CAP-' . Str::random(5),
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
        'payment_status_detail' => 'snap_created',
    ]);
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $captureDonation->order_id,
        'status_code' => '200',
        'gross_amount' => '25000.00',
        'transaction_status' => 'capture',
        'fraud_status' => 'accept',
    ]))->assertOk();
    expect($events)->toHaveCount(2);
    expect($events[1]->donationId)->toBe($captureDonation->id);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(75000);

    // 6. Failure outcomes (deny/expire/cancel) and invalid currency reconciliation -> 0 events
    foreach (['deny' => '202', 'expire' => '407', 'cancel' => '200'] as $tx => $code) {
        $d = Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'jenis' => 'uang',
            'nominal' => 15000,
            'order_id' => "DON-FAIL-{$tx}-" . Str::random(4),
            'idempotency_key' => Str::uuid()->toString(),
            'status' => 'menunggu_pembayaran',
        ]);
        $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
            'order_id' => $d->order_id,
            'status_code' => $code,
            'gross_amount' => '15000.00',
            'transaction_status' => $tx,
            'fraud_status' => $tx === 'deny' ? 'deny' : null,
        ]))->assertOk();
    }

    $usdDonation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 20000,
        'order_id' => 'DON-USD-' . Str::random(4),
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);
    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$usdDonation->order_id}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $usdDonation->order_id,
            'transaction_status' => 'settlement',
            'gross_amount' => '20000.00',
            'currency' => 'USD',
        ], 200),
    ]);
    $reconcileRes = app(MidtransPaymentService::class)->reconcileDonation($usdDonation);
    expect($reconcileRes['reconciled'])->toBeFalse();
    expect($events)->toHaveCount(2);
});

// ============================================================
// GROUP C — SYNCHRONOUS INITIAL RECURRING PAYMENT
// ============================================================

test('Group C: synchronous initial recurring weekly & monthly charges emit 1 recurring_initial event regardless of activation outcome and never duplicate', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    // Single dynamic Http::fake handler across all Group C steps (weekly, monthly+500 sub, 3DS, deny)
    Http::fake(function ($request) {
        $url = $request->url();
        if ($url === 'https://api.sandbox.midtrans.com/v2/charge') {
            $token = $request['credit_card']['token_id'] ?? '';
            if ($token === 'TEST_ONLY_TOKEN_W1') {
                return Http::response([
                    'status_code' => '200',
                    'transaction_status' => 'capture',
                    'fraud_status' => 'accept',
                    'saved_token_id' => 'TEST_ONLY_SAVED_W1',
                    'transaction_id' => 'tx-w1',
                    'gross_amount' => '50000.00',
                ], 200);
            }
            if ($token === 'TEST_ONLY_TOKEN_M1') {
                return Http::response([
                    'status_code' => '200',
                    'transaction_status' => 'settlement',
                    'fraud_status' => 'accept',
                    'saved_token_id' => 'TEST_ONLY_SAVED_M1',
                    'transaction_id' => 'tx-m1',
                    'gross_amount' => '100000.00',
                ], 200);
            }
            if ($token === 'TEST_ONLY_TOKEN_3DS') {
                return Http::response([
                    'status_code' => '201',
                    'transaction_status' => 'pending',
                    'redirect_url' => 'https://api.sandbox.midtrans.com/3ds/redirect',
                ], 200);
            }

            return Http::response([
                'status_code' => '202',
                'transaction_status' => 'deny',
                'fraud_status' => 'deny',
                'gross_amount' => '30000.00',
            ], 200);
        }

        if ($url === 'https://api.sandbox.midtrans.com/v1/subscriptions') {
            if ((string) ($request['amount'] ?? '') === '50000') {
                return Http::response([
                    'id' => 'sub-w1-001',
                    'name' => 'SUB-W1-001',
                    'amount' => '50000',
                    'currency' => 'IDR',
                    'status' => 'active',
                    'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => '2026-12-08 18:00:00'],
                ], 200);
            }

            return Http::response(['status_message' => 'Internal error'], 500);
        }

        if ($url === 'https://api.sandbox.midtrans.com/v1/subscriptions/sub-w1-001') {
            return Http::response([
                'id' => 'sub-w1-001',
                'status' => 'active',
                'amount' => '50000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => '2026-12-08 18:00:00'],
            ], 200);
        }

        return Http::response([], 404);
    });

    // 1. Weekly success + subscription creation success -> emits ONCE (not twice!)
    Carbon::setTestNow(Carbon::parse('2026-12-01T11:00:00Z'));
    $idemWeekly = 'idem-w1-' . Str::uuid()->toString();
    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 50000,
        'is_recurring' => '1',
        'frequency' => 'mingguan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_TOKEN_W1',
        'recurring_consent' => 'accepted',
        'idempotency_key' => $idemWeekly,
    ])->assertStatus(201);

    expect($events)->toHaveCount(1);
    expect($events[0]->paymentKind)->toBe('recurring_initial');
    expect($events[0]->frequency)->toBe('mingguan');
    expect($events[0]->amountIdr)->toBe(50000);

    // Repeating same idempotency_key or calling verifyActivation() -> 0 additional events
    $initW1 = Donation::where('idempotency_key', "init_{$idemWeekly}")->firstOrFail();
    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 50000,
        'is_recurring' => '1',
        'frequency' => 'mingguan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_TOKEN_W1',
        'recurring_consent' => 'accepted',
        'idempotency_key' => $idemWeekly,
    ])->assertStatus(200);
    $this->actingAs($donor)->postJson(route('donatur.donasi.verify-activation', $initW1->order_id))->assertStatus(200);
    expect($events)->toHaveCount(1);

    // 2. Monthly initial charge verified, BUT Midtrans Create Subscription fails (500 ambiguous) -> STILL emits 1 recurring_initial event!
    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 100000,
        'is_recurring' => '1',
        'frequency' => 'bulanan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_TOKEN_M1',
        'recurring_consent' => 'accepted',
    ])->assertStatus(422)->assertJson(['ambiguous' => true]);

    expect($events)->toHaveCount(2);
    expect($events[1]->paymentKind)->toBe('recurring_initial');
    expect($events[1]->frequency)->toBe('bulanan');
    expect($events[1]->amountIdr)->toBe(100000);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(150000);

    // 3. 3DS redirect and deny -> 0 events
    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 30000,
        'is_recurring' => '1',
        'frequency' => 'mingguan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_TOKEN_3DS',
        'recurring_consent' => 'accepted',
    ])->assertOk()->assertJson(['requires_3ds' => true]);

    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 30000,
        'is_recurring' => '1',
        'frequency' => 'mingguan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_TOKEN_DENY',
        'recurring_consent' => 'accepted',
    ])->assertStatus(422);

    expect($events)->toHaveCount(2);
});

// ============================================================
// GROUP D — DELAYED VERIFICATION, 3DS, AND RECOVERY
// ============================================================

test('Group D: handles delayed 3DS webhook, activateSubscriptionFromInitialCharge, out-of-order recovery, reconcileDonation, and retired E5.6 settlement', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    // Single sequence for POST /v1/subscriptions across delayed3ds (40000) and verifyDirect (20000)
    $delayedOrderId = 'INIT-SUB-3DS-' . Str::random(5);
    $verifyDirectOrderId = 'INIT-SUB-DIRECT-' . Str::random(5);
    $failedBadOrderId = 'DON-RECOVER-BAD-' . Str::random(5);
    $failedOkOrderId = 'DON-RECOVER-OK-' . Str::random(5);
    $reconcileOrderId = 'DON-REC-' . Str::random(5);
    $retiredOrderId = 'INIT-SUB-RET-' . Str::random(5);

    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$delayedOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $delayedOrderId,
            'transaction_status' => 'settlement',
            'gross_amount' => '40000.00',
            'currency' => 'IDR',
            'saved_token_id' => 'TEST_ONLY_SAVED_3DS',
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$verifyDirectOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $verifyDirectOrderId,
            'transaction_status' => 'settlement',
            'gross_amount' => '20000.00',
            'currency' => 'IDR',
            'saved_token_id' => 'TEST_ONLY_SAVED_DIRECT',
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$failedBadOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $failedBadOrderId,
            'transaction_status' => 'expire',
            'gross_amount' => '30000.00',
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$failedOkOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $failedOkOrderId,
            'transaction_status' => 'settlement',
            'gross_amount' => '30000.00',
            'currency' => 'IDR',
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$reconcileOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $reconcileOrderId,
            'transaction_status' => 'settlement',
            'gross_amount' => '15000.00',
            'currency' => 'IDR',
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$retiredOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $retiredOrderId,
            'transaction_status' => 'settlement',
            'gross_amount' => '10000.00',
            'currency' => 'IDR',
            'saved_token_id' => 'TEST_ONLY_RETIRED_TOK',
        ], 200),
        'https://api.sandbox.midtrans.com/v1/subscriptions' => Http::sequence()
            ->push([
                'id' => 'sub-3ds-001',
                'name' => 'SUB-3DS-001',
                'amount' => '40000',
                'currency' => 'IDR',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-01-01 12:00:00'],
            ], 200)
            ->push([
                'id' => 'sub-direct-001',
                'name' => 'SUB-DIRECT-001',
                'amount' => '20000',
                'currency' => 'IDR',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => '2026-12-08 12:00:00'],
            ], 200),
        'https://api.sandbox.midtrans.com/v1/subscriptions/sub-3ds-001' => Http::response([
            'id' => 'sub-3ds-001',
            'status' => 'active',
            'amount' => '40000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-01-01 12:00:00'],
        ], 200),
    ]);

    // 1. Delayed 3DS initial recurring settlement via MidtransWebhookController -> 1 recurring_initial event
    $delayed3ds = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 40000,
        'is_recurring' => false,
        'frequency' => 'bulanan',
        'order_id' => $delayedOrderId,
        'idempotency_key' => 'init_e6c_3ds_' . Str::random(5),
        'status' => 'menunggu_pembayaran',
        'payment_status_detail' => 'awaiting_3ds',
    ]);
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $delayed3ds->order_id,
        'gross_amount' => '40000.00',
        'transaction_status' => 'settlement',
    ]))->assertOk();
    expect($events)->toHaveCount(1);
    expect($events[0]->paymentKind)->toBe('recurring_initial');
    expect($events[0]->donationId)->toBe($delayed3ds->id);

    // Subsequent verifyActivation() on same donation -> 0 new events
    $this->actingAs($donor)->postJson(route('donatur.donasi.verify-activation', $delayed3ds->order_id))->assertOk();
    expect($events)->toHaveCount(1);

    // 2. Payment verified directly inside activateSubscriptionFromInitialCharge() (when webhook had not arrived yet) -> 1 recurring_initial event
    $verifyDirect = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 20000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => $verifyDirectOrderId,
        'idempotency_key' => 'init_e6c_direct_' . Str::random(5),
        'status' => 'menunggu_pembayaran',
        'payment_status_detail' => 'awaiting_3ds',
    ]);
    $this->actingAs($donor)->postJson(route('donatur.donasi.verify-activation', $verifyDirect->order_id))->assertOk();
    expect($events)->toHaveCount(2);
    expect($events[1]->paymentKind)->toBe('recurring_initial');
    expect($events[1]->donationId)->toBe($verifyDirect->id);

    // 3. Out-of-order failed donation: invalid recovery evidence -> 0 events; authoritative settlement -> 1 event
    $failedInvalidRecovery = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 30000,
        'is_recurring' => false,
        'frequency' => null,
        'order_id' => $failedBadOrderId,
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'gagal',
        'payment_status_detail' => 'payment_expire',
    ]);
    $failedDonation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 30000,
        'is_recurring' => false,
        'frequency' => null,
        'order_id' => $failedOkOrderId,
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'gagal',
        'payment_status_detail' => 'payment_expire',
    ]);
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $failedInvalidRecovery->order_id,
        'gross_amount' => '30000.00',
        'transaction_status' => 'settlement',
    ]))->assertOk();
    expect($events)->toHaveCount(2);

    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $failedDonation->order_id,
        'gross_amount' => '30000.00',
        'transaction_status' => 'settlement',
    ]))->assertOk();
    expect($events)->toHaveCount(3);
    expect($events[2]->donationId)->toBe($failedDonation->id);
    expect($events[2]->paymentKind)->toBe('one_time');

    // 4. Pending donation reconciled via reconcileDonation() -> 1 event
    $reconcilePending = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 15000,
        'order_id' => $reconcileOrderId,
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);
    $rec = app(MidtransPaymentService::class)->reconcileDonation($reconcilePending);
    expect($rec['reconciled'])->toBeTrue();
    expect($events)->toHaveCount(4);
    expect($events[3]->donationId)->toBe($reconcilePending->id);

    // 5. Retired E5.6 initial payment legitimately settles -> emits 1 recurring_initial event while activation stays blocked
    $retired = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => $retiredOrderId,
        'idempotency_key' => 'init_e56sbx-delayed-' . Str::random(4),
        'status' => 'menunggu_pembayaran',
        'payment_status_detail' => 'initiating_card_charge',
    ]);
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $retiredOrderId,
        'gross_amount' => '10000.00',
        'transaction_status' => 'settlement',
    ]))->assertOk();
    expect($retired->fresh()->status)->toBe('terverifikasi');
    expect($retired->fresh()->payment_status_detail)->toBe(RetiredSandboxCheckoutGuard::BLOCKED_PAYMENT_STATUS_DETAIL);
    expect($events)->toHaveCount(5);
    expect($events[4]->donationId)->toBe($retired->id);
    expect($events[4]->paymentKind)->toBe('recurring_initial');

    // Subsequent verification callback on retired donation -> 0 duplicate events
    $this->actingAs($donor)->postJson(route('donatur.donasi.verify-activation', $retiredOrderId))->assertStatus(422);
    expect($events)->toHaveCount(5);
});

// ============================================================
// GROUP E — SCHEDULED RECURRING PAYMENT
// ============================================================

test('Group E: recurring cycle webhook emits once for signed & valid unsigned notifications, final completion, and paused late charges, while rejecting invalid/duplicate/lifecycle-only payloads', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();
    $sub = e6c_createSubscription($donor, $campaign, ['nominal' => 50000, 'frequency' => 'bulanan']);

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    $ord1 = 'SUB-ORD-E6C-1';
    $tx1 = 'tx-e6c-1';
    $ordFinal = 'SUB-ORD-FINAL-1';
    $txFinal = 'tx-final-1';
    $pausedSub = e6c_createSubscription($donor, $campaign, [
        'status' => 'inactive',
        'management_state' => 'paused',
        'nominal' => 25000,
    ]);
    $ordPaused = 'SUB-ORD-PAUSED-1';

    Http::fake([
        "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => Http::sequence()
            ->push([
                'id' => $sub->subscription_id,
                'amount' => '50000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-01-10 15:00:00'],
                'transaction_ids' => [$ord1, $tx1],
            ], 200)
            ->push([
                'id' => $sub->subscription_id,
                'amount' => '50000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-01-10 15:00:00'],
                'transaction_ids' => [$ord1, $tx1],
            ], 200)
            ->push([
                'id' => $sub->subscription_id,
                'amount' => '50000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'status' => 'active',
                'transaction_ids' => ['SUB-OTHER'],
            ], 200)
            ->push([
                'id' => $sub->subscription_id,
                'amount' => '50000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'status' => 'inactive',
                'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'current_interval' => 1, 'max_interval' => 0],
                'retry_schedule' => ['max_interval' => 0],
                'transaction_ids' => [$ord1, $ordFinal, $txFinal],
            ], 200),
        "https://api.sandbox.midtrans.com/v2/{$ord1}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $ord1,
            'transaction_id' => $tx1,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '50000.00',
            'currency' => 'IDR',
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$tx1}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $ord1,
            'transaction_id' => $tx1,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '50000.00',
            'currency' => 'IDR',
        ], 200),
        'https://api.sandbox.midtrans.com/v2/SUB-UNLINKED/status' => Http::response([
            'status_code' => '200',
            'order_id' => 'SUB-UNLINKED',
            'transaction_status' => 'settlement',
            'gross_amount' => '50000.00',
            'currency' => 'IDR',
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$ordFinal}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $ordFinal,
            'transaction_id' => $txFinal,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '50000.00',
            'currency' => 'IDR',
        ], 200),
        "https://api.sandbox.midtrans.com/v1/subscriptions/{$pausedSub->subscription_id}" => Http::response([
            'id' => $pausedSub->subscription_id,
            'amount' => '25000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'status' => 'active',
            'transaction_ids' => [$ordPaused],
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$ordPaused}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $ordPaused,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '25000.00',
            'currency' => 'IDR',
        ], 200),
    ]);

    // 1. Genuine unsigned recurring notification with authoritative Status + Subscription linkage -> 1 recurring_cycle event
    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.charge',
        'subscription' => ['id' => $sub->subscription_id, 'status' => 'active'],
        'transaction' => [
            'order_id' => $ord1,
            'transaction_id' => $tx1,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'fraud_status' => 'accept',
        ],
    ])->assertOk();
    expect($events)->toHaveCount(1);
    expect($events[0]->paymentKind)->toBe('recurring_cycle');
    expect($events[0]->frequency)->toBe('bulanan');
    expect($events[0]->amountIdr)->toBe(50000);

    // 2. Duplicate delivery via alternate transaction_id-only representation -> 0 additional events
    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.charge',
        'subscription' => ['id' => $sub->subscription_id, 'status' => 'active'],
        'transaction' => [
            'transaction_id' => $tx1,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'fraud_status' => 'accept',
            'signature_key' => e6c_makeSig($tx1, '200', '50000.00'),
        ],
    ])->assertOk();
    expect($events)->toHaveCount(1);

    // 3. Invalid signature, missing linkage, invalid amount, invalid currency, failed/pending, lifecycle-only -> 0 events
    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.charge',
        'subscription' => ['id' => $sub->subscription_id],
        'transaction' => [
            'order_id' => 'SUB-BAD-SIG',
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'signature_key' => 'forged-sig',
        ],
    ])->assertStatus(403);

    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.create',
        'subscription' => [
            'id' => $sub->subscription_id,
            'status' => 'active',
            'amount' => '50000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'schedule' => ['interval' => 1, 'interval_unit' => 'month'],
        ],
    ])->assertOk();

    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.charge',
        'subscription' => ['id' => $sub->subscription_id],
        'transaction' => [
            'order_id' => 'SUB-UNLINKED',
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'signature_key' => e6c_makeSig('SUB-UNLINKED', '200', '50000.00'),
        ],
    ])->assertStatus(403);

    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.charge',
        'subscription' => ['id' => $sub->subscription_id],
        'transaction' => [
            'order_id' => 'SUB-FAIL-1',
            'transaction_status' => 'deny',
            'status_code' => '202',
            'gross_amount' => '50000.00',
            'fraud_status' => 'deny',
            'signature_key' => e6c_makeSig('SUB-FAIL-1', '202', '50000.00'),
        ],
    ])->assertOk();
    expect($events)->toHaveCount(1);

    // 4. Final recurring payment followed by natural finite completion -> STILL emits 1 recurring_cycle event!
    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.charge',
        'subscription' => ['id' => $sub->subscription_id, 'status' => 'inactive'],
        'transaction' => [
            'order_id' => $ordFinal,
            'transaction_id' => $txFinal,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '50000.00',
            'fraud_status' => 'accept',
            'signature_key' => e6c_makeSig($ordFinal, '200', '50000.00'),
        ],
    ])->assertOk();

    $sub->refresh();
    expect($sub->management_state)->toBe('completed');
    expect($sub->operation_guard_owner)->toBeNull();
    expect($events)->toHaveCount(2);
    expect($events[1]->paymentKind)->toBe('recurring_cycle');

    // 5. Valid recurring payment after paused state -> emits 1 recurring_cycle event while keeping paused protected
    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.charge',
        'subscription' => ['id' => $pausedSub->subscription_id],
        'transaction' => [
            'order_id' => $ordPaused,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'fraud_status' => 'accept',
            'signature_key' => e6c_makeSig($ordPaused, '200', '25000.00'),
        ],
    ])->assertOk();
    expect($pausedSub->fresh()->management_state)->toBe('paused');
    expect($events)->toHaveCount(3);
    expect($events[2]->amountIdr)->toBe(25000);
});

test('Group E: emits recurring_cycle event even when optional lifecycle guard acquisition throws', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();
    $sub = e6c_createSubscription($donor, $campaign, ['nominal' => 35000, 'frequency' => 'mingguan']);

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    $throwingMgmt = new class(app(MidtransPaymentService::class)) extends SubscriptionManagementService {
        public function acquireLifecycleGuardForWebhook(Subscription $subscription): array
        {
            throw new \RuntimeException('Simulated guard acquisition DB timeout');
        }
    };
    app()->instance(SubscriptionManagementService::class, $throwingMgmt);

    $ordGuardFail = 'SUB-ORD-GUARD-FAIL-1';
    Http::fake([
        "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => Http::response([
            'id' => $sub->subscription_id,
            'amount' => '35000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'status' => 'active',
            'transaction_ids' => [$ordGuardFail],
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$ordGuardFail}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $ordGuardFail,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '35000.00',
            'currency' => 'IDR',
        ], 200),
    ]);

    try {
        $this->postJson(route('midtrans.webhook.subscription'), [
            'event_name' => 'subscription.charge',
            'subscription' => ['id' => $sub->subscription_id],
            'transaction' => [
                'order_id' => $ordGuardFail,
                'transaction_status' => 'settlement',
                'status_code' => '200',
                'gross_amount' => '35000.00',
                'fraud_status' => 'accept',
                'signature_key' => e6c_makeSig($ordGuardFail, '200', '35000.00'),
            ],
        ])->assertOk();
    } finally {
        app()->forgetInstance(SubscriptionManagementService::class);
    }

    expect($events)->toHaveCount(1);
    expect($events[0]->paymentKind)->toBe('recurring_cycle');
    expect($events[0]->amountIdr)->toBe(35000);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(35000);
});

// ============================================================
// GROUP F — CROSS-ENTRY-POINT DUPLICATE PREVENTION
// ============================================================

test('Group F: prevents duplicate events across webhook, verifyActivation, reconcileDonation, and subsequent webhook_processed_at updates', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    Carbon::setTestNow(Carbon::parse('2026-12-01T08:00:00Z'));

    $donation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 60000,
        'is_recurring' => false,
        'frequency' => 'bulanan',
        'order_id' => 'INIT-SUB-CROSS-' . Str::random(5),
        'idempotency_key' => 'init_e6c_cross_' . Str::random(5),
        'status' => 'menunggu_pembayaran',
        'payment_status_detail' => 'awaiting_3ds',
    ]);

    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$donation->order_id}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $donation->order_id,
            'transaction_status' => 'settlement',
            'gross_amount' => '60000.00',
            'currency' => 'IDR',
            'saved_token_id' => 'TEST_ONLY_CROSS_TOK',
        ], 200),
        'https://api.sandbox.midtrans.com/v1/subscriptions' => Http::response([
            'id' => 'sub-cross-001',
            'name' => 'SUB-CROSS-001',
            'amount' => '60000',
            'currency' => 'IDR',
            'status' => 'active',
            'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-01-01 15:00:00'],
        ], 200),
    ]);

    // 1. Reconcile settles the donation -> emits 1 event at 08:00:00Z
    $rec = app(MidtransPaymentService::class)->reconcileDonation($donation);
    expect($rec['reconciled'])->toBeTrue();
    expect($events)->toHaveCount(1);

    // 2. Later webhook at 08:15:00Z updates webhook_processed_at via already_final + triggers verifyActivation -> 0 new events!
    Carbon::setTestNow(Carbon::parse('2026-12-01T08:15:00Z'));
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $donation->order_id,
        'gross_amount' => '60000.00',
        'transaction_status' => 'settlement',
    ]))->assertOk();
    $this->actingAs($donor)->postJson(route('donatur.donasi.verify-activation', $donation->order_id))->assertOk();

    expect($events)->toHaveCount(1);
    expect($events[0]->verifiedAtUtc)->toBe('2026-12-01T08:00:00Z');
    expect($events[0]->eventKey)->toBe('donation-payment-verified:' . $donation->id);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(60000);
    expect(Subscription::where('subscription_id', 'sub-cross-001')->count())->toBe(1);
    expect(Carbon::parse($donation->fresh()->webhook_processed_at, 'UTC')->toIso8601ZuluString())->toBe('2026-12-01T08:15:00Z');
});

// ============================================================
// GROUP G — TRANSACTION COMMIT AND ROLLBACK (REAL LISTENER IN FEATURE TX)
// ============================================================

test('Group G: defers dispatch until application commit, discards on campaign/donation/nested rollback, and allows retry after rollback', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();
    $donation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 45000,
        'order_id' => 'DON-TX-G-' . Str::random(5),
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    // 1. Campaign recalculation throws -> transaction rolls back -> 0 events
    $throwingProgress = new class extends CampaignProgressService {
        public function recalculate(Campaign $campaign): int
        {
            throw new \RuntimeException('Simulated campaign recalculate DB error');
        }
    };

    expect(fn () => app(MidtransPaymentService::class)->processTransactionTransition(
        $donation,
        'settlement',
        'accept',
        '45000.00',
        $throwingProgress
    ))->toThrow(\RuntimeException::class, 'Simulated campaign recalculate DB error');
    expect($events)->toHaveCount(0);
    expect($donation->fresh()->status)->toBe('menunggu_pembayaran');

    // 2. Nested transaction commits inner transition, then outer throws -> 0 events!
    try {
        DB::transaction(function () use ($donation, &$events): void {
            app(MidtransPaymentService::class)->processTransactionTransition(
                $donation,
                'settlement',
                'accept',
                '45000.00',
                app(CampaignProgressService::class)
            );
            expect($events)->toHaveCount(0);
            throw new \RuntimeException('Outer rollback after inner transition');
        });
    } catch (\RuntimeException) {
    }
    expect($events)->toHaveCount(0);
    expect($donation->fresh()->status)->toBe('menunggu_pembayaran');

    // 3. Retry genuinely commits -> captures original verification instant even if clock advances before outer commit
    Carbon::setTestNow(Carbon::parse('2026-12-01T13:10:00Z'));
    DB::transaction(function () use ($donation, &$events): void {
        app(MidtransPaymentService::class)->processTransactionTransition(
            $donation,
            'settlement',
            'accept',
            '45000.00',
            app(CampaignProgressService::class)
        );
        expect($events)->toHaveCount(0);
        Carbon::setTestNow(Carbon::parse('2026-12-01T13:20:00Z'));
    });

    expect($events)->toHaveCount(1);
    expect($events[0]->verifiedAtUtc)->toBe('2026-12-01T13:10:00Z');
    expect($donation->fresh()->status)->toBe('terverifikasi');
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(45000);
});

// ============================================================
// GROUP H — DISPATCH FAILURE ISOLATION
// ============================================================

test('Group H: isolates failures in payload construction, callback registration, dispatcher, listener, and log sink across all verified flows', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    // 1. Payload construction failure (e.g., publisher fails on malformed record/explicit error) preserves verified payment
    $failingPayloadPublisher = new class(app(MidtransPaymentService::class)) extends DonationPaymentVerifiedPublisher {
        public function buildEvent(Donation $donation, ?string $explicitPaymentKind = null, ?DateTimeInterface $verifiedAt = null): DonationPaymentVerified
        {
            throw new \RuntimeException('Simulated payload construction failure');
        }
    };
    app()->instance(DonationPaymentVerifiedPublisher::class, $failingPayloadPublisher);

    $d1 = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'order_id' => 'DON-ISO-1-' . Str::random(4),
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $d1->order_id,
        'gross_amount' => '10000.00',
    ]))->assertOk();
    expect($d1->fresh()->status)->toBe('terverifikasi');
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(10000);

    // 2. Callback registration failure preserves sync initial charge + subscription activation!
    $failingRegPublisher = new class(app(MidtransPaymentService::class)) extends DonationPaymentVerifiedPublisher {
        protected function registerConnectionAfterCommit(ConnectionInterface $connection, callable $callback): void
        {
            throw new \RuntimeException('Simulated callback registration failure');
        }
    };
    app()->instance(DonationPaymentVerifiedPublisher::class, $failingRegPublisher);
    Http::fake([
        'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '200',
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
            'saved_token_id' => 'TEST_ONLY_ISO_TOK',
            'gross_amount' => '20000.00',
        ], 200),
        'https://api.sandbox.midtrans.com/v1/subscriptions' => Http::response([
            'id' => 'sub-iso-2',
            'name' => 'SUB-ISO-2',
            'amount' => '20000',
            'currency' => 'IDR',
            'status' => 'active',
            'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-01-01 12:00:00'],
        ], 200),
    ]);
    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 20000,
        'is_recurring' => '1',
        'frequency' => 'bulanan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_RAW_ISO_2',
        'recurring_consent' => 'accepted',
    ])->assertStatus(201);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(30000);
    expect(Subscription::where('subscription_id', 'sub-iso-2')->exists())->toBeTrue();

    // 3. Throwing synchronous listener + actual production Log::warning() sink outage still preserve recurring cycle + lifecycle sync + guard release!
    app()->offsetUnset(DonationPaymentVerifiedPublisher::class);
    $originalLogger = Log::getFacadeRoot();
    $sinkWarningAttempts = 0;

    try {
        Log::swap(e6c_makeScopedLoggerDecorator(
            $originalLogger,
            function (string $message, array $context, mixed $delegate) use (&$sinkWarningAttempts) {
                if ($message === 'DonationPaymentVerified publication isolated after failure') {
                    $sinkWarningAttempts++;
                    throw new \RuntimeException('Simulated actual logging sink outage TEST_SECRET_H');
                }

                return $delegate->warning($message, $context);
            }
        ));

        $listenerCalls = 0;
        Event::listen(DonationPaymentVerified::class, function () use (&$listenerCalls): void {
            $listenerCalls++;
            throw new \RuntimeException('Simulated synchronous listener failure');
        });

        $sub = Subscription::where('subscription_id', 'sub-iso-2')->firstOrFail();
        $ordIso = 'SUB-ISO-CYC-1';
        Http::fake([
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => Http::response([
                'id' => $sub->subscription_id,
                'amount' => '20000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-02-01 12:00:00'],
                'transaction_ids' => [$ordIso],
            ], 200),
            "https://api.sandbox.midtrans.com/v2/{$ordIso}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $ordIso,
                'transaction_status' => 'settlement',
                'fraud_status' => 'accept',
                'gross_amount' => '20000.00',
                'currency' => 'IDR',
            ], 200),
        ]);

        $this->postJson(route('midtrans.webhook.subscription'), [
            'event_name' => 'subscription.charge',
            'subscription' => ['id' => $sub->subscription_id],
            'transaction' => [
                'order_id' => $ordIso,
                'transaction_status' => 'settlement',
                'status_code' => '200',
                'gross_amount' => '20000.00',
                'fraud_status' => 'accept',
                'signature_key' => e6c_makeSig($ordIso, '200', '20000.00'),
            ],
        ])->assertOk();

        expect($listenerCalls)->toBe(1);
        expect($sinkWarningAttempts)->toBe(1);
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(50000);
        expect($sub->fresh()->operation_guard_owner)->toBeNull();

        // Duplicate webhook after isolated listener failure emits 0 additional calls
        $this->postJson(route('midtrans.webhook.subscription'), [
            'event_name' => 'subscription.charge',
            'subscription' => ['id' => $sub->subscription_id],
            'transaction' => [
                'order_id' => $ordIso,
                'transaction_status' => 'settlement',
                'status_code' => '200',
                'gross_amount' => '20000.00',
                'fraud_status' => 'accept',
                'signature_key' => e6c_makeSig($ordIso, '200', '20000.00'),
            ],
        ])->assertOk();
        expect($listenerCalls)->toBe(1);
    } finally {
        Log::swap($originalLogger);
    }
});

// ============================================================
// GROUP I — EXCLUSIONS AND HISTORICAL PROTECTION
// ============================================================

test('Group I: excludes pre-existing verified donations, manual CRUD, goods acceptance, and refund/chargeback updates, while allowing genuinely newly verified historical pending/failed records', function () {
    $penerima = User::factory()->penerima()->create(['email' => 'penerima-goods-e6c@wecare.test']);
    $donor = e6c_createDonor();
    $moneyCampaign = e6c_createCampaign(['penerima' => $penerima]);
    $goodsCampaign = e6c_createCampaign(['penerima' => $penerima, 'tipe_bantuan' => 'barang', 'target_nominal' => null, 'target_barang' => 10, 'terkumpul_barang' => 0]);
    $itemCat = ItemCategory::first() ?? ItemCategory::create(['nama' => 'Sembako Uji', 'slug' => 'sembako-uji-' . Str::lower(Str::random(4))]);

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    // 1. Pre-existing verified one-time, initial, recurring records + manual update -> 0 events
    $histOneTime = Donation::create([
        'campaign_id' => $moneyCampaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'order_id' => 'DON-HIST-1',
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'terverifikasi',
    ]);
    $histOneTime->update(['catatan' => 'manual inspection']);
    Donation::create([
        'campaign_id' => $moneyCampaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'bulanan',
        'order_id' => 'INIT-SUB-HIST-2',
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'terverifikasi',
    ]);
    Donation::create([
        'campaign_id' => $moneyCampaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => true,
        'frequency' => 'bulanan',
        'order_id' => 'SUB-ORD-HIST-3',
        'subscription_id' => 'sub-hist-3',
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'terverifikasi',
    ]);
    expect($events)->toHaveCount(0);

    // 2. Refund / partial_refund / chargeback on already-verified donation -> 0 events
    foreach (['refund', 'partial_refund', 'chargeback'] as $postTx) {
        $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
            'order_id' => $histOneTime->order_id,
            'gross_amount' => '10000.00',
            'transaction_status' => $postTx,
            'fraud_status' => null,
        ]))->assertOk();
    }
    expect($events)->toHaveCount(0);

    // 3. Goods donation acceptance in Penerima/DonasiMasukController -> 0 events
    $goodsDonation = Donation::create([
        'campaign_id' => $goodsCampaign->id,
        'user_id' => $donor->id,
        'jenis' => 'barang',
        'item_category_id' => $itemCat->id,
        'nama_barang' => 'Beras Uji',
        'jumlah_barang' => 2,
        'satuan_barang' => 'kg',
        'metode_pengiriman' => 'dikirim_sendiri',
        'status' => 'menunggu_konfirmasi',
    ]);
    $this->actingAs($penerima)->put("/mitra/donasi-masuk/{$goodsDonation->id}/konfirmasi")->assertRedirect();
    expect($goodsDonation->fresh()->status)->toBe('terverifikasi');
    expect($events)->toHaveCount(0);

    // 4. Historical pending & historical failed genuinely verified now -> emit 1 event each
    $histPending = Donation::create([
        'campaign_id' => $moneyCampaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 12000,
        'order_id' => 'DON-HIST-PEND',
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);
    $histPending->created_at = Carbon::parse('2026-11-20T00:00:00Z');
    $histPending->save();

    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $histPending->order_id,
        'gross_amount' => '12000.00',
    ]))->assertOk();

    expect($events)->toHaveCount(1);
    expect($events[0]->donationId)->toBe($histPending->id);

    // Historical failed donation recovered via authoritative settlement -> emits 1 event
    $histFailed = Donation::create([
        'campaign_id' => $moneyCampaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 14000,
        'order_id' => 'DON-HIST-FAIL-REC',
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'gagal',
        'payment_status_detail' => 'payment_expire',
    ]);
    $histFailed->created_at = Carbon::parse('2026-11-20T00:00:00Z');
    $histFailed->save();

    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$histFailed->order_id}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $histFailed->order_id,
            'transaction_status' => 'settlement',
            'gross_amount' => '14000.00',
            'currency' => 'IDR',
        ], 200),
    ]);
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $histFailed->order_id,
        'gross_amount' => '14000.00',
    ]))->assertOk();
    expect($events)->toHaveCount(2);
    expect($events[1]->donationId)->toBe($histFailed->id);

    // 5. Model factory creating verified Donation directly does NOT emit DonationPaymentVerified
    DonationFactory::new()->create([
        'campaign_id' => $moneyCampaign->id,
        'user_id' => $donor->id,
        'nominal' => 50000,
        'order_id' => 'DON-FACTORY-' . Str::random(5),
        'status' => 'terverifikasi',
    ]);
    expect($events)->toHaveCount(2);
});

// ============================================================
// GROUP J — NO UNAUTHORIZED SIDE EFFECTS
// ============================================================

test('Group J: triggers integrated PaymentConfirmationListener ledger and notifications queue without direct delivery or preference side effects and preserves E6-B reminder eligibility', function () {
    Mail::fake();
    Notification::fake();
    Queue::fake();

    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();
    $donation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 50000,
        'order_id' => 'DON-NO-SIDE-E6C',
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    $webhookPayload = e6c_webhookPayload([
        'order_id' => $donation->order_id,
        'gross_amount' => '50000.00',
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->postJson(route('midtrans.webhook'), $webhookPayload)->assertOk();

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    // Ensure query log capture is non-vacuous and permit only expected notification_dispatches ledger SQL
    expect(count($queries))->toBeGreaterThan(0);
    $dispatchSqlCount = 0;
    foreach ($queries as $q) {
        $upper = strtoupper($q['query']);
        expect($upper)->not->toContain('NOTIFICATION_PREFERENCES');
        expect($upper)->not->toMatch('/\bJOBS\b/');
        if (str_contains($upper, 'NOTIFICATION_DISPATCHES')) {
            $dispatchSqlCount++;
            expect($upper)->toMatch('/^(INSERT IGNORE INTO|UPDATE)\s+`?NOTIFICATION_DISPATCHES`?\b/');
        }
    }
    expect($dispatchSqlCount)->toBe(2);

    $donation->refresh();
    $campaign->refresh();
    expect($donation->status)->toBe('terverifikasi');
    expect((float) $campaign->terkumpul_nominal)->toBe(50000.0);
    expect($events)->toHaveCount(1);

    $event = $events[0];
    $expectedEventKey = DonationPaymentVerified::buildEventKey($donation->id);
    expect($event->eventKey)->toBe($expectedEventKey);

    $dispatchRows = DB::table('notification_dispatches')
        ->where('identity', $expectedEventKey)
        ->get();
    expect($dispatchRows)->toHaveCount(1);
    expect(DB::table('notification_dispatches')->count())->toBe(1);
    expect(DB::table('notification_preferences')->where('user_id', $donor->id)->count())->toBe(0);

    $dispatchRow = $dispatchRows->first();
    expect($dispatchRow->type)->toBe('payment_confirmation');
    expect((int) $dispatchRow->user_id)->toBe($donor->id);
    expect($dispatchRow->status)->toBe('pending');
    expect((int) $dispatchRow->queue_attempts)->toBe(1);
    $decodedPayload = json_decode((string) $dispatchRow->payload, true, 512, JSON_THROW_ON_ERROR);
    $expectedPayload = $event->toPayload();
    ksort($decodedPayload);
    ksort($expectedPayload);
    expect($decodedPayload)->toBe($expectedPayload);

    Queue::assertPushed(SendWeCareNotification::class, 1);
    Queue::assertPushedOn(
        'notifications',
        SendWeCareNotification::class,
        fn (SendWeCareNotification $job): bool => $job->identity === $expectedEventKey
    );
    expect(Queue::pushedJobs())->toHaveCount(1);

    Http::assertNothingSent();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();

    // Duplicate webhook must remain strictly idempotent across financial credit, event, ledger, and queue
    $this->postJson(route('midtrans.webhook'), $webhookPayload)->assertOk();
    $campaign->refresh();
    expect((float) $campaign->terkumpul_nominal)->toBe(50000.0);
    expect($events)->toHaveCount(1);
    expect(DB::table('notification_dispatches')->where('identity', $expectedEventKey)->count())->toBe(1);
    Queue::assertPushed(SendWeCareNotification::class, 1);
    expect(Queue::pushedJobs())->toHaveCount(1);

    // Verify E6-B RecurringReminderEligibilityService remains completely unaffected
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $targetUtc = '2026-12-06T08:55:51Z';
    $sub = e6c_createSubscription($donor, $campaign, [
        'next_execution_at' => Carbon::parse($targetUtc, 'UTC'),
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $targetUtc,
                'freshness' => 'fresh',
            ],
        ],
    ]);
    $eval = app(RecurringReminderEligibilityService::class)->evaluate($sub, $evalTime);
    expect($eval['eligible'])->toBeTrue();
    expect($eval['target_execution_utc'])->toBe($targetUtc);
});

// ============================================================
// GROUP K — E6-D.1 PUBLISHER RESOLUTION FAILURE ISOLATION (C-01)
// ============================================================

test('Group K: isolates actual Laravel container resolution failure across all 5 authoritative branches and preserves duplicate safety', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    $recoverOrderId = 'DON-K-REC-' . Str::random(5);
    $delayedOrderId = 'INIT-SUB-K-3DS-' . Str::random(5);
    $cycleOrderId = 'SUB-ORD-K-CYC-' . Str::random(5);

    $preexistingSub = e6c_createSubscription($donor, $campaign, [
        'nominal' => 25000,
        'frequency' => 'bulanan',
    ]);

    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$recoverOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $recoverOrderId,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '15000.00',
            'currency' => 'IDR',
        ], 200),
        'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '200',
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
            'saved_token_id' => 'TEST_ONLY_SAVED_K_C',
            'gross_amount' => '20000.00',
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$delayedOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $delayedOrderId,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'saved_token_id' => 'TEST_ONLY_SAVED_K_D',
            'gross_amount' => '30000.00',
            'currency' => 'IDR',
        ], 200),
        'https://api.sandbox.midtrans.com/v1/subscriptions' => Http::sequence()
            ->push([
                'id' => 'sub-k-branch-c',
                'name' => 'SUB-K-BRANCH-C',
                'amount' => '20000',
                'currency' => 'IDR',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-01-01 12:00:00'],
            ], 200)
            ->push([
                'id' => 'sub-k-branch-d',
                'name' => 'SUB-K-BRANCH-D',
                'amount' => '30000',
                'currency' => 'IDR',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => '2026-12-10 12:00:00'],
            ], 200),
        "https://api.sandbox.midtrans.com/v1/subscriptions/{$preexistingSub->subscription_id}" => Http::response([
            'id' => $preexistingSub->subscription_id,
            'amount' => '25000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'status' => 'active',
            'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-02-01 12:00:00'],
            'transaction_ids' => [$cycleOrderId],
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$cycleOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $cycleOrderId,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '25000.00',
            'currency' => 'IDR',
        ], 200),
    ]);

    $resolutionAttempts = 0;

    try {
        app()->bind(DonationPaymentVerifiedPublisher::class, function () use (&$resolutionAttempts) {
            $resolutionAttempts++;
            throw new \RuntimeException('Simulated container binding failure TEST_SECRET_MARKER_K');
        });

        // Branch A: ordinary one-time settlement webhook (10,000)
        $branchA = Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'jenis' => 'uang',
            'nominal' => 10000,
            'order_id' => 'DON-K-A-' . Str::random(5),
            'idempotency_key' => Str::uuid()->toString(),
            'status' => 'menunggu_pembayaran',
        ]);
        $respA = $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
            'order_id' => $branchA->order_id,
            'gross_amount' => '10000.00',
        ]))->assertOk();
        expect($respA->json('result'))->toBe('processed');
        expect($resolutionAttempts)->toBe(1);
        expect($branchA->fresh()->status)->toBe('terverifikasi');
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(10000);
        expect($events)->toHaveCount(0);

        // Branch B: out-of-order recovery from gagal -> terverifikasi (15,000 -> total 25,000)
        $branchB = Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'jenis' => 'uang',
            'nominal' => 15000,
            'order_id' => $recoverOrderId,
            'idempotency_key' => Str::uuid()->toString(),
            'status' => 'gagal',
            'payment_status_detail' => 'payment_expire',
        ]);
        $respB = $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
            'order_id' => $branchB->order_id,
            'gross_amount' => '15000.00',
        ]))->assertOk();
        expect($respB->json('result'))->toBe('recovered_settlement');
        expect($resolutionAttempts)->toBe(2);
        expect($branchB->fresh()->status)->toBe('terverifikasi');
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(25000);
        expect($events)->toHaveCount(0);

        // Branch C: synchronous initial recurring card charge (20,000 -> total 45,000) + subscription activation preserved
        $respC = $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
            'nominal' => 20000,
            'is_recurring' => '1',
            'frequency' => 'bulanan',
            'payment_type' => 'credit_card',
            'payment_token' => 'TEST_ONLY_RAW_TOKEN_K_C',
            'recurring_consent' => 'accepted',
        ])->assertStatus(201);
        expect($respC->json('success'))->toBeTrue();
        expect($respC->json('subscription_id'))->toBe('sub-k-branch-c');
        expect($respC->json('status'))->toBe('active');
        expect($resolutionAttempts)->toBe(3);
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(45000);
        expect(Subscription::where('subscription_id', 'sub-k-branch-c')->where('status', 'active')->exists())->toBeTrue();
        expect($events)->toHaveCount(0);

        // Branch D: delayed 3DS verifyActivation() (30,000 -> total 75,000) + subscription activation preserved
        $branchD = Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'jenis' => 'uang',
            'nominal' => 30000,
            'is_recurring' => false,
            'frequency' => 'mingguan',
            'order_id' => $delayedOrderId,
            'idempotency_key' => 'init_e6d1_k_3ds_' . Str::random(5),
            'status' => 'menunggu_pembayaran',
            'payment_status_detail' => 'awaiting_3ds',
        ]);
        $respD = $this->actingAs($donor)->postJson(route('donatur.donasi.verify-activation', $branchD->order_id))
            ->assertOk();
        expect($respD->json('success'))->toBeTrue();
        expect($respD->json('subscription_id'))->toBe('sub-k-branch-d');
        expect($respD->json('status'))->toBe('active');
        expect($resolutionAttempts)->toBe(4);
        expect($branchD->fresh()->status)->toBe('terverifikasi');
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(75000);
        expect(Subscription::where('subscription_id', 'sub-k-branch-d')->where('status', 'active')->exists())->toBeTrue();
        expect($events)->toHaveCount(0);

        // Branch E: genuine scheduled recurring cycle webhook (25,000 -> total 100,000) + lifecycle sync & guard release preserved
        $respE = $this->postJson(route('midtrans.webhook.subscription'), [
            'event_name' => 'subscription.charge',
            'subscription' => ['id' => $preexistingSub->subscription_id],
            'transaction' => [
                'order_id' => $cycleOrderId,
                'transaction_status' => 'settlement',
                'status_code' => '200',
                'gross_amount' => '25000.00',
                'fraud_status' => 'accept',
                'signature_key' => e6c_makeSig($cycleOrderId, '200', '25000.00'),
            ],
        ])->assertOk();
        expect($respE->json('message'))->toBe('OK');
        expect($resolutionAttempts)->toBe(5);
        expect(Donation::where('order_id', $cycleOrderId)->where('status', 'terverifikasi')->count())->toBe(1);
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(100000);
        expect($preexistingSub->fresh()->operation_guard_owner)->toBeNull();
        expect($preexistingSub->fresh()->next_execution_at?->utc()->format('Y-m-d\TH:i:s\Z'))->toBe('2027-02-01T05:00:00Z');
        expect($events)->toHaveCount(0);

        // Restore normal publisher binding before duplicate webhook verification to prove duplicate safety holds even afterward
        app()->offsetUnset(DonationPaymentVerifiedPublisher::class);

        $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
            'order_id' => $branchA->order_id,
            'gross_amount' => '10000.00',
        ]))->assertOk();

        $this->postJson(route('midtrans.webhook.subscription'), [
            'event_name' => 'subscription.charge',
            'subscription' => ['id' => $preexistingSub->subscription_id],
            'transaction' => [
                'order_id' => $cycleOrderId,
                'transaction_status' => 'settlement',
                'status_code' => '200',
                'gross_amount' => '25000.00',
                'fraud_status' => 'accept',
                'signature_key' => e6c_makeSig($cycleOrderId, '200', '25000.00'),
            ],
        ])->assertOk();

        expect(Donation::where('order_id', $branchA->order_id)->count())->toBe(1);
        expect(Donation::where('order_id', $cycleOrderId)->count())->toBe(1);
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(100000);
        expect(Subscription::where('user_id', $donor->id)->count())->toBe(3);
        expect($events)->toHaveCount(0);
    } finally {
        app()->offsetUnset(DonationPaymentVerifiedPublisher::class);
    }
});

// ============================================================
// GROUP L — E6-D.1 ACTUAL LOGGING SINK FAILURE & SANITIZATION (C-02)
// ============================================================

test('Group L: isolates actual production Log::warning sink failure under resolution and dispatch errors while sanitizing ordinary diagnostics', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();
    $originalLogger = Log::getFacadeRoot();

    try {
        // Case L1: Publisher container resolution fails AND production Log::warning() throws
        $resolutionAttemptsL1 = 0;
        $logWarningAttemptsL1 = 0;
        $capturedStageL1 = null;

        app()->bind(DonationPaymentVerifiedPublisher::class, function () use (&$resolutionAttemptsL1) {
            $resolutionAttemptsL1++;
            throw new \RuntimeException('Container outage L1 TEST_SECRET_MARKER_L1');
        });

        Log::swap(e6c_makeScopedLoggerDecorator(
            $originalLogger,
            function (string $message, array $context, mixed $delegate) use (&$logWarningAttemptsL1, &$capturedStageL1) {
                if ($message === 'DonationPaymentVerified publication isolated after failure') {
                    $logWarningAttemptsL1++;
                    $capturedStageL1 = $context['failure_stage'] ?? null;
                    throw new \RuntimeException('Actual Log::warning sink outage L1');
                }

                return $delegate->warning($message, $context);
            }
        ));

        $dL1 = Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'jenis' => 'uang',
            'nominal' => 12000,
            'order_id' => 'DON-L1-' . Str::random(5),
            'idempotency_key' => Str::uuid()->toString(),
            'status' => 'menunggu_pembayaran',
        ]);

        $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
            'order_id' => $dL1->order_id,
            'gross_amount' => '12000.00',
        ]))->assertOk();

        expect($resolutionAttemptsL1)->toBe(1);
        expect($logWarningAttemptsL1)->toBe(1);
        expect($capturedStageL1)->toBe(DonationPaymentVerifiedPublisher::STAGE_PUBLISHER_RESOLUTION);
        expect($dL1->fresh()->status)->toBe('terverifikasi');
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(12000);

        // Restore real logger & publisher before Case L2
        Log::swap($originalLogger);
        app()->offsetUnset(DonationPaymentVerifiedPublisher::class);

        // Case L2: Normal publisher resolves, post-commit listener throws, AND production Log::warning() throws
        $listenerAttemptsL2 = 0;
        $logWarningAttemptsL2 = 0;
        $capturedStageL2 = null;

        $subL2 = e6c_createSubscription($donor, $campaign, ['nominal' => 18000, 'frequency' => 'mingguan']);
        $ordL2 = 'SUB-ORD-L2-' . Str::random(5);
        Http::fake([
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subL2->subscription_id}" => Http::response([
                'id' => $subL2->subscription_id,
                'amount' => '18000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => '2026-12-15 12:00:00'],
                'transaction_ids' => [$ordL2],
            ], 200),
            "https://api.sandbox.midtrans.com/v2/{$ordL2}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $ordL2,
                'transaction_status' => 'settlement',
                'fraud_status' => 'accept',
                'gross_amount' => '18000.00',
                'currency' => 'IDR',
            ], 200),
        ]);

        Event::listen(DonationPaymentVerified::class, function () use (&$listenerAttemptsL2): void {
            $listenerAttemptsL2++;
            throw new \RuntimeException('Post-commit listener outage L2 TEST_SECRET_MARKER_L2');
        });

        Log::swap(e6c_makeScopedLoggerDecorator(
            $originalLogger,
            function (string $message, array $context, mixed $delegate) use (&$logWarningAttemptsL2, &$capturedStageL2) {
                if ($message === 'DonationPaymentVerified publication isolated after failure') {
                    $logWarningAttemptsL2++;
                    $capturedStageL2 = $context['failure_stage'] ?? null;
                    throw new \RuntimeException('Actual Log::warning sink outage L2');
                }

                return $delegate->warning($message, $context);
            }
        ));

        $this->postJson(route('midtrans.webhook.subscription'), [
            'event_name' => 'subscription.charge',
            'subscription' => ['id' => $subL2->subscription_id],
            'transaction' => [
                'order_id' => $ordL2,
                'transaction_status' => 'settlement',
                'status_code' => '200',
                'gross_amount' => '18000.00',
                'fraud_status' => 'accept',
                'signature_key' => e6c_makeSig($ordL2, '200', '18000.00'),
            ],
        ])->assertOk();

        expect($listenerAttemptsL2)->toBe(1);
        expect($logWarningAttemptsL2)->toBe(1);
        expect($capturedStageL2)->toBe(DonationPaymentVerifiedPublisher::STAGE_AFTER_COMMIT_DISPATCH);
        expect(Donation::where('order_id', $ordL2)->where('status', 'terverifikasi')->exists())->toBeTrue();
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(30000);
        expect($subL2->fresh()->operation_guard_owner)->toBeNull();

        // Restore before Case L3
        Log::swap($originalLogger);
        Event::forget(DonationPaymentVerified::class);

        // Case L3: Ordinary working diagnostic log captures sanitized context and strips synthetic secret marker
        $capturedContextsL3 = [];
        Log::swap(e6c_makeScopedLoggerDecorator(
            $originalLogger,
            function (string $message, array $context, mixed $delegate) use (&$capturedContextsL3) {
                if ($message === 'DonationPaymentVerified publication isolated after failure') {
                    $capturedContextsL3[] = $context;
                }

                return $delegate->warning($message, $context);
            }
        ));

        app()->bind(DonationPaymentVerifiedPublisher::class, function () {
            throw new \RuntimeException('Sensitive inner details TEST_SECRET_DO_NOT_LOG_999');
        });

        $dL3 = Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donor->id,
            'jenis' => 'uang',
            'is_recurring' => false,
            'frequency' => null,
            'nominal' => 15000,
            'order_id' => 'DON-L3-' . Str::random(5),
            'idempotency_key' => Str::uuid()->toString(),
            'status' => 'menunggu_pembayaran',
        ]);

        $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
            'order_id' => $dL3->order_id,
            'gross_amount' => '15000.00',
        ]))->assertOk();

        expect($capturedContextsL3)->toHaveCount(1);
        expect($capturedContextsL3[0])->toBe([
            'event_type' => DonationPaymentVerified::EVENT_TYPE,
            'local_donation_id' => $dL3->id,
            'payment_kind' => null,
            'failure_stage' => DonationPaymentVerifiedPublisher::STAGE_PUBLISHER_RESOLUTION,
            'error_class' => \RuntimeException::class,
        ]);
        expect(json_encode($capturedContextsL3[0]))->not->toContain('TEST_SECRET_DO_NOT_LOG_999');
    } finally {
        Log::swap($originalLogger);
        app()->offsetUnset(DonationPaymentVerifiedPublisher::class);
        Event::forget(DonationPaymentVerified::class);
    }
});

// ============================================================
// GROUP M — GENUINE FINANCIAL FAILURES REMAIN UNSUPPRESSED
// ============================================================

test('Group M: preserves unsuppressed genuine financial failure propagation across persistence, campaign recalculation, and enclosing rollback', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    // 1. Campaign recalculation exception still propagates and rolls back the financial transaction
    $recalcDonation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 22000,
        'order_id' => 'DON-M-RECALC-' . Str::random(5),
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);
    $throwingProgress = new class extends CampaignProgressService {
        public function recalculate(Campaign $campaign): int
        {
            throw new \RuntimeException('Simulated financial campaign recalculate failure M1');
        }
    };

    expect(fn () => app(MidtransPaymentService::class)->processTransactionTransition(
        $recalcDonation,
        'settlement',
        'accept',
        '22000.00',
        $throwingProgress
    ))->toThrow(\RuntimeException::class, 'Simulated financial campaign recalculate failure M1');
    expect($recalcDonation->fresh()->status)->toBe('menunggu_pembayaran');
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(0);
    expect($events)->toHaveCount(0);

    // 2. Donation persistence failure still propagates and rolls back cleanly
    $persistOrderId = 'DON-M-PERSIST-' . Str::random(5);
    $persistDonation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 33000,
        'order_id' => $persistOrderId,
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);

    $guardedOrderId = $persistOrderId;
    Donation::updating(function (Donation $model) use (&$guardedOrderId): void {
        if ($guardedOrderId !== null && $model->order_id === $guardedOrderId) {
            throw new \RuntimeException('Simulated financial donation persistence failure M2');
        }
    });

    try {
        expect(fn () => app(MidtransPaymentService::class)->processTransactionTransition(
            $persistDonation,
            'settlement',
            'accept',
            '33000.00',
            app(CampaignProgressService::class)
        ))->toThrow(\RuntimeException::class, 'Simulated financial donation persistence failure M2');
    } finally {
        $guardedOrderId = null;
    }

    expect($persistDonation->fresh()->status)->toBe('menunggu_pembayaran');
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(0);
    expect($events)->toHaveCount(0);

    // 3. Enclosing transaction rollback after verified transition discards financial changes and emits zero events
    try {
        DB::transaction(function () use ($persistDonation): void {
            app(MidtransPaymentService::class)->processTransactionTransition(
                $persistDonation,
                'settlement',
                'accept',
                '33000.00',
                app(CampaignProgressService::class)
            );
            throw new \RuntimeException('Simulated enclosing transaction rollback M3');
        });
    } catch (\RuntimeException $e) {
        expect($e->getMessage())->toBe('Simulated enclosing transaction rollback M3');
    }

    expect($persistDonation->fresh()->status)->toBe('menunggu_pembayaran');
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(0);
    expect($events)->toHaveCount(0);
});

// ============================================================
// GROUP N — SUCCESSFUL EVENT PUBLICATION REGRESSION VIA SAFE ENTRY
// ============================================================

test('Group N: publishes expected DonationPaymentVerified events via safelyRegisterAfterCommit across one_time, recurring_initial, recurring_cycle, and recovery with unchanged contract', function () {
    $donor = e6c_createDonor();
    $campaign = e6c_createCampaign();

    $events = [];
    Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
        $events[] = $e;
    });

    $recoverOrderId = 'DON-N-REC-' . Str::random(5);
    $cycleOrderId = 'SUB-ORD-N-CYC-' . Str::random(5);

    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$recoverOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $recoverOrderId,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '15000.00',
            'currency' => 'IDR',
        ], 200),
        'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '200',
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
            'saved_token_id' => 'TEST_ONLY_SAVED_N',
            'gross_amount' => '20000.00',
        ], 200),
        'https://api.sandbox.midtrans.com/v1/subscriptions' => Http::response([
            'id' => 'sub-n-ok-1',
            'name' => 'SUB-N-OK-1',
            'amount' => '20000',
            'currency' => 'IDR',
            'status' => 'active',
            'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-01-01 12:00:00'],
        ], 200),
        'https://api.sandbox.midtrans.com/v1/subscriptions/sub-n-ok-1' => Http::response([
            'id' => 'sub-n-ok-1',
            'amount' => '20000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'status' => 'active',
            'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2027-02-01 12:00:00'],
            'transaction_ids' => [$cycleOrderId],
        ], 200),
        "https://api.sandbox.midtrans.com/v2/{$cycleOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $cycleOrderId,
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => '20000.00',
            'currency' => 'IDR',
        ], 200),
    ]);

    // 1. One-time settlement with explicit UTC verification timestamp
    Carbon::setTestNow(Carbon::parse('2026-12-01T16:00:00Z'));
    $oneTime = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'order_id' => 'DON-N-ONE-' . Str::random(5),
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'menunggu_pembayaran',
    ]);
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $oneTime->order_id,
        'gross_amount' => '10000.00',
    ]))->assertOk();

    // 2. Sync recurring initial charge
    Carbon::setTestNow(Carbon::parse('2026-12-01T16:05:00Z'));
    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 20000,
        'is_recurring' => '1',
        'frequency' => 'bulanan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_RAW_N',
        'recurring_consent' => 'accepted',
    ])->assertStatus(201);

    // 3. Scheduled recurring cycle
    Carbon::setTestNow(Carbon::parse('2026-12-01T16:10:00Z'));
    $this->postJson(route('midtrans.webhook.subscription'), [
        'event_name' => 'subscription.charge',
        'subscription' => ['id' => 'sub-n-ok-1'],
        'transaction' => [
            'order_id' => $cycleOrderId,
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '20000.00',
            'fraud_status' => 'accept',
            'signature_key' => e6c_makeSig($cycleOrderId, '200', '20000.00'),
        ],
    ])->assertOk();

    // 4. Out-of-order recovery
    Carbon::setTestNow(Carbon::parse('2026-12-01T16:15:00Z'));
    $recovered = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 15000,
        'order_id' => $recoverOrderId,
        'idempotency_key' => Str::uuid()->toString(),
        'status' => 'gagal',
        'payment_status_detail' => 'payment_expire',
    ]);
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $recovered->order_id,
        'gross_amount' => '15000.00',
    ]))->assertOk();

    expect($events)->toHaveCount(4);

    expect($events[0]->toPayload())->toBe([
        'event_type' => 'donation.payment_verified',
        'event_key' => 'donation-payment-verified:' . $oneTime->id,
        'donation_id' => $oneTime->id,
        'donor_id' => $donor->id,
        'campaign_id' => $campaign->id,
        'payment_kind' => 'one_time',
        'amount_idr' => 10000,
        'currency' => 'IDR',
        'frequency' => null,
        'verified_at_utc' => '2026-12-01T16:00:00Z',
    ]);
    expect($events[1]->paymentKind)->toBe('recurring_initial');
    expect($events[1]->frequency)->toBe('bulanan');
    expect($events[1]->verifiedAtUtc)->toBe('2026-12-01T16:05:00Z');

    expect($events[2]->paymentKind)->toBe('recurring_cycle');
    expect($events[2]->amountIdr)->toBe(20000);
    expect($events[2]->verifiedAtUtc)->toBe('2026-12-01T16:10:00Z');

    expect($events[3]->paymentKind)->toBe('one_time');
    expect($events[3]->donationId)->toBe($recovered->id);
    expect($events[3]->verifiedAtUtc)->toBe('2026-12-01T16:15:00Z');

    // Duplicate webhook later does NOT emit duplicate event even when clock advances
    Carbon::setTestNow(Carbon::parse('2026-12-01T16:30:00Z'));
    $this->postJson(route('midtrans.webhook'), e6c_webhookPayload([
        'order_id' => $oneTime->order_id,
        'gross_amount' => '10000.00',
    ]))->assertOk();
    expect($events)->toHaveCount(4);
    expect($events[0]->verifiedAtUtc)->toBe('2026-12-01T16:00:00Z');
});
