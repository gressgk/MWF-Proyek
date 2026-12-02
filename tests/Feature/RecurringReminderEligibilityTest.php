<?php

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Subscription;
use App\Models\User;
use App\Services\RecurringReminderEligibilityService;
use App\Services\SubscriptionScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\LazyCollection;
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

    Config::set('services.midtrans.server_key', 'TEST_ONLY_SERVER_KEY_E6B');
    Config::set('services.midtrans.client_key', 'TEST_ONLY_CLIENT_KEY_E6B');
    Config::set('services.midtrans.signature_secret_key', 'TEST_ONLY_SIG_KEY_E6B');
    Config::set('services.midtrans.is_production', false);

    Http::preventStrayRequests();
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

function createReminderTestCampaign(): Campaign
{
    static $seq = 0;
    $seq++;
    $penerima = User::factory()->penerima()->create([
        'email' => "penerima-e6b-{$seq}-" . Str::lower(Str::random(5)) . '@wecare.test',
    ]);

    return Campaign::create([
        'user_id' => $penerima->id,
        'judul' => 'Campaign E6-B Uji #' . $seq,
        'slug' => 'campaign-e6b-uji-' . $seq . '-' . Str::lower(Str::random(5)),
        'deskripsi' => 'Campaign sintetis untuk pengujian eligibilitas reminder E6-B',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 1000000,
        'terkumpul_nominal' => 145000,
        'urgensi' => 'biasa',
        'tanggal_mulai' => '2026-11-01',
        'tanggal_selesai' => '2027-12-31',
        'status' => 'aktif',
    ]);
}

function createReminderTestDonor(): User
{
    static $seq = 0;
    $seq++;

    return User::factory()->donatur()->create([
        'email' => "donatur-e6b-{$seq}-" . Str::lower(Str::random(5)) . '@wecare.test',
    ]);
}

function confirmedScheduleMeta(
    string $canonicalUtc,
    string $freshness = 'fresh',
    string $sourceContext = SubscriptionScheduleService::SOURCE_MIDTRANS_SUBSCRIPTION_GET
): array {
    return [
        'schedule' => [
            'next_execution_source' => 'provider_confirmed',
            'next_execution_utc' => $canonicalUtc,
            'freshness' => $freshness,
            'last_refresh_status' => 'provider_confirmed',
            'synced_at' => '2026-12-01T12:00:00Z',
            'timezone_resolution' => SubscriptionScheduleService::TIMEZONE_RESOLUTION_MIDTRANS_GMT7_CONTRACT,
            'assumed_offset' => '+07:00',
            'source_context' => $sourceContext,
        ],
    ];
}

function createReminderSubscription(array $overrides = [], ?User $donor = null, ?Campaign $campaign = null): Subscription
{
    static $seq = 0;
    $seq++;

    $donor ??= createReminderTestDonor();
    $campaign ??= createReminderTestCampaign();

    $defaultNextUtc = '2026-12-06T08:55:51Z';

    $defaults = [
        'subscription_id' => 'sub-e6b-' . $seq . '-' . Str::lower(Str::random(6)),
        'user_id' => $donor->id,
        'campaign_id' => $campaign->id,
        'nominal' => 25000,
        'frequency' => 'bulanan',
        'interval' => 1,
        'interval_unit' => 'month',
        'payment_type' => 'credit_card',
        'token' => 'TEST_ONLY_SYNTHETIC_TOKEN_' . $seq,
        'status' => 'active',
        'management_state' => null,
        'operation_guard_at' => null,
        'operation_guard_owner' => null,
        'is_anonim' => false,
        'idempotency_key' => 'idem-e6b-' . Str::uuid()->toString(),
        'next_execution_at' => Carbon::parse($defaultNextUtc, 'UTC'),
        'metadata' => confirmedScheduleMeta($defaultNextUtc),
    ];

    $attributes = array_merge($defaults, $overrides);
    if (($attributes['frequency'] ?? null) === 'mingguan' && !array_key_exists('interval_unit', $overrides)) {
        $attributes['interval_unit'] = 'week';
    }

    return Subscription::create($attributes)->fresh();
}

function reminderService(): RecurringReminderEligibilityService
{
    return app(RecurringReminderEligibilityService::class);
}

// ============================================================
// GROUP A — POSITIVE SCHEDULE ELIGIBILITY
// ============================================================

test('Group A: accepts active weekly and monthly subscriptions with null or active management state and verified fresh UTC schedule', function (
    string $frequency,
    ?string $managementState,
    string $sourceContext,
    string $canonicalUtc,
    string $expectedWibIso,
    string $expectedDateWib,
    string $expectedDisplayWib
) {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $subscription = createReminderSubscription([
        'frequency' => $frequency,
        'management_state' => $managementState,
        'next_execution_at' => Carbon::parse($canonicalUtc, 'UTC'),
        'metadata' => confirmedScheduleMeta($canonicalUtc, 'fresh', $sourceContext),
    ]);

    $result = reminderService()->evaluate($subscription, $evalTime);

    expect($result)->toBe([
        'eligible' => true,
        'reason' => RecurringReminderEligibilityService::REASON_CONFIRMED_FUTURE_SCHEDULE,
        'local_subscription_id' => $subscription->id,
        'target_execution_utc' => '2026-12-06T08:55:51Z',
        'target_execution_wib' => $expectedWibIso,
        'target_date_wib' => $expectedDateWib,
        'display_wib' => $expectedDisplayWib,
        'schedule_status' => 'confirmed',
        'evaluation_time_utc' => '2026-12-05T01:00:00Z',
    ]);
})->with([
    'weekly + null mgmt + create context' => [
        'mingguan',
        null,
        SubscriptionScheduleService::SOURCE_MIDTRANS_SUBSCRIPTION_CREATE,
        '2026-12-06T08:55:51Z',
        '2026-12-06T15:55:51+07:00',
        '2026-12-06',
        '6 Desember 2026, 15:55:51 WIB',
    ],
    'monthly + active mgmt + get context' => [
        'bulanan',
        'active',
        SubscriptionScheduleService::SOURCE_MIDTRANS_SUBSCRIPTION_GET,
        '2026-12-06T08:55:51Z',
        '2026-12-06T15:55:51+07:00',
        '2026-12-06',
        '6 Desember 2026, 15:55:51 WIB',
    ],
    'weekly + explicit +00:00 canonical format' => [
        'mingguan',
        'active',
        SubscriptionScheduleService::SOURCE_MIDTRANS_SUBSCRIPTION_GET,
        '2026-12-06T08:55:51+00:00',
        '2026-12-06T15:55:51+07:00',
        '2026-12-06',
        '6 Desember 2026, 15:55:51 WIB',
    ],
]);

test('Group A: strictly future schedule outside H-1 window is core-schedule eligible via evaluate() but excluded from candidatesForH1()', function () {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z'); // 08:00 WIB -> H-1 target date 2026-12-06
    $futureOutsideH1 = '2026-12-10T08:55:51Z'; // 2026-12-10 WIB

    $subscription = createReminderSubscription([
        'next_execution_at' => Carbon::parse($futureOutsideH1, 'UTC'),
        'metadata' => confirmedScheduleMeta($futureOutsideH1, 'fresh'),
    ]);

    $evalResult = reminderService()->evaluate($subscription, $evalTime);
    expect($evalResult['eligible'])->toBeTrue();
    expect($evalResult['reason'])->toBe(RecurringReminderEligibilityService::REASON_CONFIRMED_FUTURE_SCHEDULE);
    expect($evalResult['target_date_wib'])->toBe('2026-12-10');

    $candidates = reminderService()->candidatesForH1($evalTime)->all();
    expect(collect($candidates)->pluck('local_subscription_id')->all())->not->toContain($subscription->id);
});

test('Group A: SubscriptionScheduleService::serializeForApi preserves default now() behavior and supports explicit evaluationTime', function () {
    $scheduleService = app(SubscriptionScheduleService::class);
    $targetUtc = '2026-12-06T08:55:51Z';
    $subscription = createReminderSubscription([
        'next_execution_at' => Carbon::parse($targetUtc, 'UTC'),
        'metadata' => confirmedScheduleMeta($targetUtc, 'fresh'),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-12-05T01:00:00Z'));
    $defaultCall = $scheduleService->serializeForApi($subscription);
    expect($defaultCall['schedule']['status'])->toBe('confirmed');
    expect($defaultCall['schedule']['is_displayable_upcoming'])->toBeTrue();

    // Even when Carbon::setTestNow is in the future, passing explicit earlier evaluationTime evaluates deterministically
    Carbon::setTestNow(Carbon::parse('2026-12-20T00:00:00Z'));
    $defaultPast = $scheduleService->serializeForApi($subscription);
    expect($defaultPast['schedule']['status'])->toBe('past_awaiting_refresh');
    expect($defaultPast['schedule']['is_past'])->toBeTrue();

    $explicitFuture = $scheduleService->serializeForApi($subscription, CarbonImmutable::parse('2026-12-05T01:00:00Z'));
    expect($explicitFuture['schedule']['status'])->toBe('confirmed');
    expect($explicitFuture['schedule']['is_displayable_upcoming'])->toBeTrue();
    expect($explicitFuture['schedule']['is_past'])->toBeFalse();
});

// ============================================================
// GROUP B — LIFECYCLE EXCLUSIONS
// ============================================================

test('Group B: rejects all inactive, paused, cancelled, completed, reconciliation, unsupported, and soft-deleted lifecycle states without exposing target', function (
    array $overrides,
    string $expectedReason,
    bool $softDelete = false
) {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $futureUtc = '2026-12-06T08:55:51Z';

    $subscription = createReminderSubscription(array_merge([
        'next_execution_at' => Carbon::parse($futureUtc, 'UTC'),
        'metadata' => confirmedScheduleMeta($futureUtc, 'fresh'),
    ], $overrides));

    if ($softDelete) {
        $subscription->delete();
        $subscription = Subscription::withTrashed()->findOrFail($subscription->id);
    }

    $result = reminderService()->evaluate($subscription, $evalTime);

    expect($result['eligible'])->toBeFalse();
    expect($result['reason'])->toBe($expectedReason);
    expect($result['local_subscription_id'])->toBe($subscription->id);
    expect($result['target_execution_utc'])->toBeNull();
    expect($result['target_execution_wib'])->toBeNull();
    expect($result['target_date_wib'])->toBeNull();
    expect($result['display_wib'])->toBeNull();
})->with([
    'inactive with future schedule' => [
        ['status' => 'inactive', 'management_state' => null],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_INACTIVE,
    ],
    'pending status with future schedule' => [
        ['status' => 'pending', 'management_state' => null],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_INACTIVE,
    ],
    'paused subscription' => [
        ['status' => 'inactive', 'management_state' => 'paused'],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_PAUSED,
    ],
    'cancelled via management_state' => [
        ['status' => 'inactive', 'management_state' => 'cancelled'],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_CANCELLED,
    ],
    'cancelled via local status only' => [
        ['status' => 'cancelled', 'management_state' => null],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_CANCELLED,
    ],
    'completed subscription' => [
        ['status' => 'inactive', 'management_state' => 'completed', 'next_execution_at' => null],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_COMPLETED,
    ],
    'reconciliation state' => [
        ['status' => 'active', 'management_state' => 'reconciliation'],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_RECONCILIATION,
    ],
    'unsupported management state' => [
        ['status' => 'active', 'management_state' => 'suspended'],
        RecurringReminderEligibilityService::REASON_UNSUPPORTED_MANAGEMENT_STATE,
    ],
    'inconsistent active status with terminal completed state' => [
        ['status' => 'active', 'management_state' => 'completed'],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_COMPLETED,
    ],
    'inconsistent active status with terminal cancelled state' => [
        ['status' => 'active', 'management_state' => 'cancelled'],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_CANCELLED,
    ],
    'completed record with hypothetical future provider_reported_next_execution_utc in lifecycle audit metadata' => [
        [
            'status' => 'inactive',
            'management_state' => 'completed',
            'next_execution_at' => null,
            'metadata' => [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-11-29T08:55:51Z',
                    'freshness' => 'fresh',
                ],
                'lifecycle' => [
                    'classification' => 'completed',
                    'provider_reported_next_execution_utc' => '2026-12-06T08:55:51Z',
                ],
            ],
        ],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_COMPLETED,
    ],
    'soft-deleted active subscription' => [
        ['status' => 'active', 'management_state' => 'active'],
        RecurringReminderEligibilityService::REASON_SUBSCRIPTION_INACTIVE,
        true,
    ],
]);

// ============================================================
// GROUP C — OPERATION GUARD EXCLUSIONS
// ============================================================

test('Group C: excludes active lease, other owner, expired residual owner, and malformed guard states without mutating guard fields', function (
    ?string $guardAt,
    ?string $guardOwner,
    string $expectedReason
) {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $futureUtc = '2026-12-06T08:55:51Z';

    $subscription = createReminderSubscription([
        'operation_guard_at' => $guardAt !== null ? Carbon::parse($guardAt, 'UTC') : null,
        'operation_guard_owner' => $guardOwner,
        'next_execution_at' => Carbon::parse($futureUtc, 'UTC'),
        'metadata' => confirmedScheduleMeta($futureUtc, 'fresh'),
    ]);

    $beforeGuardAt = $subscription->getRawOriginal('operation_guard_at');
    $beforeGuardOwner = $subscription->getRawOriginal('operation_guard_owner');

    $result = reminderService()->evaluate($subscription, $evalTime);

    expect($result['eligible'])->toBeFalse();
    expect($result['reason'])->toBe($expectedReason);
    expect($result['target_execution_utc'])->toBeNull();

    $reloaded = Subscription::findOrFail($subscription->id);
    expect($reloaded->getRawOriginal('operation_guard_at'))->toBe($beforeGuardAt);
    expect($reloaded->getRawOriginal('operation_guard_owner'))->toBe($beforeGuardOwner);
})->with([
    'active operation lease within 5 minutes' => [
        '2026-12-05 00:57:00',
        'guard-owner-mgmt-001',
        RecurringReminderEligibilityService::REASON_OPERATION_GUARD_ACTIVE,
    ],
    'active lease owned by webhook lifecycle sync' => [
        '2026-12-05 00:59:30',
        'webhook-lifecycle-sync-uuid',
        RecurringReminderEligibilityService::REASON_OPERATION_GUARD_ACTIVE,
    ],
    'stale or expired non-null owner (>= 5 minutes)' => [
        '2026-12-05 00:50:00',
        'stale-owner-uuid-999',
        RecurringReminderEligibilityService::REASON_OPERATION_GUARD_UNRESOLVED,
    ],
    'exact 5 minute lease boundary with residual owner' => [
        '2026-12-05 00:55:00',
        'boundary-owner-uuid',
        RecurringReminderEligibilityService::REASON_OPERATION_GUARD_UNRESOLVED,
    ],
    'malformed guard timestamp without owner' => [
        '2026-12-05 00:59:00',
        null,
        RecurringReminderEligibilityService::REASON_OPERATION_GUARD_UNRESOLVED,
    ],
    'malformed guard owner without timestamp' => [
        null,
        'orphan-owner-without-timestamp',
        RecurringReminderEligibilityService::REASON_OPERATION_GUARD_UNRESOLVED,
    ],
    'malformed blank whitespace owner with timestamp' => [
        '2026-12-05 00:59:00',
        '   ',
        RecurringReminderEligibilityService::REASON_OPERATION_GUARD_UNRESOLVED,
    ],
]);

test('Group C: malformed non-datetime guard timestamp attribute on in-memory model fails closed without mutation', function () {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $futureUtc = '2026-12-06T08:55:51Z';

    $subscription = createReminderSubscription([
        'next_execution_at' => Carbon::parse($futureUtc, 'UTC'),
        'metadata' => confirmedScheduleMeta($futureUtc, 'fresh'),
    ]);
    $subscription->setRawAttributes(array_merge($subscription->getAttributes(), [
        'operation_guard_at' => 'not-a-valid-timestamp',
        'operation_guard_owner' => 'corrupted-guard-owner',
    ]), true);

    $result = reminderService()->evaluate($subscription, $evalTime);
    expect($result['eligible'])->toBeFalse();
    expect($result['reason'])->toBe(RecurringReminderEligibilityService::REASON_OPERATION_GUARD_UNRESOLVED);
});

// ============================================================
// GROUP D — PROVENANCE AND FRESHNESS
// ============================================================

test('Group D: rejects missing metadata, unverified provenance, estimated start times, and non-explicit freshness', function (
    ?array $metadata,
    string $expectedReason
) {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $futureUtc = '2026-12-06T08:55:51Z';

    $subscription = createReminderSubscription([
        'next_execution_at' => Carbon::parse($futureUtc, 'UTC'),
        'metadata' => $metadata,
    ]);

    $result = reminderService()->evaluate($subscription, $evalTime);

    expect($result['eligible'])->toBeFalse();
    expect($result['reason'])->toBe($expectedReason);
    expect($result['target_execution_utc'])->toBeNull();
})->with([
    'null metadata' => [
        null,
        RecurringReminderEligibilityService::REASON_SCHEDULE_METADATA_MISSING,
    ],
    'historical unverified schedule without metadata.schedule (Sub #1 pattern)' => [
        ['token_status' => 'missing_saved_token'],
        RecurringReminderEligibilityService::REASON_SCHEDULE_METADATA_MISSING,
    ],
    'empty schedule array' => [
        ['schedule' => []],
        RecurringReminderEligibilityService::REASON_SCHEDULE_METADATA_MISSING,
    ],
    'missing next_execution_source' => [
        ['schedule' => ['next_execution_utc' => '2026-12-06T08:55:51Z', 'freshness' => 'fresh']],
        RecurringReminderEligibilityService::REASON_SCHEDULE_PROVENANCE_UNVERIFIED,
    ],
    'ambiguous_offset_free provenance' => [
        ['schedule' => ['next_execution_source' => 'ambiguous_offset_free', 'next_execution_utc' => '2026-12-06T08:55:51Z', 'freshness' => 'unverified']],
        RecurringReminderEligibilityService::REASON_SCHEDULE_PROVENANCE_UNVERIFIED,
    ],
    'estimated_start_time_utc only without provider_confirmed' => [
        ['schedule' => ['next_execution_source' => 'unavailable', 'estimated_start_time_utc' => '2026-12-06T08:55:51Z', 'freshness' => 'unverified']],
        RecurringReminderEligibilityService::REASON_SCHEDULE_PROVENANCE_UNVERIFIED,
    ],
    'missing freshness key' => [
        ['schedule' => ['next_execution_source' => 'provider_confirmed', 'next_execution_utc' => '2026-12-06T08:55:51Z']],
        RecurringReminderEligibilityService::REASON_SCHEDULE_FRESHNESS_MISSING,
    ],
    'null freshness' => [
        ['schedule' => ['next_execution_source' => 'provider_confirmed', 'next_execution_utc' => '2026-12-06T08:55:51Z', 'freshness' => null]],
        RecurringReminderEligibilityService::REASON_SCHEDULE_FRESHNESS_MISSING,
    ],
    'blank freshness' => [
        ['schedule' => ['next_execution_source' => 'provider_confirmed', 'next_execution_utc' => '2026-12-06T08:55:51Z', 'freshness' => '   ']],
        RecurringReminderEligibilityService::REASON_SCHEDULE_FRESHNESS_MISSING,
    ],
    'stale_preserved freshness' => [
        ['schedule' => ['next_execution_source' => 'provider_confirmed', 'next_execution_utc' => '2026-12-06T08:55:51Z', 'freshness' => 'stale_preserved']],
        RecurringReminderEligibilityService::REASON_SCHEDULE_NOT_FRESH,
    ],
    'unverified freshness' => [
        ['schedule' => ['next_execution_source' => 'provider_confirmed', 'next_execution_utc' => '2026-12-06T08:55:51Z', 'freshness' => 'unverified']],
        RecurringReminderEligibilityService::REASON_SCHEDULE_NOT_FRESH,
    ],
    'unsupported freshness value' => [
        ['schedule' => ['next_execution_source' => 'provider_confirmed', 'next_execution_utc' => '2026-12-06T08:55:51Z', 'freshness' => 'FRESH']],
        RecurringReminderEligibilityService::REASON_SCHEDULE_NOT_FRESH,
    ],
]);

test('Group D regression: missing freshness key is defaulted to fresh by serializeForApi() yet strictly rejected by reminder service', function () {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $futureUtc = '2026-12-06T08:55:51Z';

    $subscription = createReminderSubscription([
        'next_execution_at' => Carbon::parse($futureUtc, 'UTC'),
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $futureUtc,
                // 'freshness' key deliberately omitted
            ],
        ],
    ]);

    // Existing serializer retains its accepted display behavior
    $serialized = app(SubscriptionScheduleService::class)->serializeForApi($subscription, $evalTime);
    expect($serialized['schedule']['status'])->toBe('confirmed');
    expect($serialized['schedule']['freshness'])->toBe('fresh');

    // Automated reminder service rejects missing freshness explicitly
    $result = reminderService()->evaluate($subscription, $evalTime);
    expect($result['eligible'])->toBeFalse();
    expect($result['reason'])->toBe(RecurringReminderEligibilityService::REASON_SCHEDULE_FRESHNESS_MISSING);
});

// ============================================================
// GROUP E — CANONICAL TIMESTAMP, PHYSICAL CONSISTENCY & RECORD INVARIANTS
// ============================================================

test('Group E: rejects invalid, missing, blank, offset-free, non-UTC, date-only, and malformed canonical timestamps without GMT+7 fallback', function (
    mixed $canonicalValue
) {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $subscription = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => [
            'schedule' => [
                'next_execution_source' => 'provider_confirmed',
                'next_execution_utc' => $canonicalValue,
                'freshness' => 'fresh',
            ],
        ],
    ]);

    $result = reminderService()->evaluate($subscription, $evalTime);

    expect($result['eligible'])->toBeFalse();
    expect($result['reason'])->toBe(RecurringReminderEligibilityService::REASON_CANONICAL_TIMESTAMP_INVALID);
    expect($result['target_execution_utc'])->toBeNull();
})->with([
    'null timestamp' => [null],
    'blank string' => ['   '],
    'malformed string' => ['not-a-timestamp'],
    'offset-free space format (no GMT+7 fallback)' => ['2026-12-06 15:55:51'],
    'offset-free T format' => ['2026-12-06T15:55:51'],
    'non-UTC offset +07:00' => ['2026-12-06T15:55:51+07:00'],
    'date-only value' => ['2026-12-06'],
    'non-zero fractional seconds' => ['2026-12-06T08:55:51.123000Z'],
    'invalid calendar date Feb 29 non-leap' => ['2026-02-29T08:55:51Z'],
    'integer timestamp' => [1796547351],
    'array timestamp' => [['2026-12-06T08:55:51Z']],
]);

test('Group E: validates physical timestamp presence, canonical-physical equality, future-only comparison, supported subsecond zero, and record invariants', function () {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');

    // 1. Missing physical next_execution_at
    $missingPhysical = createReminderSubscription([
        'next_execution_at' => null,
        'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh'),
    ]);
    expect(reminderService()->evaluate($missingPhysical, $evalTime)['reason'])
        ->toBe(RecurringReminderEligibilityService::REASON_PHYSICAL_TIMESTAMP_MISSING);

    // 2. Physical and canonical mismatch (1 second off and 7 hours off)
    $mismatch1s = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:52Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh'),
    ]);
    expect(reminderService()->evaluate($mismatch1s, $evalTime)['reason'])
        ->toBe(RecurringReminderEligibilityService::REASON_CANONICAL_TIMESTAMP_MISMATCH);

    $mismatch7h = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T15:55:51Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh'),
    ]);
    expect(reminderService()->evaluate($mismatch7h, $evalTime)['reason'])
        ->toBe(RecurringReminderEligibilityService::REASON_CANONICAL_TIMESTAMP_MISMATCH);

    // 3. Equal to evaluation time -> rejected
    $equalEval = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-05T01:00:00Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-05T01:00:00Z', 'fresh'),
    ]);
    expect(reminderService()->evaluate($equalEval, $evalTime)['reason'])
        ->toBe(RecurringReminderEligibilityService::REASON_SCHEDULE_NOT_FUTURE);

    // 4. Past timestamp -> rejected
    $pastTs = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-05T00:59:59Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-05T00:59:59Z', 'fresh'),
    ]);
    expect(reminderService()->evaluate($pastTs, $evalTime)['reason'])
        ->toBe(RecurringReminderEligibilityService::REASON_SCHEDULE_NOT_FUTURE);

    // 5. Immediately after evaluation time (+1s) -> eligible
    $plusOneSec = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-05T01:00:01Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-05T01:00:01Z', 'fresh'),
    ]);
    $plusResult = reminderService()->evaluate($plusOneSec, $evalTime);
    expect($plusResult['eligible'])->toBeTrue();
    expect($plusResult['target_execution_utc'])->toBe('2026-12-05T01:00:01Z');

    // 6. Supported zero fractional precision (.000000Z)
    $zeroMicros = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51.000000Z', 'fresh'),
    ]);
    $microResult = reminderService()->evaluate($zeroMicros, $evalTime);
    expect($microResult['eligible'])->toBeTrue();
    expect($microResult['target_execution_utc'])->toBe('2026-12-06T08:55:51Z');

    // 7. Invalid whole-IDR nominal (fractional cents) -> rejected
    $fractionalNominal = createReminderSubscription([
        'nominal' => 10000.50,
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh'),
    ]);
    expect(reminderService()->evaluate($fractionalNominal, $evalTime)['reason'])
        ->toBe(RecurringReminderEligibilityService::REASON_INVALID_SUBSCRIPTION_RECORD);
});

// ============================================================
// GROUP F — CALENDAR-BASED H-1 WIB BOUNDARY TESTS
// ============================================================

test('Group F: enforces exact half-open UTC boundaries for 2026-12-05 08:00:00 +07:00 H-1 WIB reference window', function (
    string $targetUtc,
    bool $expectedMembership
) {
    $evalWib = CarbonImmutable::parse('2026-12-05 08:00:00', 'Asia/Jakarta');
    $window = reminderService()->h1Window($evalWib);

    expect($window)->toBe([
        'evaluation_time_utc' => '2026-12-05T01:00:00Z',
        'evaluation_date_wib' => '2026-12-05',
        'target_date_wib' => '2026-12-06',
        'start_utc' => '2026-12-05T17:00:00Z',
        'end_utc_exclusive' => '2026-12-06T17:00:00Z',
        'start_wib' => '2026-12-06T00:00:00+07:00',
        'end_wib_exclusive' => '2026-12-07T00:00:00+07:00',
        'timezone' => 'Asia/Jakarta',
    ]);

    expect(
        reminderService()->isWithinH1Window(CarbonImmutable::parse($targetUtc, 'UTC'), $evalWib)
    )->toBe($expectedMembership);
})->with([
    '1s before H-1 WIB start (2026-12-05 23:59:59 WIB)' => ['2026-12-05T16:59:59Z', false],
    'exact H-1 WIB start inclusive (2026-12-06 00:00:00 WIB)' => ['2026-12-05T17:00:00Z', true],
    'mid-day H-1 WIB (2026-12-06 15:55:51 WIB)' => ['2026-12-06T08:55:51Z', true],
    '1s before H-1 WIB exclusive end (2026-12-06 23:59:59 WIB)' => ['2026-12-06T16:59:59Z', true],
    'exact H-1 WIB end exclusive (2026-12-07 00:00:00 WIB)' => ['2026-12-06T17:00:00Z', false],
]);

test('Group F: produces identical H-1 window across UTC, WIB, and explicit offsets, handles calendar transitions, and preserves caller immutability', function (
    string $evaluationInput,
    string $expectedEvalDateWib,
    string $expectedTargetDateWib,
    string $expectedStartUtc,
    string $expectedEndUtcExclusive
) {
    $window = reminderService()->h1Window(CarbonImmutable::parse($evaluationInput));

    expect($window['evaluation_date_wib'])->toBe($expectedEvalDateWib);
    expect($window['target_date_wib'])->toBe($expectedTargetDateWib);
    expect($window['start_utc'])->toBe($expectedStartUtc);
    expect($window['end_utc_exclusive'])->toBe($expectedEndUtcExclusive);
})->with([
    'same instant in UTC' => [
        '2026-12-05T01:00:00Z',
        '2026-12-05',
        '2026-12-06',
        '2026-12-05T17:00:00Z',
        '2026-12-06T17:00:00Z',
    ],
    'same instant in WIB' => [
        '2026-12-05T08:00:00+07:00',
        '2026-12-05',
        '2026-12-06',
        '2026-12-05T17:00:00Z',
        '2026-12-06T17:00:00Z',
    ],
    'same instant in -05:00' => [
        '2026-12-04T20:00:00-05:00',
        '2026-12-05',
        '2026-12-06',
        '2026-12-05T17:00:00Z',
        '2026-12-06T17:00:00Z',
    ],
    'UTC day rollover into WIB 00:00:00' => [
        '2026-12-04T17:00:00Z',
        '2026-12-05',
        '2026-12-06',
        '2026-12-05T17:00:00Z',
        '2026-12-06T17:00:00Z',
    ],
    'WIB 23:59:59 before midnight' => [
        '2026-12-05T16:59:59Z',
        '2026-12-05',
        '2026-12-06',
        '2026-12-05T17:00:00Z',
        '2026-12-06T17:00:00Z',
    ],
    'WIB 00:00:00 after midnight' => [
        '2026-12-05T17:00:00Z',
        '2026-12-06',
        '2026-12-07',
        '2026-12-06T17:00:00Z',
        '2026-12-07T17:00:00Z',
    ],
    'month-end Nov 30 -> Dec 01 WIB' => [
        '2026-11-30T01:00:00+07:00',
        '2026-11-30',
        '2026-12-01',
        '2026-11-30T17:00:00Z',
        '2026-12-01T17:00:00Z',
    ],
    'year-end Dec 31 -> Jan 01 WIB' => [
        '2026-12-31T10:00:00+07:00',
        '2026-12-31',
        '2027-01-01',
        '2026-12-31T17:00:00Z',
        '2027-01-01T17:00:00Z',
    ],
    'leap-day Feb 28 -> Feb 29 (2028)' => [
        '2028-02-28T08:00:00+07:00',
        '2028-02-28',
        '2028-02-29',
        '2028-02-28T17:00:00Z',
        '2028-02-29T17:00:00Z',
    ],
    'leap-day Feb 29 -> Mar 01 (2028)' => [
        '2028-02-29T08:00:00+07:00',
        '2028-02-29',
        '2028-03-01',
        '2028-02-29T17:00:00Z',
        '2028-03-01T17:00:00Z',
    ],
    'non-leap-year Feb 28 -> Mar 01 (2026)' => [
        '2026-02-28T08:00:00+07:00',
        '2026-02-28',
        '2026-03-01',
        '2026-02-28T17:00:00Z',
        '2026-03-01T17:00:00Z',
    ],
]);

test('Group F: demonstrates calendar H-1 WIB differs from rolling 24h and never mutates caller Carbon object', function () {
    // Mutable Carbon in non-UTC timezone
    $mutableCaller = Carbon::parse('2026-12-05 08:00:00', 'Asia/Jakarta');
    $originalIso = $mutableCaller->toIso8601String();
    $originalTz = $mutableCaller->timezoneName;

    // 36 hours ahead (2026-12-06 20:00 WIB) -> STILL tomorrow's WIB calendar date -> INCLUDED
    $moreThan24hSameTomorrowWib = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T13:00:00Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T13:00:00Z', 'fresh'),
    ]);

    // 14 hours ahead (2026-12-05 22:00 WIB) -> STILL today's WIB calendar date -> EXCLUDED from H-1
    $lessThan24hSameTodayWib = createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-05T15:00:00Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-05T15:00:00Z', 'fresh'),
    ]);

    $selectedIds = reminderService()->candidatesForH1($mutableCaller)->pluck('local_subscription_id')->all();

    expect($selectedIds)->toContain($moreThan24hSameTomorrowWib->id);
    expect($selectedIds)->not->toContain($lessThan24hSameTodayWib->id);

    // Caller Carbon object must remain completely unmutated
    expect($mutableCaller->toIso8601String())->toBe($originalIso);
    expect($mutableCaller->timezoneName)->toBe($originalTz);
});

// ============================================================
// GROUP G — CANDIDATE SELECTOR
// ============================================================

test('Group G: candidatesForH1 selects exact eligible H-1 set across chunk boundaries using a fixed evaluation time without sensitive fields', function () {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z'); // target WIB date 2026-12-06: [2026-12-05T17:00:00Z, 2026-12-06T17:00:00Z)

    // 5 valid H-1 records (tested with small chunkSize=2 to cross multiple chunk boundaries)
    $validStartBoundary = createReminderSubscription([
        'frequency' => 'mingguan',
        'nominal' => 10000,
        'next_execution_at' => Carbon::parse('2026-12-05T17:00:00Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-05T17:00:00Z', 'fresh'),
    ]);
    $validMid1 = createReminderSubscription([
        'frequency' => 'bulanan',
        'nominal' => 25000,
        'management_state' => 'active',
        'next_execution_at' => Carbon::parse('2026-12-06T03:15:00Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T03:15:00Z', 'fresh'),
    ]);
    $validMid2 = createReminderSubscription([
        'frequency' => 'bulanan',
        'nominal' => 50000,
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh'),
    ]);
    $validMid3 = createReminderSubscription([
        'frequency' => 'mingguan',
        'nominal' => 75000,
        'next_execution_at' => Carbon::parse('2026-12-06T12:00:00Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T12:00:00Z', 'fresh'),
    ]);
    $validLastSecond = createReminderSubscription([
        'frequency' => 'bulanan',
        'nominal' => 100000,
        'next_execution_at' => Carbon::parse('2026-12-06T16:59:59Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T16:59:59Z', 'fresh'),
    ]);

    // Exclusions that may or may not pass coarse SQL filter:
    // Exact exclusive end boundary
    createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T17:00:00Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T17:00:00Z', 'fresh'),
    ]);
    // Future outside H-1
    createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-07T08:55:51Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-07T08:55:51Z', 'fresh'),
    ]);
    // Invalid provenance inside H-1 window
    createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => ['schedule' => ['next_execution_source' => 'ambiguous_offset_free', 'next_execution_utc' => null, 'freshness' => 'unverified']],
    ]);
    // Missing freshness inside H-1 window
    createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => ['schedule' => ['next_execution_source' => 'provider_confirmed', 'next_execution_utc' => '2026-12-06T08:55:51Z']],
    ]);
    // Historical unverified inside H-1 window
    createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => null,
    ]);
    // Terminal/management states
    createReminderSubscription(['status' => 'inactive', 'management_state' => 'paused', 'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'), 'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh')]);
    createReminderSubscription(['status' => 'inactive', 'management_state' => 'cancelled', 'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'), 'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh')]);
    createReminderSubscription(['status' => 'inactive', 'management_state' => 'completed', 'next_execution_at' => null, 'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh')]);
    createReminderSubscription(['status' => 'active', 'management_state' => 'reconciliation', 'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'), 'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh')]);
    // Occupied guard & expired residual owner
    createReminderSubscription([
        'operation_guard_at' => Carbon::parse('2026-12-05T00:58:00Z', 'UTC'),
        'operation_guard_owner' => 'busy-owner',
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh'),
    ]);
    createReminderSubscription([
        'operation_guard_at' => Carbon::parse('2026-12-05T00:40:00Z', 'UTC'),
        'operation_guard_owner' => 'expired-residual-owner',
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T08:55:51Z', 'fresh'),
    ]);
    // Physical & canonical mismatch inside H-1 window
    createReminderSubscription([
        'next_execution_at' => Carbon::parse('2026-12-06T08:55:51Z', 'UTC'),
        'metadata' => confirmedScheduleMeta('2026-12-06T09:55:51Z', 'fresh'),
    ]);

    $lazy = reminderService()->candidatesForH1($evalTime, 2);
    expect($lazy)->toBeInstanceOf(LazyCollection::class);

    // Advance global Carbon clock mid-iteration to prove candidate selection uses the fixed evaluationTime
    $collected = [];
    foreach ($lazy as $idx => $candidate) {
        if ($idx === 1) {
            Carbon::setTestNow(Carbon::parse('2026-12-25T00:00:00Z'));
        }
        $collected[] = $candidate;
    }

    $expectedIds = [
        $validStartBoundary->id,
        $validMid1->id,
        $validMid2->id,
        $validMid3->id,
        $validLastSecond->id,
    ];

    $actualIds = array_column($collected, 'local_subscription_id');
    expect($actualIds)->toBe($expectedIds);
    expect(array_unique($actualIds))->toHaveCount(5);

    // Verify exact candidate structure and zero sensitive data exposure
    $sample = $collected[2];
    expect($sample)->toBe([
        'local_subscription_id' => $validMid2->id,
        'donor_id' => $validMid2->user_id,
        'campaign_id' => $validMid2->campaign_id,
        'amount_idr' => 50000,
        'frequency' => 'bulanan',
        'target_execution_utc' => '2026-12-06T08:55:51Z',
        'target_execution_wib' => '2026-12-06T15:55:51+07:00',
        'target_date_wib' => '2026-12-06',
        'display_wib' => '6 Desember 2026, 15:55:51 WIB',
        'schedule_status' => 'confirmed',
        'reminder_type' => 'h_minus_1_wib',
        'reminder_identity' => "subscription-reminder:{$validMid2->id}:2026-12-06T08:55:51Z:h_minus_1_wib",
        'evaluation_time_utc' => '2026-12-05T01:00:00Z',
    ]);
    expect(array_key_exists('token', $sample))->toBeFalse();
    expect(array_key_exists('subscription_id', $sample))->toBeFalse();
    expect(array_key_exists('metadata', $sample))->toBeFalse();
    expect(array_key_exists('email', $sample))->toBeFalse();
});

// ============================================================
// GROUP H — PRE-SEND TARGET REVALIDATION
// ============================================================

test('Group H: revalidateTarget accepts unchanged valid target and rejects all 15 stale/mutated/invalid scenarios without substituting targets', function (
    string $scenario,
    string $expectedReason,
    bool $expectedEligible
) {
    $selectionTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $originalTargetUtc = '2026-12-06T08:55:51Z';

    $subscription = createReminderSubscription([
        'next_execution_at' => Carbon::parse($originalTargetUtc, 'UTC'),
        'metadata' => confirmedScheduleMeta($originalTargetUtc, 'fresh'),
    ]);

    $revalidationTime = $selectionTime->addMinutes(10);
    $expectedTargetInput = $originalTargetUtc;
    $subId = $subscription->id;

    switch ($scenario) {
        case 'unchanged_valid':
            break;
        case 'paused':
            $subscription->update(['status' => 'inactive', 'management_state' => 'paused']);
            break;
        case 'cancelled':
            $subscription->update(['status' => 'inactive', 'management_state' => 'cancelled']);
            break;
        case 'completed':
            $subscription->update(['status' => 'inactive', 'management_state' => 'completed', 'next_execution_at' => null]);
            break;
        case 'reconciliation':
            $subscription->update(['management_state' => 'reconciliation']);
            break;
        case 'inactive':
            $subscription->update(['status' => 'inactive', 'management_state' => null]);
            break;
        case 'new_guard':
            $subscription->update([
                'operation_guard_at' => Carbon::parse('2026-12-05T01:08:00Z', 'UTC'),
                'operation_guard_owner' => 'pause-in-flight',
            ]);
            break;
        case 'stale_freshness':
            $subscription->update(['metadata' => confirmedScheduleMeta($originalTargetUtc, 'stale_preserved')]);
            break;
        case 'removed_metadata':
            $subscription->update(['metadata' => null]);
            break;
        case 'shifted_same_wib_date':
            $shiftedSameDay = '2026-12-06T12:00:00Z';
            $subscription->update([
                'next_execution_at' => Carbon::parse($shiftedSameDay, 'UTC'),
                'metadata' => confirmedScheduleMeta($shiftedSameDay, 'fresh'),
            ]);
            break;
        case 'shifted_other_wib_date':
            $shiftedOtherDay = '2026-12-13T08:55:51Z';
            $subscription->update([
                'next_execution_at' => Carbon::parse($shiftedOtherDay, 'UTC'),
                'metadata' => confirmedScheduleMeta($shiftedOtherDay, 'fresh'),
            ]);
            break;
        case 'physical_mismatch':
            $subscription->update(['next_execution_at' => Carbon::parse('2026-12-06T09:00:00Z', 'UTC')]);
            break;
        case 'target_becomes_past':
            $revalidationTime = CarbonImmutable::parse('2026-12-06T09:00:00Z');
            break;
        case 'passed_into_billing_date':
            // 2026-12-06 08:00 WIB: target 2026-12-06 15:55:51 WIB is still future, but evaluation is no longer H-1
            $revalidationTime = CarbonImmutable::parse('2026-12-06T01:00:00Z');
            break;
        case 'soft_deleted':
            $subscription->delete();
            break;
        case 'malformed_expected_target':
            $expectedTargetInput = '2026-12-06 15:55:51';
            break;
    }

    $result = reminderService()->revalidateTarget($subId, $expectedTargetInput, $revalidationTime);

    expect($result['eligible'])->toBe($expectedEligible);
    expect($result['reason'])->toBe($expectedReason);

    if ($expectedEligible) {
        expect($result['target_execution_utc'])->toBe($originalTargetUtc);
        expect($result['target_date_wib'])->toBe('2026-12-06');
    } else {
        expect($result['target_execution_utc'])->toBeNull();
        expect($result['target_execution_wib'])->toBeNull();
        expect($result['target_date_wib'])->toBeNull();
        expect($result['display_wib'])->toBeNull();
    }
})->with([
    '1. unchanged valid target' => ['unchanged_valid', RecurringReminderEligibilityService::REASON_CONFIRMED_FUTURE_SCHEDULE, true],
    '2. paused subscription' => ['paused', RecurringReminderEligibilityService::REASON_SUBSCRIPTION_PAUSED, false],
    '3. cancelled subscription' => ['cancelled', RecurringReminderEligibilityService::REASON_SUBSCRIPTION_CANCELLED, false],
    '4. completed subscription' => ['completed', RecurringReminderEligibilityService::REASON_SUBSCRIPTION_COMPLETED, false],
    '5. reconciliation state' => ['reconciliation', RecurringReminderEligibilityService::REASON_SUBSCRIPTION_RECONCILIATION, false],
    '6. inactive status' => ['inactive', RecurringReminderEligibilityService::REASON_SUBSCRIPTION_INACTIVE, false],
    '7. new conflicting guard' => ['new_guard', RecurringReminderEligibilityService::REASON_OPERATION_GUARD_ACTIVE, false],
    '8. stale freshness' => ['stale_freshness', RecurringReminderEligibilityService::REASON_SCHEDULE_NOT_FRESH, false],
    '9. removed canonical metadata' => ['removed_metadata', RecurringReminderEligibilityService::REASON_SCHEDULE_METADATA_MISSING, false],
    '10. changed canonical instant within same WIB date' => ['shifted_same_wib_date', RecurringReminderEligibilityService::REASON_TARGET_SCHEDULE_CHANGED, false],
    '11. changed canonical instant to another date' => ['shifted_other_wib_date', RecurringReminderEligibilityService::REASON_TARGET_SCHEDULE_CHANGED, false],
    '12. physical timestamp mismatch' => ['physical_mismatch', RecurringReminderEligibilityService::REASON_CANONICAL_TIMESTAMP_MISMATCH, false],
    '13. target becomes past' => ['target_becomes_past', RecurringReminderEligibilityService::REASON_SCHEDULE_NOT_FUTURE, false],
    '14. evaluation passes into billing calendar date' => ['passed_into_billing_date', RecurringReminderEligibilityService::REASON_OUTSIDE_H1_WINDOW, false],
    '15. subscription soft-deleted / unavailable' => ['soft_deleted', RecurringReminderEligibilityService::REASON_SUBSCRIPTION_NOT_FOUND, false],
    '16. malformed expected target timestamp' => ['malformed_expected_target', RecurringReminderEligibilityService::REASON_EXPECTED_TARGET_INVALID, false],
]);

// ============================================================
// GROUP I — NO SIDE EFFECTS
// ============================================================

test('Group I: evaluate, h1Window, candidatesForH1, and revalidateTarget perform zero DB writes, zero locks, zero HTTP/mail/queue/event dispatches', function () {
    $evalTime = CarbonImmutable::parse('2026-12-05T01:00:00Z');
    $targetUtc = '2026-12-06T08:55:51Z';

    $donor = createReminderTestDonor();
    $campaign = createReminderTestCampaign();
    $subscription = createReminderSubscription([
        'nominal' => 30000,
        'next_execution_at' => Carbon::parse($targetUtc, 'UTC'),
        'metadata' => confirmedScheduleMeta($targetUtc, 'fresh'),
    ], $donor, $campaign);

    $beforeSnapshot = DB::table('subscriptions')->where('id', $subscription->id)->first();
    $beforeCampaign = DB::table('campaigns')->where('id', $campaign->id)->first();
    $beforeDonationCount = Donation::count();

    Mail::fake();
    Notification::fake();
    Queue::fake();
    Event::fakeExcept([
        'eloquent.retrieved: ' . Subscription::class,
    ]);

    $executedSql = [];
    DB::listen(function ($query) use (&$executedSql): void {
        $executedSql[] = $query->sql;
    });

    $service = reminderService();
    $window = $service->h1Window($evalTime);
    $evalResult = $service->evaluate($subscription, $evalTime);
    $candidates = $service->candidatesForH1($evalTime)->all();
    $revalResult = $service->revalidateTarget($subscription->id, $targetUtc, $evalTime->addMinutes(5));

    expect($window['target_date_wib'])->toBe('2026-12-06');
    expect($evalResult['eligible'])->toBeTrue();
    expect(collect($candidates)->pluck('local_subscription_id')->all())->toContain($subscription->id);
    expect($revalResult['eligible'])->toBeTrue();

    // Verify ZERO SQL write or row-lock statements were executed
    foreach ($executedSql as $sql) {
        $upper = strtoupper(ltrim($sql));
        expect($upper)->not->toMatch('/^(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/');
        expect($upper)->not->toContain('FOR UPDATE');
        expect($upper)->not->toContain('LOCK IN SHARE MODE');
        expect($upper)->not->toContain('NOTIFICATION_DISPATCHES');
        expect($upper)->not->toContain('NOTIFICATION_PREFERENCES');
    }

    $afterSnapshot = DB::table('subscriptions')->where('id', $subscription->id)->first();
    $afterCampaign = DB::table('campaigns')->where('id', $campaign->id)->first();
    $afterDonationCount = Donation::count();

    expect((array) $afterSnapshot)->toBe((array) $beforeSnapshot);
    expect((array) $afterCampaign)->toBe((array) $beforeCampaign);
    expect($afterDonationCount)->toBe($beforeDonationCount);

    Http::assertNothingSent();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
    Event::assertNothingDispatched();
});
