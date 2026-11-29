<?php

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MidtransPaymentService;
use App\Services\SubscriptionManagementService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $dbName = config('database.connections.mysql.database');
    if ($dbName !== 'wecare_testing') {
        throw new \RuntimeException("SAFETY VIOLATION: Tests must run on wecare_testing, currently on {$dbName}");
    }

    $tzRow = DB::selectOne('SELECT @@session.time_zone AS stz');
    if (($tzRow->stz ?? null) !== '+00:00') {
        throw new \RuntimeException('SAFETY VIOLATION: MySQL session time_zone must be +00:00.');
    }

    Config::set('services.midtrans.server_key', 'TEST_ONLY_SERVER_KEY_SYNC');
    Config::set('services.midtrans.client_key', 'TEST_ONLY_CLIENT_KEY_SYNC');
    Config::set('services.midtrans.signature_secret_key', 'TEST_ONLY_SIG_KEY_SYNC');
    Config::set('services.midtrans.is_production', false);
    Config::set('services.midtrans.status_api_url', 'https://api.sandbox.midtrans.com/v2');
    Config::set('services.midtrans.subscription_api_url', 'https://api.sandbox.midtrans.com/v1/subscriptions');

    Http::preventStrayRequests();
});

function makeSyncSignature(string $orderId, string $statusCode, string $grossAmount): string
{
    return hash('sha512', $orderId . $statusCode . $grossAmount . config('services.midtrans.signature_secret_key'));
}

function createSyncFixture(array $subOverrides = []): array
{
    static $seq = 0;
    $seq++;

    $donatur = User::factory()->donatur()->create();
    $penerima = User::factory()->penerima()->create();

    $campaign = Campaign::create([
        'user_id' => $penerima->id,
        'judul' => 'Campaign Lifecycle Sync #' . $seq,
        'slug' => 'campaign-lifecycle-sync-' . $seq . '-' . Str::lower(Str::random(4)),
        'deskripsi' => 'Fixture deterministik sinkronisasi lifecycle E5.6-D',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 1000000,
        'terkumpul_nominal' => 10000,
        'urgensi' => 'biasa',
        'tanggal_mulai' => '2026-11-28',
        'tanggal_selesai' => '2026-12-31',
        'status' => 'aktif',
    ]);

    $subId = $subOverrides['subscription_id'] ?? ('sub-sync-' . $seq . '-' . Str::lower(Str::random(6)));

    $subscription = Subscription::create(array_merge([
        'subscription_id' => $subId,
        'user_id' => $donatur->id,
        'campaign_id' => $campaign->id,
        'nominal' => 10000,
        'frequency' => 'mingguan',
        'interval' => 1,
        'interval_unit' => 'week',
        'payment_type' => 'credit_card',
        'token' => 'test-only-saved-token-' . $seq,
        'status' => 'active',
        'management_state' => null,
        'is_anonim' => false,
        'idempotency_key' => 'idem-sync-' . $seq,
        'next_execution_at' => '2026-11-29 08:55:51',
        'metadata' => [
            'token_status' => 'verified_saved_token',
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => '2026-11-29T08:55:51Z',
                'freshness' => 'fresh',
                'timezone_resolution' => 'midtrans_subscription_gmt7_contract',
                'assumed_offset' => '+07:00',
                'source_context' => 'midtrans_subscription_create',
                'last_refresh_status' => 'provider_confirmed',
                'synced_at' => '2026-11-29T08:35:51Z',
            ],
            'e56_sandbox_override' => [
                'mode' => 'accelerated_20m_sandbox_test',
                'overall_contract_status' => 'confirmed',
                'requested_start_time_utc' => '2026-11-29T08:55:51Z',
                'provider_next_execution_utc' => '2026-11-29T08:55:51Z',
                'requested_schedule_max_interval' => 0,
                'provider_schedule_max_interval_raw' => 0,
                'requested_retry_max_interval' => 0,
                'provider_retry_max_interval_raw' => 0,
            ],
        ],
    ], $subOverrides));

    return compact('donatur', 'penerima', 'campaign', 'subscription');
}

function buildRecurringChargeWebhookPayload(Subscription $sub, string $orderId, string $txId, string $grossAmount = '10000.00'): array
{
    $sig = makeSyncSignature($orderId, '200', $grossAmount);

    return [
        'event_name' => 'subscription.charge',
        'subscription' => [
            'id' => $sub->subscription_id,
            'amount' => (string) (int) $sub->nominal,
            'currency' => 'IDR',
            'payment_type' => $sub->payment_type,
        ],
        'transaction' => [
            'transaction_id' => $txId,
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
            'currency' => 'IDR',
            'signature_key' => $sig,
        ],
    ];
}

// ============================================================
// GROUP A — ACTIVE SCHEDULE REFRESH
// ============================================================

test('Group A: verified recurring charge refreshes active weekly and monthly schedules with timezone parity and exact UTC epochs', function () {
    $cases = [
        'weekly_gmt7_offset_free' => [
            'frequency' => 'mingguan',
            'interval_unit' => 'week',
            'provider_next' => '2026-12-06 16:00:00',
            'expected_utc' => '2026-12-06T09:00:00Z',
            'expected_epoch' => 1796547600,
            'expected_resolution' => 'midtrans_subscription_gmt7_contract',
        ],
        'weekly_explicit_plus0700' => [
            'frequency' => 'mingguan',
            'interval_unit' => 'week',
            'provider_next' => '2026-12-06 16:00:00 +0700',
            'expected_utc' => '2026-12-06T09:00:00Z',
            'expected_epoch' => 1796547600,
            'expected_resolution' => 'explicit_offset',
        ],
        'weekly_explicit_zulu' => [
            'frequency' => 'mingguan',
            'interval_unit' => 'week',
            'provider_next' => '2026-12-06T09:00:00Z',
            'expected_utc' => '2026-12-06T09:00:00Z',
            'expected_epoch' => 1796547600,
            'expected_resolution' => 'explicit_offset',
        ],
        'monthly_explicit_plus0800' => [
            'frequency' => 'bulanan',
            'interval_unit' => 'month',
            'provider_next' => '2026-12-29 17:00:00 +0800',
            'expected_utc' => '2026-12-29T09:00:00Z',
            'expected_epoch' => 1798534800,
            'expected_resolution' => 'explicit_offset',
        ],
    ];

    Carbon::setTestNow(Carbon::parse('2026-11-29 08:55:55', 'UTC'));
    try {
        foreach ($cases as $label => $case) {
            ['campaign' => $campaign, 'subscription' => $sub] = createSyncFixture([
                'frequency' => $case['frequency'],
                'interval_unit' => $case['interval_unit'],
                'nominal' => 25000,
            ]);

            $orderId = 'SUB-A-' . strtoupper($label);
            $txId = 'tx-uuid-a-' . $label;

            $subGetCalls = 0;
            Http::fake([
                "https://api.sandbox.midtrans.com/v2/{$orderId}/status" => Http::response([
                    'status_code' => '200',
                    'order_id' => $orderId,
                    'transaction_id' => $txId,
                    'transaction_status' => 'settlement',
                    'gross_amount' => '25000.00',
                    'currency' => 'IDR',
                ], 200),
                "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => function () use (&$subGetCalls, $sub, $case, $txId) {
                    $subGetCalls++;
                    return Http::response([
                        'id' => $sub->subscription_id,
                        'status' => 'active',
                        'amount' => '25000',
                        'currency' => 'IDR',
                        'payment_type' => 'credit_card',
                        'schedule' => [
                            'interval' => 1,
                            'interval_unit' => $case['interval_unit'],
                            'current_interval' => 1,
                            'max_interval' => 12,
                            'next_execution_at' => $case['provider_next'],
                        ],
                        'transaction_ids' => [$txId],
                    ], 200);
                },
            ]);

            $this->postJson(
                route('midtrans.webhook.subscription'),
                buildRecurringChargeWebhookPayload($sub, $orderId, $txId, '25000.00')
            )->assertOk()->assertJson(['message' => 'OK']);

            expect($subGetCalls)->toBe(1);

            $fresh = $sub->fresh();
            expect($fresh->status)->toBe('active');
            expect($fresh->next_execution_at?->toIso8601ZuluString())->toBe($case['expected_utc']);
            expect($fresh->metadata['schedule']['next_execution_source'] ?? null)->toBe('provider_confirmed');
            expect($fresh->metadata['schedule']['next_execution_utc'] ?? null)->toBe($case['expected_utc']);
            expect($fresh->metadata['schedule']['freshness'] ?? null)->toBe('fresh');
            expect($fresh->metadata['schedule']['source_context'] ?? null)->toBe('midtrans_subscription_get');
            expect($fresh->metadata['schedule']['timezone_resolution'] ?? null)->toBe($case['expected_resolution']);
            expect($fresh->operation_guard_at)->toBeNull();
            expect($fresh->operation_guard_owner)->toBeNull();

            $row = DB::selectOne('SELECT UNIX_TIMESTAMP(next_execution_at) AS ne_u FROM subscriptions WHERE id = ?', [$sub->id]);
            expect((int) $row->ne_u)->toBe($case['expected_epoch']);

            expect(Donation::where('order_id', $orderId)->where('is_recurring', true)->count())->toBe(1);
            expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(25000);
            Http::assertNotSent(fn ($req) => $req->method() !== 'GET');
        }
    } finally {
        Carbon::setTestNow();
    }
});

test('Group A: missing or malformed active schedule preserves provenance as stale_preserved and past timestamp stays non-displayable', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'UTC'));
    try {
        // 1. Missing schedule / missing next_execution_at / malformed timestamp
        $invalidPayloads = [
            'missing_schedule' => null,
            'missing_next_execution' => ['interval' => 1, 'interval_unit' => 'week'],
            'malformed_timestamp' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => 'not-a-timestamp'],
        ];

        foreach ($invalidPayloads as $key => $schedPayload) {
            ['donatur' => $donatur, 'subscription' => $sub] = createSyncFixture([
                'next_execution_at' => '2026-12-06 08:55:51',
                'metadata' => [
                    'token_status' => 'verified_saved_token',
                    'schedule' => [
                        'next_execution_source' => 'provider_confirmed',
                        'next_execution_utc' => '2026-12-06T08:55:51Z',
                        'freshness' => 'fresh',
                        'timezone_resolution' => 'midtrans_subscription_gmt7_contract',
                        'assumed_offset' => '+07:00',
                        'source_context' => 'midtrans_subscription_create',
                    ],
                ],
            ]);

            $body = [
                'id' => $sub->subscription_id,
                'status' => 'active',
                'amount' => '10000',
                'currency' => 'IDR',
            ];
            if ($schedPayload !== null) {
                $body['schedule'] = $schedPayload;
            }

            Http::fake([
                "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => Http::response($body, 200),
            ]);

            $res = $this->actingAs($donatur)->postJson(route('donatur.subscriptions.reconcile', $sub));
            if ($schedPayload === null) {
                $res->assertStatus(422);
                expect($sub->fresh()->next_execution_at?->toIso8601ZuluString())->toBe('2026-12-06T08:55:51Z');
                expect($sub->fresh()->metadata['schedule']['freshness'])->toBe('fresh');
                continue;
            }
            $res->assertOk();

            $fresh = $sub->fresh();
            expect($fresh->next_execution_at?->toIso8601ZuluString())->toBe('2026-12-06T08:55:51Z');
            expect($fresh->metadata['schedule']['freshness'])->toBe('stale_preserved');
            expect($fresh->metadata['schedule']['source_context'])->toBe('midtrans_subscription_create');

            $api = $this->actingAs($donatur)->getJson(route('donatur.subscriptions.index'))->assertOk();
            $item = collect($api->json('subscriptions'))->firstWhere('id', $sub->id);
            expect($item['schedule']['status'])->toBe('stale_preserved');
            expect($item['schedule']['is_displayable_upcoming'])->toBeFalse();
            expect($item['schedule']['display_wib'])->toBeNull();
        }

        // 2. Past provider-reported schedule persists exact UTC but NEVER renders as confirmed upcoming charge
        ['donatur' => $donaturPast, 'subscription' => $subPast] = createSyncFixture();
        Http::fake([
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subPast->subscription_id}" => Http::response([
                'id' => $subPast->subscription_id,
                'status' => 'active',
                'amount' => '10000',
                'currency' => 'IDR',
                'schedule' => [
                    'interval' => 1,
                    'interval_unit' => 'week',
                    'next_execution_at' => '2026-11-29 15:55:51', // 08:55:51Z <= 10:00:00Z now
                ],
            ], 200),
        ]);

        $this->actingAs($donaturPast)->postJson(route('donatur.subscriptions.reconcile', $subPast))->assertOk();

        $freshPast = $subPast->fresh();
        expect($freshPast->next_execution_at?->toIso8601ZuluString())->toBe('2026-11-29T08:55:51Z');

        $apiPast = $this->actingAs($donaturPast)->getJson(route('donatur.subscriptions.index'))->assertOk();
        $pastItem = collect($apiPast->json('subscriptions'))->firstWhere('id', $subPast->id);
        expect($pastItem['schedule']['status'])->toBe('past_awaiting_refresh');
        expect($pastItem['schedule']['is_past'])->toBeTrue();
        expect($pastItem['schedule']['is_displayable_upcoming'])->toBeFalse();
        expect($pastItem['schedule']['display_wib'])->toBeNull();
    } finally {
        Carbon::setTestNow();
    }
});

// ============================================================
// GROUP B — VERIFIED NATURAL COMPLETION
// ============================================================

test('Group B: exact E5.6 finite completion contract after verified recurring charge transitions cleanly to completed and preserves contract metadata', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 08:55:55', 'UTC'));
    try {
        ['campaign' => $campaign, 'subscription' => $sub, 'donatur' => $donatur] = createSyncFixture();

        // Seed initial payment only (is_recurring=false)
        Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donatur->id,
            'jenis' => 'uang',
            'nominal' => 10000,
            'is_recurring' => false,
            'frequency' => 'mingguan',
            'order_id' => 'INIT-E56-B-' . $sub->id,
            'subscription_id' => $sub->subscription_id,
            'status' => 'terverifikasi',
            'payment_status_detail' => 'subscription_activated',
        ]);

        $orderId = 'SUB-1-1-e56groupb001';
        $txId = '3eb45abb-9130-4306-ba9c-f60c1cf71b5d';

        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$orderId}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $orderId,
                'transaction_id' => $txId,
                'transaction_status' => 'capture',
                'fraud_status' => 'accept',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => Http::response([
                'id' => $sub->subscription_id,
                'status' => 'inactive',
                'amount' => '10000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => [
                    'interval' => 1,
                    'interval_unit' => 'week',
                    'current_interval' => 1,
                    'max_interval' => 0,
                    'start_time' => '2026-11-29 15:55:51',
                    'previous_execution_at' => '2026-11-29 15:55:51',
                    'next_execution_at' => '2026-12-06 15:55:51',
                ],
                'retry_schedule' => [
                    'interval' => 1,
                    'interval_unit' => 'hour',
                    'max_interval' => 0,
                ],
                'transaction_ids' => [$txId],
            ], 200),
        ]);

        $this->postJson(
            route('midtrans.webhook.subscription'),
            buildRecurringChargeWebhookPayload($sub, $orderId, $txId, '10000.00')
        )->assertOk()->assertJson(['message' => 'OK']);

        $fresh = $sub->fresh();
        expect($fresh->status)->toBe('inactive');
        expect($fresh->management_state)->toBe('completed');
        expect($fresh->next_execution_at)->toBeNull();
        expect($fresh->operation_guard_at)->toBeNull();
        expect($fresh->operation_guard_owner)->toBeNull();

        // Original E5.6 contract & initial schedule provenance MUST be preserved untouched
        expect($fresh->metadata['e56_sandbox_override']['overall_contract_status'] ?? null)->toBe('confirmed');
        expect($fresh->metadata['e56_sandbox_override']['requested_start_time_utc'] ?? null)->toBe('2026-11-29T08:55:51Z');
        expect($fresh->metadata['schedule']['next_execution_utc'] ?? null)->toBe('2026-11-29T08:55:51Z');
        expect(isset($fresh->metadata['cancellation']))->toBeFalse();

        // Lifecycle completion metadata verified
        $lifecycle = $fresh->metadata['lifecycle'] ?? [];
        expect($lifecycle['classification'] ?? null)->toBe('completed');
        expect($lifecycle['reason'] ?? null)->toBe('verified_finite_schedule_completed');
        expect($lifecycle['provider_status'] ?? null)->toBe('inactive');
        expect($lifecycle['source_context'] ?? null)->toBe('midtrans_subscription_get');
        expect($lifecycle['current_interval'] ?? null)->toBe(1);
        expect($lifecycle['max_interval'] ?? null)->toBe(0);
        expect($lifecycle['retry_max_interval'] ?? null)->toBe(0);
        expect($lifecycle['linked_order_id'] ?? null)->toBe($orderId);
        expect($lifecycle['linked_transaction_id'] ?? null)->toBe($txId);
        expect($lifecycle['provider_previous_execution_utc'] ?? null)->toBe('2026-11-29T08:55:51Z');
        expect($lifecycle['provider_reported_next_execution_utc'] ?? null)->toBe('2026-12-06T08:55:51Z');
        expect($lifecycle['verified_at_utc'] ?? null)->toBe('2026-11-29T08:55:55Z');

        // Financial assertions: exactly 1 recurring donation, single campaign credit, zero POST mutations
        expect(Donation::where('subscription_id', $sub->subscription_id)->where('is_recurring', true)->count())->toBe(1);
        expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(20000);
        Http::assertNotSent(fn ($req) => $req->method() !== 'GET');
    } finally {
        Carbon::setTestNow();
    }
});

// ============================================================
// GROUP C — INCOMPLETE OR INVALID LIFECYCLE EVIDENCE
// ============================================================

test('Group C: incomplete, ambiguous, or type-invalid inactive provider evidence never marks subscription completed', function () {
    $invalidContracts = [
        'plain_inactive_no_limits' => fn (array $b) => array_merge($b, [
            'schedule' => ['interval' => 1, 'interval_unit' => 'week'],
        ]),
        'missing_schedule_max_interval' => function (array $b) {
            unset($b['schedule']['max_interval']);
            return $b;
        },
        'explicit_null_max_interval' => fn (array $b) => array_replace_recursive($b, [
            'schedule' => ['max_interval' => null, 'current_interval' => 1],
        ]),
        'bool_false_max_interval' => fn (array $b) => array_replace_recursive($b, [
            'schedule' => ['max_interval' => false, 'current_interval' => 1],
        ]),
        'float_zero_string_max_interval' => fn (array $b) => array_replace_recursive($b, [
            'schedule' => ['max_interval' => '0.0', 'current_interval' => 1],
        ]),
        'plus_zero_max_interval' => fn (array $b) => array_replace_recursive($b, [
            'schedule' => ['max_interval' => '+0', 'current_interval' => 1],
        ]),
        'leading_zero_string_max_interval' => fn (array $b) => array_replace_recursive($b, [
            'schedule' => ['max_interval' => '00', 'current_interval' => 1],
        ]),
        'unsupported_nonzero_finite_contract' => fn (array $b) => array_replace_recursive($b, [
            'schedule' => ['max_interval' => 3, 'current_interval' => 3],
        ]),
        'missing_current_interval' => function (array $b) {
            unset($b['schedule']['current_interval']);
            return $b;
        },
        'zero_current_interval' => fn (array $b) => array_replace_recursive($b, [
            'schedule' => ['current_interval' => 0, 'max_interval' => 0],
        ]),
        'missing_retry_schedule' => function (array $b) {
            unset($b['retry_schedule']);
            return $b;
        },
        'nonzero_retry_max_interval' => fn (array $b) => array_replace_recursive($b, [
            'retry_schedule' => ['max_interval' => 2],
        ]),
        'mismatched_payment_type' => fn (array $b) => array_merge($b, ['payment_type' => 'gopay']),
        'missing_transaction_linkage' => fn (array $b) => array_merge($b, ['transaction_ids' => []]),
        'mismatched_provider_id' => fn (array $b) => array_merge($b, ['id' => 'sub-wrong-id']),
        'mismatched_amount' => fn (array $b) => array_merge($b, ['amount' => '20000']),
        'mismatched_currency' => fn (array $b) => array_merge($b, ['currency' => 'USD']),
        'mismatched_interval_unit' => fn (array $b) => array_replace_recursive($b, ['schedule' => ['interval_unit' => 'month']]),
        'unknown_status' => fn (array $b) => array_merge($b, ['status' => 'expired']),
    ];

    foreach ($invalidContracts as $label => $mutator) {
        ['donatur' => $donatur, 'campaign' => $campaign, 'subscription' => $sub] = createSyncFixture();
        $orderId = 'SUB-C-' . Str::upper(Str::slug($label));
        $txId = 'tx-c-' . $label;

        Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donatur->id,
            'jenis' => 'uang',
            'nominal' => 10000,
            'is_recurring' => true,
            'frequency' => 'mingguan',
            'order_id' => $orderId,
            'subscription_id' => $sub->subscription_id,
            'status' => 'terverifikasi',
            'payment_status_detail' => 'settled',
        ]);

        $baseRemote = [
            'id' => $sub->subscription_id,
            'status' => 'inactive',
            'amount' => '10000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'schedule' => [
                'interval' => 1,
                'interval_unit' => 'week',
                'current_interval' => 1,
                'max_interval' => 0,
            ],
            'retry_schedule' => [
                'interval' => 1,
                'interval_unit' => 'hour',
                'max_interval' => 0,
            ],
            'transaction_ids' => [$orderId],
        ];

        Http::fake([
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => Http::response($mutator($baseRemote), 200),
            "https://api.sandbox.midtrans.com/v2/{$txId}/status" => Http::response(['status_code' => '404'], 404),
        ]);

        $res = $this->actingAs($donatur)->postJson(route('donatur.subscriptions.reconcile', $sub));
        expect($res->status())->toBeIn([409, 422]);

        $fresh = $sub->fresh();
        expect($fresh->status)->toBe('active');
        expect($fresh->management_state)->not->toBe('completed');
        expect(isset($fresh->metadata['lifecycle']))->toBeFalse();
        expect($fresh->operation_guard_at)->toBeNull();
    }

    // Missing verified recurring donation (only initial donation exists) MUST fail completion classification
    ['donatur' => $donaturNoRec, 'campaign' => $campNoRec, 'subscription' => $subNoRec] = createSyncFixture();
    Donation::create([
        'campaign_id' => $campNoRec->id,
        'user_id' => $donaturNoRec->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => 'INIT-NO-REC-01',
        'subscription_id' => $subNoRec->subscription_id,
        'status' => 'terverifikasi',
        'payment_status_detail' => 'subscription_activated',
    ]);

    Http::fake([
        "https://api.sandbox.midtrans.com/v1/subscriptions/{$subNoRec->subscription_id}" => Http::response([
            'id' => $subNoRec->subscription_id,
            'status' => 'inactive',
            'amount' => '10000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'schedule' => [
                'interval' => 1,
                'interval_unit' => 'week',
                'current_interval' => 1,
                'max_interval' => 0,
            ],
            'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
            'transaction_ids' => ['INIT-NO-REC-01'],
        ], 200),
    ]);

    $this->actingAs($donaturNoRec)->postJson(route('donatur.subscriptions.reconcile', $subNoRec))
        ->assertStatus(409);
    expect($subNoRec->fresh()->management_state)->toBeNull();
    expect($subNoRec->fresh()->status)->toBe('active');
});

// ============================================================
// GROUP D — PROTECTED MANAGEMENT STATES & GUARD DISCIPLINE
// ============================================================

test('Group D: webhook post-charge sync respects cancelled, paused, reconciliation, and occupied guard without stealing or regressive writes', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 09:00:00', 'UTC'));
    try {
        // 1. Protected states: cancelled, paused, reconciliation
        $protectedCases = [
            'cancelled' => [
                'status' => 'inactive',
                'management_state' => 'cancelled',
                'metadata' => ['cancellation' => ['provider_confirmed' => true, 'provider_status' => 'inactive', 'confirmed_at' => '2026-11-25T16:39:06+00:00']],
            ],
            'paused' => [
                'status' => 'inactive',
                'management_state' => 'paused',
                'metadata' => ['token_status' => 'verified_saved_token'],
            ],
            'reconciliation' => [
                'status' => 'active',
                'management_state' => 'reconciliation',
                'metadata' => ['last_management_operation' => 'pause', 'management_reconciliation' => 'provider_status_pending'],
            ],
        ];

        foreach ($protectedCases as $label => $attrs) {
            ['subscription' => $sub] = createSyncFixture($attrs);
            $orderId = 'SUB-D-PROT-' . $label;
            $txId = 'tx-d-prot-' . $label;

            $subGets = 0;
            Http::fake([
                "https://api.sandbox.midtrans.com/v2/{$orderId}/status" => Http::response([
                    'status_code' => '200',
                    'order_id' => $orderId,
                    'transaction_id' => $txId,
                    'transaction_status' => 'settlement',
                    'gross_amount' => '10000.00',
                    'currency' => 'IDR',
                ], 200),
                "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => function () use (&$subGets, $sub, $txId) {
                    $subGets++;
                    return Http::response([
                        'id' => $sub->subscription_id,
                        'status' => 'active',
                        'amount' => '10000',
                        'currency' => 'IDR',
                        'payment_type' => 'credit_card',
                        'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => '2026-12-06 15:55:51'],
                        'transaction_ids' => [$txId],
                    ], 200);
                },
            ]);

            $this->postJson(
                route('midtrans.webhook.subscription'),
                buildRecurringChargeWebhookPayload($sub, $orderId, $txId)
            )->assertOk();

            expect($subGets)->toBe(1); // Only linkage check; post-charge sync exited cleanly on protected state!
            $fresh = $sub->fresh();
            expect($fresh->management_state)->toBe($attrs['management_state']);
            expect($fresh->status)->toBe($attrs['status']);
            expect(Donation::where('order_id', $orderId)->where('status', 'terverifikasi')->count())->toBe(1);
        }

        // 2. Occupied operation guard defers sync without stealing or clearing owner
        $otherOwner = Str::uuid()->toString();
        ['subscription' => $subGuarded] = createSyncFixture([
            'operation_guard_at' => Carbon::now('UTC')->subSeconds(15),
            'operation_guard_owner' => $otherOwner,
        ]);
        $guardedOrder = 'SUB-D-GUARDED-01';
        $guardedTx = 'tx-d-guarded-01';

        $guardedGets = 0;
        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$guardedOrder}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $guardedOrder,
                'transaction_id' => $guardedTx,
                'transaction_status' => 'settlement',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subGuarded->subscription_id}" => function () use (&$guardedGets, $subGuarded, $guardedTx) {
                $guardedGets++;
                return Http::response([
                    'id' => $subGuarded->subscription_id,
                    'status' => 'inactive',
                    'amount' => '10000',
                    'currency' => 'IDR',
                    'payment_type' => 'credit_card',
                    'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'current_interval' => 1, 'max_interval' => 0],
                    'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
                    'transaction_ids' => [$guardedTx],
                ], 200);
            },
        ]);

        $this->postJson(
            route('midtrans.webhook.subscription'),
            buildRecurringChargeWebhookPayload($subGuarded, $guardedOrder, $guardedTx)
        )->assertOk();

        expect($guardedGets)->toBe(1);
        $freshGuarded = $subGuarded->fresh();
        expect($freshGuarded->operation_guard_owner)->toBe($otherOwner);
        expect($freshGuarded->status)->toBe('active');
        expect($freshGuarded->management_state)->toBeNull();
        expect(Donation::where('order_id', $guardedOrder)->where('status', 'terverifikasi')->count())->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});

test('Group D: guard ownership loss or concurrent management state transition mid-GET aborts completion write and completed resists active drift', function () {
    // 1. Simulate deterministic guard ownership loss & state mutation mid-GET during reconcile
    ['donatur' => $donatur, 'campaign' => $campaign, 'subscription' => $sub] = createSyncFixture();
    $orderId = 'SUB-D-RACE-01';
    Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donatur->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => true,
        'frequency' => 'mingguan',
        'order_id' => $orderId,
        'subscription_id' => $sub->subscription_id,
        'status' => 'terverifikasi',
    ]);

    Http::fake([
        "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => function () use ($sub) {
            // Intervening management operation wins while GET is in flight
            Subscription::whereKey($sub->id)->update([
                'status' => 'inactive',
                'management_state' => 'paused',
                'operation_guard_owner' => Str::uuid()->toString(),
                'operation_guard_at' => now(),
            ]);

            return Http::response([
                'id' => $sub->subscription_id,
                'status' => 'inactive',
                'amount' => '10000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'current_interval' => 1, 'max_interval' => 0],
                'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
                'transaction_ids' => [$orderId],
            ], 200);
        },
    ]);

    $this->actingAs($donatur)->postJson(route('donatur.subscriptions.reconcile', $sub))
        ->assertStatus(409)
        ->assertJson(['conflict_reason' => 'guard_ownership_lost']);

    $fresh = $sub->fresh();
    expect($fresh->management_state)->toBe('paused');
    expect($fresh->operation_guard_owner)->not->toBeNull();

    // 2. Completed subscription receiving contradictory active response never reactivates
    ['donatur' => $donaturDone, 'subscription' => $subDone] = createSyncFixture([
        'status' => 'inactive',
        'management_state' => 'completed',
        'next_execution_at' => null,
        'metadata' => [
            'lifecycle' => [
                'classification' => 'completed',
                'reason' => 'verified_finite_schedule_completed',
                'provider_status' => 'inactive',
            ],
        ],
    ]);

    Http::fake([
        "https://api.sandbox.midtrans.com/v1/subscriptions/{$subDone->subscription_id}" => Http::response([
            'id' => $subDone->subscription_id,
            'status' => 'active',
            'amount' => '10000',
            'currency' => 'IDR',
            'payment_type' => 'credit_card',
            'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => '2026-12-13 15:55:51'],
        ], 200),
    ]);

    $this->actingAs($donaturDone)->postJson(route('donatur.subscriptions.reconcile', $subDone))
        ->assertStatus(409);

    $freshDone = $subDone->fresh();
    expect($freshDone->status)->toBe('inactive');
    expect($freshDone->management_state)->toBe('completed');
    expect($freshDone->next_execution_at)->toBeNull();
    Http::assertNotSent(fn ($req) => $req->method() !== 'GET');
});

// ============================================================
// GROUP E — FINANCIAL ISOLATION AND IDEMPOTENCY
// ============================================================

test('Group E: financial charge commits cleanly even when post-charge lifecycle persistence fails and duplicates stay ACK-only', function () {
    ['campaign' => $campaign, 'subscription' => $sub] = createSyncFixture();
    $orderId = 'SUB-E-ISO-01';
    $txId = 'tx-e-iso-01';

    // Simulate post-commit lifecycle sync failure (without weakening mandatory financial checks):
    // 1. Complete payload passes financial checks cleanly; inside post-commit sync guard is stolen by another operation!
    $stolenOwner = Str::uuid()->toString();
    $subCall = 0;
    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$orderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $orderId,
            'transaction_id' => $txId,
            'transaction_status' => 'settlement',
            'gross_amount' => '10000.00',
            'currency' => 'IDR',
        ], 200),
        "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => function () use (&$subCall, $sub, $txId, $stolenOwner) {
            $subCall++;
            if ($subCall === 1) {
                // Concurrent management operation takes ownership right as the provider GET executes
                Subscription::whereKey($sub->id)->update([
                    'operation_guard_owner' => $stolenOwner,
                    'operation_guard_at' => now(),
                ]);
            }
            return Http::response([
                'id' => $sub->subscription_id,
                'status' => 'inactive',
                'amount' => '10000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'current_interval' => 1, 'max_interval' => 0],
                'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
                'transaction_ids' => [$txId],
            ], 200);
        },
    ]);

    $this->postJson(
        route('midtrans.webhook.subscription'),
        buildRecurringChargeWebhookPayload($sub, $orderId, $txId)
    )->assertOk()->assertJson(['message' => 'OK']);

    // Financial write preserved despite lifecycle sync deferral/ownership loss!
    expect(Donation::where('order_id', $orderId)->where('status', 'terverifikasi')->count())->toBe(1);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(10000);
    expect($sub->fresh()->status)->toBe('active');
    expect($sub->fresh()->management_state)->toBeNull();
    expect($sub->fresh()->operation_guard_owner)->toBe($stolenOwner); // Did not clear another owner's guard!

    // Clear stolen owner, send duplicate notification -> creates zero extra donations or campaign credit (ACK-only)
    Subscription::whereKey($sub->id)->update(['operation_guard_owner' => null, 'operation_guard_at' => null]);

    $this->postJson(
        route('midtrans.webhook.subscription'),
        buildRecurringChargeWebhookPayload($sub, $orderId, $txId)
    )->assertOk()->assertJson(['message' => 'OK']);

    expect($subCall)->toBe(2);
    expect(Donation::where('order_id', $orderId)->count())->toBe(1);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(10000);
    // Duplicate ACK-only did NOT mutate lifecycle either
    expect($sub->fresh()->management_state)->toBeNull();

    // Original recurring webhook amount mismatch fails closed with 422 without financial mutation
    $badSigOrder = 'SUB-E-BADAMT-01';
    $this->postJson(
        route('midtrans.webhook.subscription'),
        buildRecurringChargeWebhookPayload($sub, $badSigOrder, 'tx-badamt-01', '99999.00')
    )->assertStatus(422);
    expect(Donation::where('order_id', $badSigOrder)->count())->toBe(0);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(10000);
});

// ============================================================
// GROUP F — EXPLICIT RECONCILIATION
// ============================================================

test('Group F: explicit reconcile resolves UUID transaction_id completion, rejects unauthorized callers, and creates zero donations', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 10:15:00', 'UTC'));
    try {
        ['donatur' => $donatur, 'campaign' => $campaign, 'subscription' => $sub] = createSyncFixture();
        $otherDonatur = User::factory()->donatur()->create();
        $penerima = User::factory()->penerima()->create();

        // Auth checks before any HTTP call (CekRole middleware redirects unauthenticated guests to login; wrong user/role gets 403)
        $this->postJson(route('donatur.subscriptions.reconcile', $sub))->assertRedirect(route('login'));
        $this->actingAs($otherDonatur)->postJson(route('donatur.subscriptions.reconcile', $sub))->assertForbidden();
        $this->actingAs($penerima)->postJson(route('donatur.subscriptions.reconcile', $sub))->assertForbidden();

        // Actual E5.6 pattern: transaction_ids contains UUID while local donation stores SUB-1-1-... order_id
        $txUuid = '3eb45abb-9130-4306-ba9c-f60c1cf71b5d';
        $authoritativeOrderId = 'SUB-1-1-b471b54ae1afd6f665064dbba6df8d54f20d1472';

        $recDonation = Donation::create([
            'campaign_id' => $campaign->id,
            'user_id' => $donatur->id,
            'jenis' => 'uang',
            'nominal' => 10000,
            'is_recurring' => true,
            'frequency' => 'mingguan',
            'order_id' => $authoritativeOrderId,
            'subscription_id' => $sub->subscription_id,
            'status' => 'terverifikasi',
            'payment_status_detail' => 'settled',
        ]);

        Http::fake([
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$sub->subscription_id}" => Http::response([
                'id' => $sub->subscription_id,
                'status' => 'inactive',
                'amount' => '10000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => [
                    'interval' => 1,
                    'interval_unit' => 'week',
                    'current_interval' => 1,
                    'max_interval' => 0,
                    'previous_execution_at' => '2026-11-29 15:55:51',
                    'next_execution_at' => '2026-12-06 15:55:51',
                ],
                'retry_schedule' => [
                    'interval' => 1,
                    'interval_unit' => 'hour',
                    'max_interval' => 0,
                ],
                'transaction_ids' => [$txUuid],
            ], 200),
            "https://api.sandbox.midtrans.com/v2/{$txUuid}/status" => Http::response([
                'status_code' => '200',
                'transaction_id' => $txUuid,
                'order_id' => $authoritativeOrderId,
                'transaction_status' => 'capture',
                'fraud_status' => 'accept',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
        ]);

        $donCountBefore = Donation::count();
        $this->actingAs($donatur)->postJson(route('donatur.subscriptions.reconcile', $sub))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'inactive',
                'management_state' => 'completed',
                'operation_in_progress' => false,
            ]);

        $fresh = $sub->fresh();
        expect($fresh->status)->toBe('inactive');
        expect($fresh->management_state)->toBe('completed');
        expect($fresh->next_execution_at)->toBeNull();
        expect($fresh->operation_guard_at)->toBeNull();
        expect($fresh->metadata['lifecycle']['linked_donation_id'] ?? null)->toBe($recDonation->id);
        expect($fresh->metadata['lifecycle']['linked_transaction_id'] ?? null)->toBe($txUuid);
        expect($fresh->metadata['lifecycle']['transaction_linkage_verified_via'] ?? null)->toBe('midtrans_transaction_status_api');
        expect($fresh->metadata['e56_sandbox_override']['overall_contract_status'] ?? null)->toBe('confirmed');
        expect(Donation::count())->toBe($donCountBefore);

        // Repeated reconcile on already-completed subscription is safe & idempotent (read-only)
        $this->actingAs($donatur)->postJson(route('donatur.subscriptions.reconcile', $fresh))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'status' => 'inactive',
                'management_state' => 'completed',
            ]);
        expect(Donation::count())->toBe($donCountBefore);
        Http::assertNotSent(fn ($req) => $req->method() !== 'GET');

        // Provider timeout during non-pending reconcile fails safely (503) and releases guard
        ['donatur' => $donaturTimeout, 'subscription' => $subTimeout] = createSyncFixture();
        Http::fake([
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subTimeout->subscription_id}" => function () {
                throw new ConnectionException('Provider timeout during reconcile');
            },
        ]);
        $this->actingAs($donaturTimeout)->postJson(route('donatur.subscriptions.reconcile', $subTimeout))
            ->assertStatus(503)
            ->assertJson(['success' => false]);
        expect($subTimeout->fresh()->operation_guard_at)->toBeNull();
        expect($subTimeout->fresh()->operation_guard_owner)->toBeNull();

        // Pending management reconciliation remains protected
        ['donatur' => $donaturPend, 'subscription' => $subPend] = createSyncFixture([
            'status' => 'active',
            'management_state' => 'reconciliation',
            'metadata' => [
                'last_management_operation' => 'cancel',
                'management_reconciliation' => 'provider_status_pending',
            ],
        ]);
        Http::fake([
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subPend->subscription_id}" => Http::response([
                'id' => $subPend->subscription_id,
                'status' => 'inactive',
                'amount' => '10000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'current_interval' => 1, 'max_interval' => 0],
                'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
            ], 200),
        ]);
        // Must stay 202 ambiguous cancel (must NOT switch pending cancel into completed)
        $this->actingAs($donaturPend)->postJson(route('donatur.subscriptions.reconcile', $subPend))
            ->assertStatus(202)
            ->assertJson(['management_state' => 'reconciliation']);
        expect($subPend->fresh()->management_state)->toBe('reconciliation');
    } finally {
        Carbon::setTestNow();
    }
});

// ============================================================
// GROUP G — API SERIALIZATION & COMPLETED LIFECYCLE RESTRICTIONS
// ============================================================

test('Group G: completed subscription API/Blade serialization hides hypothetical future slot and blocks pause/resume/cancel/recovery', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 10:30:00', 'UTC'));
    try {
        ['donatur' => $donatur, 'subscription' => $subCompleted] = createSyncFixture([
            'status' => 'inactive',
            'management_state' => 'completed',
            'next_execution_at' => null,
            'token' => 'secret-completed-token-should-never-leak',
            'metadata' => [
                'token_status' => 'verified_saved_token',
                'lifecycle' => [
                    'classification' => 'completed',
                    'reason' => 'verified_finite_schedule_completed',
                    'provider_status' => 'inactive',
                    'provider_reported_next_execution_utc' => '2026-12-06T08:55:51Z',
                ],
            ],
        ]);

        // 1. JSON index serialization
        $res = $this->actingAs($donatur)->getJson(route('donatur.subscriptions.index'))->assertOk();
        $item = collect($res->json('subscriptions'))->firstWhere('id', $subCompleted->id);

        expect($item['status'])->toBe('inactive');
        expect($item['management_state'])->toBe('completed');
        expect($item['next_execution_at'])->toBeNull();
        expect($item['schedule']['status'])->toBe('completed_no_upcoming_charge');
        expect($item['schedule']['next_execution_at_utc'])->toBeNull();
        expect($item['schedule']['is_upcoming_billing_guaranteed'])->toBeFalse();
        expect($item['schedule']['is_displayable_upcoming'])->toBeFalse();
        expect($item['schedule']['display_wib'])->toBeNull();
        expect(json_encode($item))->not->toContain('secret-completed-token-should-never-leak');
        expect(json_encode($item))->not->toContain('2026-12-06');

        // 2. Settings Blade initial HTML
        $settingsHtml = $this->actingAs($donatur)->get(route('donatur.settings'))->assertOk()->getContent();
        expect($settingsHtml)->toContain('Selesai');
        expect($settingsHtml)->toContain('Tidak ada penagihan otomatis berikutnya.');
        expect($settingsHtml)->not->toContain('6 Desember 2026');

        // 3. Server-side rejection of pause / resume / cancel with ZERO provider calls
        $this->actingAs($donatur)->postJson(route('donatur.subscriptions.pause', $subCompleted))->assertStatus(422);
        $this->actingAs($donatur)->postJson(route('donatur.subscriptions.resume', $subCompleted))->assertStatus(422);
        $this->actingAs($donatur)->postJson(route('donatur.subscriptions.cancel', $subCompleted))->assertStatus(422);
        Http::assertNothingSent();

        // 4. MidtransPaymentService recovery protection excludes completed
        $paymentService = app(MidtransPaymentService::class);
        $method = new \ReflectionMethod($paymentService, 'isSubscriptionProtectedFromRecovery');
        $method->setAccessible(true);
        expect($method->invoke($paymentService, $subCompleted))->toBeTrue();
    } finally {
        Carbon::setTestNow();
    }
});

// ============================================================
// E5.6-E.1 — LIFECYCLE GUARD EXCEPTION ISOLATION TESTS
// ============================================================

test('E5.6-E.1: optional guard acquisition failure preserves mandatory valid financial processing and preserves mandatory failures', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 09:00:00', 'UTC'));
    try {
        // 1. Guard acquisition throws while mandatory financial verification succeeds
        ['campaign' => $campaignOk, 'subscription' => $subOk] = createSyncFixture();
        $orderOk = 'SUB-E56E1-ACQ-OK';
        $txOk = 'tx-e56e1-acq-ok';

        $double = new class(app(MidtransPaymentService::class)) extends SubscriptionManagementService {
            public int $releaseCalls = 0;

            public function acquireLifecycleGuardForWebhook(Subscription $subscription): array
            {
                throw new \RuntimeException('Simulated optional guard acquire outage');
            }

            public function releaseLifecycleGuardForWebhook(Subscription $subscription, string $guardOwner): void
            {
                $this->releaseCalls++;
                parent::releaseLifecycleGuardForWebhook($subscription, $guardOwner);
            }
        };
        app()->instance(SubscriptionManagementService::class, $double);

        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$orderOk}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $orderOk,
                'transaction_id' => $txOk,
                'transaction_status' => 'settlement',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subOk->subscription_id}" => Http::response([
                'id' => $subOk->subscription_id,
                'status' => 'inactive',
                'amount' => '10000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'current_interval' => 1, 'max_interval' => 0],
                'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
                'transaction_ids' => [$txOk],
            ], 200),
        ]);

        $this->postJson(
            route('midtrans.webhook.subscription'),
            buildRecurringChargeWebhookPayload($subOk, $orderOk, $txOk)
        )->assertOk()->assertJson(['message' => 'OK']);

        expect(Donation::where('order_id', $orderOk)->where('status', 'terverifikasi')->count())->toBe(1);
        expect((int) $campaignOk->fresh()->terkumpul_nominal)->toBe(10000);
        // Must skip unguarded lifecycle persistence & never call release when never acquired
        expect($subOk->fresh()->status)->toBe('active');
        expect($subOk->fresh()->management_state)->toBeNull();
        expect($double->releaseCalls)->toBe(0);

        // Duplicate notification when acquire still fails does not create duplicate donation/credit
        $this->postJson(
            route('midtrans.webhook.subscription'),
            buildRecurringChargeWebhookPayload($subOk, $orderOk, $txOk)
        )->assertOk()->assertJson(['message' => 'OK']);
        expect(Donation::where('order_id', $orderOk)->count())->toBe(1);
        expect((int) $campaignOk->fresh()->terkumpul_nominal)->toBe(10000);

        // 2. Guard acquisition throws while mandatory verification fails -> original 403 preserved
        ['campaign' => $campaignFail, 'subscription' => $subFail] = createSyncFixture();
        $orderFail = 'SUB-E56E1-ACQ-FAIL';
        $txFail = 'tx-e56e1-acq-fail';

        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$orderFail}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $orderFail,
                'transaction_id' => $txFail,
                'transaction_status' => 'settlement',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subFail->subscription_id}" => Http::response([
                'id' => $subFail->subscription_id,
                'status' => 'active',
                'transaction_ids' => [], // Fails mandatory linkage
            ], 200),
        ]);

        $this->postJson(
            route('midtrans.webhook.subscription'),
            buildRecurringChargeWebhookPayload($subFail, $orderFail, $txFail)
        )->assertStatus(403);

        expect(Donation::where('order_id', $orderFail)->count())->toBe(0);
        expect((int) $campaignFail->fresh()->terkumpul_nominal)->toBe(10000);
        expect($double->releaseCalls)->toBe(0);
        Http::assertNotSent(fn ($req) => $req->method() !== 'GET');
    } finally {
        app()->forgetInstance(SubscriptionManagementService::class);
        Carbon::setTestNow();
    }
});

test('E5.6-E.1: optional guard release failure preserves 200 OK after commit and preserves failure status on mandatory rejection', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 09:10:00', 'UTC'));
    try {
        $relDouble = new class(app(MidtransPaymentService::class)) extends SubscriptionManagementService {
            public int $releaseAttempts = 0;

            public function releaseLifecycleGuardForWebhook(Subscription $subscription, string $guardOwner): void
            {
                $this->releaseAttempts++;
                throw new \RuntimeException('Simulated optional guard release failure');
            }
        };
        app()->instance(SubscriptionManagementService::class, $relDouble);

        // 1. Successful financial commit + completed lifecycle sync -> release throws -> STILL returns 200 OK!
        ['campaign' => $campaignOk, 'donatur' => $donaturOk, 'subscription' => $subOk] = createSyncFixture();
        $orderOk = 'SUB-E56E1-REL-OK';
        $txOk = 'tx-e56e1-rel-ok';

        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$orderOk}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $orderOk,
                'transaction_id' => $txOk,
                'transaction_status' => 'settlement',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subOk->subscription_id}" => Http::response([
                'id' => $subOk->subscription_id,
                'status' => 'inactive',
                'amount' => '10000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'current_interval' => 1, 'max_interval' => 0],
                'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
                'transaction_ids' => [$txOk],
            ], 200),
        ]);

        $this->postJson(
            route('midtrans.webhook.subscription'),
            buildRecurringChargeWebhookPayload($subOk, $orderOk, $txOk)
        )->assertOk()->assertJson(['message' => 'OK']);

        expect($relDouble->releaseAttempts)->toBe(1);
        expect(Donation::where('order_id', $orderOk)->where('status', 'terverifikasi')->count())->toBe(1);
        expect((int) $campaignOk->fresh()->terkumpul_nominal)->toBe(10000);
        expect($subOk->fresh()->management_state)->toBe('completed');

        // 2. Mandatory failure (403 unlinked) + release throws -> original 403 preserved, no donation created!
        ['campaign' => $campaignFail, 'subscription' => $subFail] = createSyncFixture();
        $orderFail = 'SUB-E56E1-REL-FAIL';
        $txFail = 'tx-e56e1-rel-fail';

        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$orderFail}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $orderFail,
                'transaction_id' => $txFail,
                'transaction_status' => 'settlement',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subFail->subscription_id}" => Http::response([
                'id' => $subFail->subscription_id,
                'status' => 'active',
                'transaction_ids' => ['unrelated-tx'],
            ], 200),
        ]);

        $this->postJson(
            route('midtrans.webhook.subscription'),
            buildRecurringChargeWebhookPayload($subFail, $orderFail, $txFail)
        )->assertStatus(403);

        expect($relDouble->releaseAttempts)->toBe(2);
        expect(Donation::where('order_id', $orderFail)->count())->toBe(0);
        expect((int) $campaignFail->fresh()->terkumpul_nominal)->toBe(10000);

        // 3. Another operation's occupied guard remains completely untouched across release failure
        $existingOwner = Str::uuid()->toString();
        ['subscription' => $subOccupied] = createSyncFixture([
            'operation_guard_at' => now(),
            'operation_guard_owner' => $existingOwner,
        ]);
        $orderOcc = 'SUB-E56E1-OCC-01';
        $txOcc = 'tx-e56e1-occ-01';
        Http::fake([
            "https://api.sandbox.midtrans.com/v2/{$orderOcc}/status" => Http::response([
                'status_code' => '200',
                'order_id' => $orderOcc,
                'transaction_id' => $txOcc,
                'transaction_status' => 'settlement',
                'gross_amount' => '10000.00',
                'currency' => 'IDR',
            ], 200),
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subOccupied->subscription_id}" => Http::response([
                'id' => $subOccupied->subscription_id,
                'status' => 'inactive',
                'amount' => '10000',
                'currency' => 'IDR',
                'payment_type' => 'credit_card',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'current_interval' => 1, 'max_interval' => 0],
                'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
                'transaction_ids' => [$txOcc],
            ], 200),
        ]);
        $this->postJson(
            route('midtrans.webhook.subscription'),
            buildRecurringChargeWebhookPayload($subOccupied, $orderOcc, $txOcc)
        )->assertOk();
        expect($subOccupied->fresh()->operation_guard_owner)->toBe($existingOwner);
        expect($relDouble->releaseAttempts)->toBe(2); // release NOT called when guard was occupied
        Http::assertNotSent(fn ($req) => $req->method() !== 'GET');
    } finally {
        app()->forgetInstance(SubscriptionManagementService::class);
        Carbon::setTestNow();
    }
});

// ============================================================
// E5.6-E.2 — FRONTEND AWAITING_VERIFICATION SCHEDULE ACTION
// ============================================================

test('E5.6-E.2: active subscription with awaiting_verification schedule exposes Periksa Status in Blade and API without automatic GETs', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 10:30:00', 'UTC'));
    try {
        ['donatur' => $donatur, 'subscription' => $subAwaiting] = createSyncFixture([
            'status' => 'active',
            'management_state' => 'active',
            'next_execution_at' => null,
            'metadata' => [
                'token_status' => 'verified_saved_token',
                'schedule' => [
                    'next_execution_source' => 'awaiting_verification',
                    'next_execution_utc' => null,
                    'freshness' => 'unverified',
                ],
            ],
        ]);

        // 1. Settings Blade HTML renders Aktif, Jadwal menunggu verifikasi., and Periksa Status button
        $html = $this->actingAs($donatur)->get(route('donatur.settings'))->assertOk()->getContent();
        expect($html)->toContain('data-subscription-id="' . $subAwaiting->id . '"');
        expect($html)->toContain('Jadwal menunggu verifikasi.');
        expect($html)->toContain('data-sub-action="reconcile" data-subscription-id="' . $subAwaiting->id . '"');
        expect($html)->toContain('Periksa Status');

        // 2. JSON subscription list serializes schedule.status = awaiting_verification with zero outbound calls
        $api = $this->actingAs($donatur)->getJson(route('donatur.subscriptions.index'))->assertOk();
        $item = collect($api->json('subscriptions'))->firstWhere('id', $subAwaiting->id);
        expect($item['schedule']['status'])->toBe('awaiting_verification');
        expect($item['schedule']['is_displayable_upcoming'])->toBeFalse();
        Http::assertNothingSent();

        // 3. Explicit reconcile via reconcile endpoint refreshes confirmed schedule without mutations
        Http::fake([
            "https://api.sandbox.midtrans.com/v1/subscriptions/{$subAwaiting->subscription_id}" => Http::response([
                'id' => $subAwaiting->subscription_id,
                'status' => 'active',
                'amount' => '10000',
                'currency' => 'IDR',
                'schedule' => [
                    'interval' => 1,
                    'interval_unit' => 'week',
                    'next_execution_at' => '2026-12-13 15:55:51',
                ],
            ], 200),
        ]);

        $this->actingAs($donatur)->postJson(route('donatur.subscriptions.reconcile', $subAwaiting))
            ->assertOk()
            ->assertJson(['success' => true, 'status' => 'active']);
        expect($subAwaiting->fresh()->next_execution_at?->toIso8601ZuluString())->toBe('2026-12-13T08:55:51Z');
        Http::assertNotSent(fn ($req) => $req->method() !== 'GET');
    } finally {
        Carbon::setTestNow();
    }
});
