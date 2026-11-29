<?php

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Subscription;
use App\Models\User;
use App\Services\MidtransApiException;
use App\Services\MidtransPaymentService;
use App\Services\RetiredSandboxCheckoutGuard;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    $dbName = config('database.connections.mysql.database');
    $actualDb = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
    if ($dbName !== 'wecare_testing' || $actualDb !== 'wecare_testing') {
        throw new \RuntimeException("SAFETY VIOLATION: Tests must run on wecare_testing, currently on {$dbName} / {$actualDb}");
    }

    $tzRow = DB::selectOne('SELECT @@session.time_zone AS stz');
    if (($tzRow->stz ?? null) !== '+00:00') {
        throw new \RuntimeException('SAFETY VIOLATION: MySQL session time_zone must be +00:00.');
    }

    Config::set('services.midtrans.server_key', 'TEST_ONLY_SERVER_KEY_RETIRED');
    Config::set('services.midtrans.client_key', 'TEST_ONLY_CLIENT_KEY_RETIRED');
    Config::set('services.midtrans.signature_secret_key', 'TEST_ONLY_SIG_KEY_RETIRED');
    Config::set('services.midtrans.is_production', false);
    Config::set('services.midtrans.min_amount', 1000);
    Config::set('services.midtrans.max_amount', 100000000);
    Config::set('services.midtrans.subscription_api_url', 'https://api.sandbox.midtrans.com/v1/subscriptions');
    Config::set('services.midtrans.status_api_url', 'https://api.sandbox.midtrans.com/v2');

    Http::preventStrayRequests();
});

afterEach(function () {
    Carbon::setTestNow();
});

function createRetirementCampaign(): Campaign
{
    static $seq = 0;
    $seq++;
    $penerima = User::factory()->penerima()->create();

    return Campaign::create([
        'user_id' => $penerima->id,
        'judul' => 'Campaign Retirement Uji #' . $seq,
        'slug' => 'campaign-retirement-' . $seq . '-' . Str::lower(Str::random(4)),
        'deskripsi' => 'Uji pensiun E5.6 dan alur reguler',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 1000000,
        'terkumpul_nominal' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => '2026-11-28',
        'tanggal_selesai' => '2026-12-31',
        'status' => 'aktif',
    ]);
}

function makeRetirementWebhookSig(string $orderId, string $statusCode, string $grossAmount): string
{
    return hash('sha512', $orderId . $statusCode . $grossAmount . config('services.midtrans.signature_secret_key'));
}

// ============================================================
// GROUP A — NO EXECUTABLE REARMING
// ============================================================

test('Group A: retired E5.6 override config is absent and injecting obsolete config cannot restore accelerated checkout', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 07:00:00', 'UTC'));

    // 1. config/services.php has no executable e56_sandbox_override block
    expect(config('services.midtrans.e56_sandbox_override'))->toBeNull();
    $rawServices = require base_path('config/services.php');
    expect(array_key_exists('e56_sandbox_override', $rawServices['midtrans'] ?? []))->toBeFalse();

    // 2. Injecting obsolete config into runtime does NOT enable accelerated +20m checkout or accept e56sbx-
    $donor = User::factory()->donatur()->create();
    $campaign = createRetirementCampaign();
    Config::set('services.midtrans.e56_sandbox_override', [
        'enabled' => true,
        'checkout_key' => 'e56sbx-rearm-attempt-001',
        'donor_id' => $donor->id,
        'campaign_id' => $campaign->id,
        'nominal' => 10000,
        'frequency' => 'mingguan',
        'payment_type' => 'credit_card',
        'start_offset_minutes' => 20,
        'max_interval' => 0,
    ]);

    $this->actingAs($donor)->get(route('donatur.donasi.uang', $campaign->slug) . '?e56_sandbox_test=1')
        ->assertStatus(410);

    $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
        'nominal' => 10000,
        'is_recurring' => '1',
        'frequency' => 'mingguan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_CC_REARM',
        'e56_sandbox_consent' => 'e56_sandbox_accepted',
        'idempotency_key' => 'e56sbx-rearm-attempt-001',
    ])->assertStatus(410);

    Http::assertNothingSent();
});

// ============================================================
// GROUP B — RETIRED VIEW PROTECTION
// ============================================================

test('Group B: retired checkout query flag returns 410 without form, replacement key, tokenization script, or ordinary fallback', function (string $querySuffix) {
    $donor = User::factory()->donatur()->create();
    $campaign = createRetirementCampaign();

    $res = $this->actingAs($donor)->get(route('donatur.donasi.uang', $campaign->slug) . $querySuffix);
    $res->assertStatus(410);

    $html = $res->getContent();
    expect($html)->toContain('e56SandboxRetiredNotice');
    expect($html)->toContain('data-reason="' . RetiredSandboxCheckoutGuard::RETIRED_REASON . '"');
    expect($html)->not->toContain('formDonasiUang');
    expect($html)->not->toContain('submitBtn');
    expect($html)->not->toContain('idempotency_key');
    expect($html)->not->toContain('e56_sandbox_consent');
    expect($html)->not->toContain('midtrans-new-3ds');

    $jsonRes = $this->actingAs($donor)->getJson(route('donatur.donasi.uang', $campaign->slug) . $querySuffix);
    $jsonRes->assertStatus(410)->assertJson([
        'success' => false,
        'blocked' => true,
        'reason' => RetiredSandboxCheckoutGuard::RETIRED_REASON,
    ]);
    Http::assertNothingSent();
})->with([
    'flag=1' => ['?e56_sandbox_test=1'],
    'flag=true' => ['?e56_sandbox_test=true'],
    'flag=0' => ['?e56_sandbox_test=0'],
    'empty flag' => ['?e56_sandbox_test='],
    'array flag' => ['?e56_sandbox_test[]=bad'],
]);

// ============================================================
// GROUP C — RETIRED POST PROTECTION
// ============================================================

test('Group C: retired keys and special consent fields are rejected before Donation creation or Midtrans calls', function (array $payloadOverrides) {
    $donor = User::factory()->donatur()->create();
    $campaign = createRetirementCampaign();

    $payload = array_merge([
        'nominal' => 10000,
        'is_recurring' => '1',
        'frequency' => 'mingguan',
        'payment_type' => 'credit_card',
        'payment_token' => 'TEST_ONLY_CC_VALID',
        'recurring_consent' => 'accepted',
        'idempotency_key' => Str::uuid()->toString(),
    ], $payloadOverrides);

    $this->actingAs($donor)
        ->postJson(route('donatur.donasi.uang', $campaign->slug), $payload)
        ->assertStatus(410);

    expect(Donation::count())->toBe(0);
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(0);
    Http::assertNothingSent();
})->with([
    'raw e56sbx key' => [['idempotency_key' => 'e56sbx-old-001']],
    'init_e56sbx key' => [['idempotency_key' => 'init_e56sbx-old-002']],
    'uppercase whitespace key' => [['idempotency_key' => '  INIT_E56SBX-Old-003  ']],
    'special consent with normal uuid' => [['e56_sandbox_consent' => 'e56_sandbox_accepted']],
    'empty special consent' => [['e56_sandbox_consent' => '']],
    'null special consent' => [['e56_sandbox_consent' => null]],
    'malformed array special consent' => [['e56_sandbox_consent' => ['bad']]],
    'one-time attempt with e56 key' => [['is_recurring' => '0', 'idempotency_key' => 'e56sbx-onetime-01']],
    'one-time attempt with e56 consent' => [['is_recurring' => '0', 'e56_sandbox_consent' => 'e56_sandbox_accepted']],
]);

// ============================================================
// GROUP D — DELAYED ACTIVATION AND RECOVERY PRESERVATION
// ============================================================

test('Group D: retired donation never triggers Create Subscription across direct activation, delayed settlement webhook, verify-activation, guard leases, or recovery', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'UTC'));
    $donor = User::factory()->donatur()->create();
    $campaign = createRetirementCampaign();
    $service = app(MidtransPaymentService::class);

    // 1. Verified initial donation with retired identity (no subscription) -> blocked & marked, no POST /v1/subscriptions
    $verifiedRetired = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => 'INIT-RET-VERIFIED-1',
        'idempotency_key' => 'init_e56sbx-ret-verified-1',
        'status' => 'terverifikasi',
        'payment_status_detail' => 'settled',
    ]);
    $res1 = $service->activateSubscriptionFromInitialCharge($verifiedRetired, 'TEST_ONLY_SAVED_RET1', '10000.00');
    expect($res1['success'])->toBeFalse();
    expect($verifiedRetired->fresh()->status)->toBe('terverifikasi');
    expect($verifiedRetired->fresh()->payment_status_detail)->toBe(RetiredSandboxCheckoutGuard::BLOCKED_PAYMENT_STATUS_DETAIL);
    expect($verifiedRetired->fresh()->subscription_id)->toBeNull();

    // 2. Delayed initial settlement webhook for previously pending retired donation:
    // MUST credit verified initial payment ONCE while keeping recurring activation permanently blocked!
    $pendingOrderId = 'INIT-RET-DELAYED-2';
    $pendingRetired = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => $pendingOrderId,
        'idempotency_key' => 'init_e56sbx-ret-delayed-2',
        'status' => 'menunggu_pembayaran',
        'payment_status_detail' => 'initiating_card_charge',
    ]);

    Http::fake([
        "https://api.sandbox.midtrans.com/v2/{$pendingOrderId}/status" => Http::response([
            'status_code' => '200',
            'order_id' => $pendingOrderId,
            'transaction_status' => 'settlement',
            'gross_amount' => '10000.00',
            'currency' => 'IDR',
            'saved_token_id' => 'TEST_ONLY_SAVED_DELAYED',
        ], 200),
    ]);

    $this->postJson(route('midtrans.webhook'), [
        'order_id' => $pendingOrderId,
        'status_code' => '200',
        'gross_amount' => '10000.00',
        'transaction_status' => 'settlement',
        'signature_key' => makeRetirementWebhookSig($pendingOrderId, '200', '10000.00'),
    ])->assertOk();

    expect($pendingRetired->fresh()->status)->toBe('terverifikasi');
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(20000);
    expect($pendingRetired->fresh()->payment_status_detail)->toBe(RetiredSandboxCheckoutGuard::BLOCKED_PAYMENT_STATUS_DETAIL);
    expect($pendingRetired->fresh()->subscription_id)->toBeNull();

    // Idempotent duplicate webhook for retired pending order leaves collected nominal unchanged
    $this->postJson(route('midtrans.webhook'), [
        'order_id' => $pendingOrderId,
        'status_code' => '200',
        'gross_amount' => '10000.00',
        'transaction_status' => 'settlement',
        'signature_key' => makeRetirementWebhookSig($pendingOrderId, '200', '10000.00'),
    ])->assertOk();
    expect((int) $campaign->fresh()->terkumpul_nominal)->toBe(20000);

    // Verify-activation endpoint also stays blocked cleanly with zero subscription creation
    $this->actingAs($donor)->postJson(route('donatur.donasi.verify-activation', $pendingOrderId))
        ->assertStatus(422)
        ->assertJson(['success' => false]);
    expect(Subscription::count())->toBe(0);

    // 3. Active guard, expired stale lease, and existing manual-review marker preserved accurately
    $activeGuard = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => 'INIT-RET-ACTGUARD',
        'idempotency_key' => 'init_e56sbx-ret-actguard',
        'status' => 'terverifikasi',
        'payment_status_detail' => 'activation_in_progress',
    ]);
    $service->activateSubscriptionFromInitialCharge($activeGuard, 'TEST_ONLY_TOK', '10000.00');
    expect($activeGuard->fresh()->payment_status_detail)->toBe('activation_in_progress');

    $staleLease = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => 'INIT-RET-STALELEASE',
        'idempotency_key' => 'init_e56sbx-ret-stalelease',
        'status' => 'terverifikasi',
        'payment_status_detail' => 'activation_in_progress',
    ]);
    DB::table('donations')->where('id', $staleLease->id)->update(['updated_at' => Carbon::now('UTC')->subMinutes(6)]);
    $staleRes = $service->activateSubscriptionFromInitialCharge($staleLease->fresh(), 'TEST_ONLY_TOK', '10000.00');
    expect($staleRes['ambiguous'])->toBeTrue();
    expect($staleLease->fresh()->payment_status_detail)->toBe('subscription_activation_ambiguous_manual_review');

    // 4. Existing completed/cancelled/paused subscriptions + failed GET recovery never reopen or call POST /v1/subscriptions
    $existingSub = Subscription::create([
        'subscription_id' => 'sub-ret-completed-01',
        'user_id' => $donor->id,
        'campaign_id' => $campaign->id,
        'nominal' => 10000,
        'frequency' => 'mingguan',
        'interval' => 1,
        'interval_unit' => 'week',
        'payment_type' => 'credit_card',
        'token' => 'TEST_ONLY_COMP_TOK',
        'status' => 'inactive',
        'management_state' => 'completed',
        'idempotency_key' => 'e56sbx-ret-comp-01',
        'metadata' => [
            'e56_sandbox_override' => ['overall_contract_status' => 'confirmed'],
            'lifecycle' => ['classification' => 'completed'],
        ],
    ]);
    $completedInit = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => 'INIT-RET-COMP-01',
        'subscription_id' => $existingSub->subscription_id,
        'idempotency_key' => 'init_e56sbx-ret-comp-01',
        'status' => 'terverifikasi',
        'payment_status_detail' => 'settled',
    ]);
    $compRes = $service->activateSubscriptionFromInitialCharge($completedInit, 'TEST_ONLY_COMP_TOK', '10000.00');
    expect($compRes['success'])->toBeFalse();
    expect($existingSub->fresh()->management_state)->toBe('completed');
    expect($existingSub->fresh()->metadata['e56_sandbox_override']['overall_contract_status'] ?? null)->toBe('confirmed');

    // Failed GET recovery on unlinked missing local sub NEVER falls through to Create Subscription
    $coldExistingSub = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donor->id,
        'jenis' => 'uang',
        'nominal' => 10000,
        'is_recurring' => false,
        'frequency' => 'mingguan',
        'order_id' => 'INIT-RET-COLD-ERR',
        'subscription_id' => 'sub-ret-missing-get-fail',
        'idempotency_key' => 'init_e56sbx-ret-cold-err',
        'status' => 'terverifikasi',
        'payment_status_detail' => 'subscription_local_save_failed_recoverable',
    ]);
    Http::fake([
        'https://api.sandbox.midtrans.com/v1/subscriptions/sub-ret-missing-get-fail' => Http::response(['error' => 'down'], 503),
    ]);
    $coldRes = $service->activateSubscriptionFromInitialCharge($coldExistingSub, 'TEST_ONLY_COLD_TOK', '10000.00');
    expect($coldRes['success'])->toBeFalse();

    Http::assertNotSent(fn (HttpClientRequest $req) => $req->method() === 'POST' && str_ends_with($req->url(), '/v1/subscriptions'));
});

// ============================================================
// GROUP E — ORDINARY CHECKOUT & GENERIC PROVIDER OPTIONS UNCHANGED
// ============================================================

test('Group E: normal weekly, monthly, and one-time checkouts remain unchanged with zero injected limits and strict generic options preserved', function () {
    Carbon::setTestNow(Carbon::parse('2026-11-29 07:00:00', 'UTC'));
    $donor = User::factory()->donatur()->create();
    $campaign = createRetirementCampaign();

    // 1. Normal view renders regular form & UUID key
    $view = $this->actingAs($donor)->get(route('donatur.donasi.uang', $campaign->slug));
    $view->assertOk();
    $view->assertSee('formDonasiUang');
    $view->assertSee('name="recurring_consent"', false);
    $view->assertDontSee('e56_sandbox_consent');

    // 2. Normal weekly & monthly recurring checkouts send normal +1 week / +1 month start_time and NO max_interval/retry_schedule
    Http::fake([
        'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
            'status_code' => '200',
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
            'saved_token_id' => 'TEST_ONLY_SAVED_NORM',
            'gross_amount' => '50000.00',
            'currency' => 'IDR',
        ], 200),
        'https://api.sandbox.midtrans.com/v1/subscriptions' => Http::sequence()
            ->push([
                'id' => 'sub-norm-week-01',
                'amount' => '50000',
                'currency' => 'IDR',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'week', 'next_execution_at' => '2026-12-06 14:00:00'],
            ], 200)
            ->push([
                'id' => 'sub-norm-month-01',
                'amount' => '50000',
                'currency' => 'IDR',
                'status' => 'active',
                'schedule' => ['interval' => 1, 'interval_unit' => 'month', 'next_execution_at' => '2026-12-29 14:00:00'],
            ], 200),
    ]);

    foreach ([['mingguan', '2026-12-06 07:00:00 +0000'], ['bulanan', '2026-12-29 07:00:00 +0000']] as [$freq, $expectedStart]) {
        $this->actingAs($donor)->postJson(route('donatur.donasi.uang', $campaign->slug), [
            'nominal' => 50000,
            'is_recurring' => '1',
            'frequency' => $freq,
            'payment_type' => 'credit_card',
            'payment_token' => 'TEST_ONLY_CC_NORM_' . $freq,
            'recurring_consent' => 'accepted',
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertStatus(201);

        Http::assertSent(function (HttpClientRequest $req) use ($expectedStart) {
            if ($req->url() !== 'https://api.sandbox.midtrans.com/v1/subscriptions') {
                return false;
            }
            $data = json_decode($req->body(), true);
            if (($data['schedule']['start_time'] ?? null) !== $expectedStart) {
                return false;
            }

            return !array_key_exists('max_interval', $data['schedule'] ?? [])
                && !array_key_exists('retry_schedule', $data);
        });
    }
});

test('Group E: MidtransPaymentService createSubscription preserves strict generic schedule_max_interval and retry_schedule integer zero serialization', function () {
    $donor = User::factory()->donatur()->create();
    $campaign = createRetirementCampaign();

    $capturedPayload = null;
    Http::fake([
        'https://api.sandbox.midtrans.com/v1/subscriptions' => function (HttpClientRequest $req) use (&$capturedPayload) {
            $capturedPayload = $req->body();
            return Http::response(['id' => 'sub-generic-zero-01', 'amount' => '10000', 'currency' => 'IDR', 'status' => 'active'], 200);
        },
    ]);

    $service = app(MidtransPaymentService::class);
    $service->createSubscription($donor, $campaign, 10000, 'mingguan', 'credit_card', 'TEST_ONLY_GEN_TOK', false, Str::uuid()->toString(), [
        'start_time' => '2026-12-06 07:00:00 +0000',
        'schedule_max_interval' => 0,
        'retry_schedule' => ['interval' => 1, 'interval_unit' => 'hour', 'max_interval' => 0],
    ]);

    expect($capturedPayload)->toContain('"max_interval":0');
    $decoded = json_decode($capturedPayload, true);
    expect($decoded['schedule']['max_interval'] ?? null)->toBe(0);
    expect($decoded['retry_schedule']['max_interval'] ?? null)->toBe(0);

    expect(fn () => $service->createSubscription($donor, $campaign, 10000, 'mingguan', 'credit_card', 'TEST_ONLY_GEN_TOK', false, Str::uuid()->toString(), [
        'schedule_max_interval' => -1,
    ]))->toThrow(MidtransApiException::class);
});

// ============================================================
// GROUP F — HISTORICAL AUDIT METADATA & COMPLETED LIFECYCLE
// ============================================================

test('Group F: completed historical E5.6 metadata namespaces remain readable and protected across recovery merge and API', function () {
    $donor = User::factory()->donatur()->create();
    $campaign = createRetirementCampaign();

    $sub = Subscription::create([
        'subscription_id' => 'sub-hist-audit-e56',
        'user_id' => $donor->id,
        'campaign_id' => $campaign->id,
        'nominal' => 10000,
        'frequency' => 'mingguan',
        'interval' => 1,
        'interval_unit' => 'week',
        'payment_type' => 'credit_card',
        'token' => 'TEST_ONLY_HIST_TOK',
        'status' => 'inactive',
        'management_state' => 'completed',
        'next_execution_at' => null,
        'idempotency_key' => 'e56sbx-hist-audit',
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => '2026-11-29T08:55:51Z',
                'source_context' => 'midtrans_subscription_create',
            ],
            'e56_sandbox_override' => [
                'overall_contract_status' => 'confirmed',
                'requested_start_time_utc' => '2026-11-29T08:55:51Z',
                'provider_next_execution_utc' => '2026-11-29T08:55:51Z',
            ],
            'lifecycle' => [
                'classification' => 'completed',
                'provider_previous_execution_utc' => '2026-11-29T08:55:51Z',
                'provider_reported_next_execution_utc' => '2026-12-06T08:55:51Z',
            ],
        ],
    ]);

    $api = $this->actingAs($donor)->getJson(route('donatur.subscriptions.index'))->assertOk();
    $item = collect($api->json('subscriptions'))->firstWhere('id', $sub->id);
    expect($item['schedule']['status'])->toBe('completed_no_upcoming_charge');
    expect($item['next_execution_at'])->toBeNull();
    expect($item['schedule']['is_displayable_upcoming'])->toBeFalse();

    $this->actingAs($donor)->postJson(route('donatur.subscriptions.resume', $sub))->assertStatus(422);
    Http::assertNothingSent();

    $fresh = $sub->fresh();
    expect($fresh->metadata['e56_sandbox_override']['overall_contract_status'] ?? null)->toBe('confirmed');
    expect($fresh->metadata['lifecycle']['provider_reported_next_execution_utc'] ?? null)->toBe('2026-12-06T08:55:51Z');
});
