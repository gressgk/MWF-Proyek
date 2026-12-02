<?php

use App\Events\DonationPaymentVerified;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\User;
use App\Services\CampaignProgressService;
use App\Services\DonationPaymentVerifiedPublisher;
use App\Services\MidtransPaymentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $configuredDb = config('database.connections.mysql.database');
    $effectiveDb = DB::selectOne('SELECT DATABASE() AS db')->db ?? null;
    if ($configuredDb !== 'wecare_testing' || $effectiveDb !== 'wecare_testing') {
        throw new \RuntimeException(
            "SAFETY VIOLATION: Transaction boundary tests must run on wecare_testing, got {$configuredDb} / {$effectiveDb}."
        );
    }

    $tzRow = DB::selectOne('SELECT @@session.time_zone AS stz');
    if (($tzRow->stz ?? null) !== '+00:00') {
        throw new \RuntimeException('SAFETY VIOLATION: MySQL session time_zone must be +00:00.');
    }

    if (DB::transactionLevel() !== 0) {
        throw new \RuntimeException('Expected transactionLevel() === 0 outside DatabaseTransactions.');
    }

    $txManager = app('db.transactions');
    if (get_class($txManager) !== DatabaseTransactionsManager::class) {
        throw new \RuntimeException('Expected production Illuminate\\Database\\DatabaseTransactionsManager.');
    }

    Http::preventStrayRequests();
});

afterEach(function () {
    Event::forget(DonationPaymentVerified::class);
    app()->offsetUnset(DonationPaymentVerifiedPublisher::class);
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

/**
 * @return array{donatur: User, penerima: User, campaign: Campaign, donation: Donation}
 */
function createRealTxSyntheticFixture(string $status = 'menunggu_pembayaran', int $nominal = 50000): array
{
    $tag = 'e6c-real-tx-' . Str::lower(Str::random(8));
    $penerima = User::factory()->penerima()->create([
        'email' => "{$tag}-penerima@wecare.test",
    ]);
    $donatur = User::factory()->donatur()->create([
        'email' => "{$tag}-donatur@wecare.test",
    ]);
    $campaign = Campaign::create([
        'user_id' => $penerima->id,
        'judul' => 'Campaign Real Tx ' . $tag,
        'slug' => 'campaign-' . $tag,
        'deskripsi' => 'Synthetic real MySQL transaction boundary fixture',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 1000000,
        'terkumpul_nominal' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => '2026-11-01',
        'tanggal_selesai' => '2027-12-31',
        'status' => 'aktif',
    ]);
    $donation = Donation::create([
        'campaign_id' => $campaign->id,
        'user_id' => $donatur->id,
        'jenis' => 'uang',
        'is_anonim' => false,
        'nominal' => $nominal,
        'is_recurring' => false,
        'frequency' => null,
        'order_id' => 'DON-' . strtoupper($tag),
        'idempotency_key' => 'idem-' . Str::uuid()->toString(),
        'status' => $status,
        'payment_status_detail' => 'snap_created',
    ]);

    return compact('donatur', 'penerima', 'campaign', 'donation');
}

function cleanupRealTxFixture(array $fixture): void
{
    DB::table('donations')->where('id', $fixture['donation']->id)->delete();
    DB::table('campaigns')->where('id', $fixture['campaign']->id)->delete();
    DB::table('users')->whereIn('id', [$fixture['donatur']->id, $fixture['penerima']->id])->delete();
}

test('Real root transaction: dispatches DonationPaymentVerified only after PDO commit at transactionLevel 0', function () {
    $fixture = createRealTxSyntheticFixture();
    $recorded = [];

    try {
        Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $event) use (&$recorded): void {
            $persisted = DB::table('donations')->where('id', $event->donationId)->first();
            $recorded[] = [
                'event_key' => $event->eventKey,
                'tx_level_during_listener' => DB::transactionLevel(),
                'persisted_status' => $persisted?->status,
                'verified_at_utc' => $event->verifiedAtUtc,
            ];
        });

        Carbon::setTestNow(Carbon::parse('2026-12-01T14:30:00Z'));

        $result = app(MidtransPaymentService::class)->processTransactionTransition(
            $fixture['donation'],
            'settlement',
            'accept',
            '50000.00',
            app(CampaignProgressService::class)
        );

        expect($result['status'])->toBe('processed');
        expect($result['donation_status'])->toBe('terverifikasi');
        expect(DB::transactionLevel())->toBe(0);
        expect($recorded)->toHaveCount(1);
        expect($recorded[0]['event_key'])->toBe('donation-payment-verified:' . $fixture['donation']->id);
        expect($recorded[0]['tx_level_during_listener'])->toBe(0);
        expect($recorded[0]['persisted_status'])->toBe('terverifikasi');
        expect($recorded[0]['verified_at_utc'])->toBe('2026-12-01T14:30:00Z');
    } finally {
        cleanupRealTxFixture($fixture);
    }
});

test('Real root transaction: outer MySQL rollback discards callback and emits zero events', function () {
    $fixture = createRealTxSyntheticFixture();
    $dispatchedCount = 0;

    try {
        Event::listen(DonationPaymentVerified::class, function () use (&$dispatchedCount): void {
            $dispatchedCount++;
        });

        try {
            DB::transaction(function () use ($fixture, &$dispatchedCount): void {
                expect(DB::transactionLevel())->toBe(1);
                $fixture['donation']->update(['status' => 'terverifikasi']);
                app(DonationPaymentVerifiedPublisher::class)->registerAfterCommit(
                    $fixture['donation']->fresh(),
                    DonationPaymentVerified::KIND_ONE_TIME,
                    CarbonImmutable::parse('2026-12-01T14:35:00Z'),
                    $fixture['donation']->getConnection()
                );

                // Must still be undispatched while transaction is open
                expect($dispatchedCount)->toBe(0);

                throw new \RuntimeException('Simulated outer financial failure');
            });
        } catch (\RuntimeException $e) {
            expect($e->getMessage())->toBe('Simulated outer financial failure');
        }

        expect(DB::transactionLevel())->toBe(0);
        expect($dispatchedCount)->toBe(0);
        expect($fixture['donation']->fresh()->status)->toBe('menunggu_pembayaran');
    } finally {
        cleanupRealTxFixture($fixture);
    }
});

test('Real nested MySQL savepoint: inner commit does NOT dispatch prematurely and outer rollback discards callback', function () {
    $fixture = createRealTxSyntheticFixture();
    $dispatchedCount = 0;

    try {
        Event::listen(DonationPaymentVerified::class, function () use (&$dispatchedCount): void {
            $dispatchedCount++;
        });

        try {
            DB::transaction(function () use ($fixture, &$dispatchedCount): void {
                expect(DB::transactionLevel())->toBe(1);

                app(MidtransPaymentService::class)->processTransactionTransition(
                    $fixture['donation'],
                    'settlement',
                    'accept',
                    '50000.00',
                    app(CampaignProgressService::class)
                );

                // Inner transaction committed back to level 1, NOT root level 0!
                expect(DB::transactionLevel())->toBe(1);
                expect($dispatchedCount)->toBe(0);

                throw new \RuntimeException('Enclosing transaction rolled back after inner commit');
            });
        } catch (\RuntimeException $e) {
            expect($e->getMessage())->toBe('Enclosing transaction rolled back after inner commit');
        }

        expect(DB::transactionLevel())->toBe(0);
        expect($dispatchedCount)->toBe(0);
        expect($fixture['donation']->fresh()->status)->toBe('menunggu_pembayaran');
        expect((int) $fixture['campaign']->fresh()->terkumpul_nominal)->toBe(0);
    } finally {
        cleanupRealTxFixture($fixture);
    }
});

test('Real nested MySQL savepoint: inner commit waits until outermost root commit and preserves original verifiedAtUtc', function () {
    $fixture = createRealTxSyntheticFixture();
    $recorded = [];

    try {
        Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $event) use (&$recorded): void {
            $recorded[] = [
                'event' => $event,
                'tx_level' => DB::transactionLevel(),
            ];
        });

        Carbon::setTestNow(Carbon::parse('2026-12-01T14:40:00Z'));

        DB::transaction(function () use ($fixture, &$recorded): void {
            expect(DB::transactionLevel())->toBe(1);

            app(MidtransPaymentService::class)->processTransactionTransition(
                $fixture['donation'],
                'settlement',
                'accept',
                '50000.00',
                app(CampaignProgressService::class)
            );

            // Still inside outer transaction (level 1): must NOT have dispatched yet
            expect($recorded)->toHaveCount(0);

            // Advance clock before outer commit — event must retain original 14:40:00Z timestamp
            Carbon::setTestNow(Carbon::parse('2026-12-01T14:45:00Z'));
        });

        expect(DB::transactionLevel())->toBe(0);
        expect($recorded)->toHaveCount(1);
        expect($recorded[0]['tx_level'])->toBe(0);
        expect($recorded[0]['event']->verifiedAtUtc)->toBe('2026-12-01T14:40:00Z');
        expect($fixture['donation']->fresh()->status)->toBe('terverifikasi');
        expect((int) $fixture['campaign']->fresh()->terkumpul_nominal)->toBe(50000);
    } finally {
        cleanupRealTxFixture($fixture);
    }
});

test('Real root transaction: throwing listener after PDO commit is isolated without failing verified payment outcome', function () {
    $fixture = createRealTxSyntheticFixture();
    $listenerAttempted = 0;

    try {
        Log::spy();
        Event::listen(DonationPaymentVerified::class, function () use (&$listenerAttempted): void {
            $listenerAttempted++;
            throw new \RuntimeException('Simulated listener exception with sensitive-token-secret');
        });

        $result = app(MidtransPaymentService::class)->processTransactionTransition(
            $fixture['donation'],
            'settlement',
            'accept',
            '50000.00',
            app(CampaignProgressService::class)
        );

        expect($result['status'])->toBe('processed');
        expect($result['donation_status'])->toBe('terverifikasi');
        expect($listenerAttempted)->toBe(1);
        expect(DB::transactionLevel())->toBe(0);
        expect($fixture['donation']->fresh()->status)->toBe('terverifikasi');
        expect((int) $fixture['campaign']->fresh()->terkumpul_nominal)->toBe(50000);

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($fixture): bool {
            return $message === 'DonationPaymentVerified publication isolated after failure'
                && ($context['local_donation_id'] ?? null) === $fixture['donation']->id
                && ($context['failure_stage'] ?? null) === DonationPaymentVerifiedPublisher::STAGE_AFTER_COMMIT_DISPATCH
                && ($context['error_class'] ?? null) === \RuntimeException::class
                && !array_key_exists('error', $context);
        });
    } finally {
        cleanupRealTxFixture($fixture);
    }
});

test('Real root transaction: actual publisher resolution failure permits PDO commit at transactionLevel 0 and stays isolated', function () {
    $fixture = createRealTxSyntheticFixture();
    $resolutionAttempts = 0;
    $events = [];

    try {
        Log::spy();
        Event::listen(DonationPaymentVerified::class, function (DonationPaymentVerified $e) use (&$events): void {
            $events[] = $e;
        });

        app()->bind(DonationPaymentVerifiedPublisher::class, function () use (&$resolutionAttempts) {
            $resolutionAttempts++;
            throw new \RuntimeException('Simulated root tx container failure TEST_SECRET_TX');
        });

        $result = app(MidtransPaymentService::class)->processTransactionTransition(
            $fixture['donation'],
            'settlement',
            'accept',
            '50000.00',
            app(CampaignProgressService::class)
        );

        expect($result['status'])->toBe('processed');
        expect($result['donation_status'])->toBe('terverifikasi');
        expect($resolutionAttempts)->toBe(1);
        expect(DB::transactionLevel())->toBe(0);
        expect($events)->toHaveCount(0);

        $persistedDonation = DB::table('donations')->where('id', $fixture['donation']->id)->first();
        $persistedCampaign = DB::table('campaigns')->where('id', $fixture['campaign']->id)->first();
        expect($persistedDonation?->status)->toBe('terverifikasi');
        expect((int) $persistedCampaign?->terkumpul_nominal)->toBe(50000);

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($fixture): bool {
            return $message === 'DonationPaymentVerified publication isolated after failure'
                && ($context['event_type'] ?? null) === DonationPaymentVerified::EVENT_TYPE
                && ($context['local_donation_id'] ?? null) === $fixture['donation']->id
                && ($context['failure_stage'] ?? null) === DonationPaymentVerifiedPublisher::STAGE_PUBLISHER_RESOLUTION
                && ($context['error_class'] ?? null) === \RuntimeException::class
                && !str_contains((string) json_encode($context), 'TEST_SECRET_TX');
        });
    } finally {
        app()->offsetUnset(DonationPaymentVerifiedPublisher::class);
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        cleanupRealTxFixture($fixture);
    }
});
