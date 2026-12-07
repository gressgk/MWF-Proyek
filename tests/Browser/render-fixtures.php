<?php

declare(strict_types=1);

use App\Models\Campaign;
use App\Models\Category;
use App\Models\ItemCategory;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionScheduleService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

// Force safe testing configuration before bootstrapping Laravel for browser fixtures.
foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'mysql',
    'DB_DATABASE' => 'wecare_testing',
    'DB_URL' => '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'RAJAONGKIR_ENABLED' => 'false',
    'RAJAONGKIR_API_KEY' => '',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Strict isolation: render purely from in-memory synthetic objects with ZERO database queries.
DB::beforeExecuting(function () {
    throw new \RuntimeException('SAFETY VIOLATION: Browser fixture renderer must not execute database queries.');
});

$scenario = $argv[1] ?? 'settings-full';
$baseUrl = rtrim($argv[2] ?? 'http://127.0.0.1:8000', '/');

URL::forceRootUrl($baseUrl);
Config::set('app.url', $baseUrl);
Config::set('services.midtrans.client_key', 'TEST_ONLY_CLIENT_KEY_BROWSER');
Config::set('services.midtrans.is_production', false);

Session::start();
app('request')->setLaravelSession(Session::driver());
Session::put('_token', 'e2e-synthetic-csrf-token-001');
View::share('errors', new ViewErrorBag());

$user = (new User())->forceFill([
    'id' => 9001,
    'name' => 'Donatur Uji Sintetis',
    'email' => 'donatur.sintetis@example.test',
    'phone' => '081200000001',
    'role' => 'donatur',
]);
Auth::setUser($user);

Carbon::setTestNow(Carbon::parse('2026-11-26 04:00:00', 'UTC'));

try {
    if ($scenario === 'checkout-recurring') {
        $campaign = (new Campaign())->forceFill([
            'id' => 7001,
            'judul' => 'Campaign Checkout Sintetis',
            'slug' => 'campaign-checkout-sintetis',
            'tipe_bantuan' => 'uang',
            'status' => 'aktif',
        ]);
        $idempotencyKey = 'idem-e2e-checkout-001';

        echo view('donatur.donasi-uang', compact('campaign', 'idempotencyKey'))->render();
        exit(0);
    }

    if ($scenario === 'checkout-e56-retired') {
        $campaign = (new Campaign())->forceFill([
            'id' => 1,
            'judul' => 'Campaign E5.6 Browser Dipensiunkan',
            'slug' => 'campaign-checkout-e56-retired',
            'tipe_bantuan' => 'uang',
            'status' => 'aktif',
        ]);
        $idempotencyKey = null;
        $e56RetiredError = [
            'reason' => \App\Services\RetiredSandboxCheckoutGuard::RETIRED_REASON,
            'message' => app(\App\Services\RetiredSandboxCheckoutGuard::class)->blockedViewMessage(),
        ];

        echo view('donatur.donasi-uang', compact('campaign', 'idempotencyKey', 'e56RetiredError'))->render();
        exit(0);
    }

    if (in_array($scenario, [
        'donasi-barang-shipping',
        'donasi-barang-no-destination',
        'donasi-barang-validation-error',
        'donasi-barang-tracking-enabled',
        'donasi-barang-tracking-disabled',
        'donasi-barang-tracking-validation-error',
    ], true)) {
        $hasDest = $scenario !== 'donasi-barang-no-destination';
        $campaign = (new Campaign())->forceFill([
            'id' => 7101,
            'judul' => 'Campaign Selimut Sintetis',
            'slug' => 'campaign-selimut-sintetis',
            'tipe_bantuan' => 'barang',
            'satuan_barang' => 'pcs',
            'status' => 'aktif',
            'shipping_destination_id' => $hasDest ? 68423 : null,
            'shipping_destination_label' => $hasDest ? 'BANDUNG WETAN, BANDUNG, JAWA BARAT' : null,
        ]);

        $itemKategori = collect([
            (new ItemCategory())->forceFill(['id' => 1, 'nama' => 'Pakaian', 'slug' => 'pakaian']),
            (new ItemCategory())->forceFill(['id' => 2, 'nama' => 'Selimut', 'slug' => 'selimut']),
        ]);
        $couriers = ['JNE', 'J&T Express', 'SiCepat'];
        $shippingEnabled = true;
        $shippingSchemaReady = true;
        $canCollectJneTrackingPhone = in_array($scenario, [
            'donasi-barang-tracking-enabled',
            'donasi-barang-tracking-validation-error',
        ], true);
        $shippingLocationsUrl = route('donatur.donasi.barang.shipping.locations', $campaign->slug);
        $shippingQuotesUrl = route('donatur.donasi.barang.shipping.quotes', $campaign->slug);

        if (in_array($scenario, ['donasi-barang-validation-error', 'donasi-barang-tracking-validation-error'], true)) {
            Session::flashInput([
                'nama_barang' => 'Selimut Tebal',
                'jumlah_barang' => '3',
                'berat_gram' => '1200',
                'ekspedisi' => 'JNE',
                'no_resi' => 'RESI-ERR-01',
                'metode_pengiriman' => 'dikirim_sendiri',
                'shipping_quote_token' => 'expired-should-not-restore',
                'recipient_phone_last5' => 'should-never-render-in-dom',
            ]);
            $bag = new ViewErrorBag();
            $bag->put('default', new MessageBag([
                'shipping_quote_token' => 'Estimasi ongkos kirim sudah kedaluwarsa. Silakan cek ongkir ulang.',
            ]));
            View::share('errors', $bag);
        }

        echo view('donatur.donasi-barang', compact(
            'campaign',
            'itemKategori',
            'couriers',
            'shippingEnabled',
            'shippingSchemaReady',
            'canCollectJneTrackingPhone',
            'shippingLocationsUrl',
            'shippingQuotesUrl'
        ))->render();
        exit(0);
    }

    if (in_array($scenario, ['campaign-form-create', 'campaign-form-edit-goods'], true)) {
        $penerimaUser = (new User())->forceFill([
            'id' => 9002,
            'name' => 'Mitra Uji Sintetis',
            'email' => 'mitra.sintetis@example.test',
            'role' => 'penerima',
            'status_verifikasi' => 'approved',
        ]);
        Auth::setUser($penerimaUser);

        $kategoriList = collect([
            (new Category())->forceFill(['id' => 1, 'nama' => 'Bencana Alam', 'slug' => 'bencana-alam']),
            (new Category())->forceFill(['id' => 2, 'nama' => 'Pendidikan', 'slug' => 'pendidikan']),
        ]);

        $shippingEnabled = true;
        $shippingSchemaReady = true;

        if ($scenario === 'campaign-form-edit-goods') {
            $campaign = (new Campaign())->forceFill([
                'id' => 7201,
                'user_id' => 9002,
                'category_id' => 1,
                'judul' => 'Campaign Barang Edit Sintetis',
                'slug' => 'campaign-barang-edit-sintetis',
                'deskripsi' => 'Deskripsi sintetis',
                'tipe_bantuan' => 'barang',
                'target_barang' => 50,
                'satuan_barang' => 'paket',
                'shipping_destination_id' => 68423,
                'shipping_destination_label' => 'BANDUNG WETAN, BANDUNG, JAWA BARAT',
                'urgensi' => 'biasa',
                'tanggal_mulai' => '2026-12-01',
                'tanggal_selesai' => '2026-12-30',
                'status' => 'aktif',
            ]);
            $shippingLocationUrl = route('mitra.campaign.edit.shipping.locations', $campaign->id);
        } else {
            $campaign = null;
            $shippingLocationUrl = route('mitra.campaign.shipping.locations');
        }

        echo view('penerima.campaign-form', compact(
            'kategoriList',
            'campaign',
            'shippingEnabled',
            'shippingSchemaReady',
            'shippingLocationUrl'
        ))->render();
        exit(0);
    }

    $scheduleService = app(SubscriptionScheduleService::class);

    $makeItem = function (
        int $id,
        string $campaignTitle,
        int $nominal,
        string $frequency,
        string $status,
        ?string $managementState,
        ?string $nextExecutionAt,
        array $metadata = [],
        bool $operationInProgress = false
    ) use ($scheduleService, $user): array {
        $sub = (new Subscription())->forceFill([
            'id' => $id,
            'subscription_id' => 'sub-synth-' . $id,
            'user_id' => $user->id,
            'campaign_id' => 8000 + $id,
            'nominal' => $nominal,
            'frequency' => $frequency,
            'interval' => 1,
            'interval_unit' => $frequency === 'mingguan' ? 'week' : 'month',
            'payment_type' => 'credit_card',
            'status' => $status,
            'management_state' => $managementState,
            'next_execution_at' => $nextExecutionAt,
            'metadata' => $metadata,
        ]);

        $scheduleData = $scheduleService->serializeForApi($sub);

        return [
            'id' => $id,
            'subscription_id' => $sub->subscription_id,
            'campaign_title' => $campaignTitle,
            'campaign_slug' => null,
            'nominal' => $nominal,
            'nominal_formatted' => 'Rp' . number_format($nominal, 0, ',', '.'),
            'frequency' => $frequency,
            'frequency_label' => $frequency === 'mingguan' ? 'Mingguan' : 'Bulanan',
            'status' => $status,
            'management_state' => $managementState,
            'operation_in_progress' => $operationInProgress,
            'next_execution_at' => $scheduleData['next_execution_at'],
            'schedule' => $scheduleData['schedule'],
            'endpoints' => [
                'pause' => route('donatur.subscriptions.pause', ['subscription' => $id]),
                'resume' => route('donatur.subscriptions.resume', ['subscription' => $id]),
                'cancel' => route('donatur.subscriptions.cancel', ['subscription' => $id]),
                'reconcile' => route('donatur.subscriptions.reconcile', ['subscription' => $id]),
            ],
        ];
    };

    if ($scenario === 'settings-empty') {
        $subscriptionItems = [];
    } elseif ($scenario === 'settings-901-paused') {
        $subscriptionItems = [
            $makeItem(901, 'Campaign Bantuan Banjir', 50000, 'bulanan', 'inactive', 'paused', '2026-12-24 06:23:36', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-24T06:23:36Z',
                    'freshness' => 'fresh',
                ],
            ]),
        ];
    } elseif ($scenario === 'settings-901-reconciliation') {
        $subscriptionItems = [
            $makeItem(901, 'Campaign Bantuan Banjir', 50000, 'bulanan', 'active', 'reconciliation', '2026-12-24 06:23:36', []),
        ];
    } elseif ($scenario === 'settings-screenshot') {
        $subscriptionItems = [
            $makeItem(901, 'Campaign Bantuan Pangan', 50000, 'bulanan', 'active', 'active', '2026-12-24 06:23:36', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-24T06:23:36Z',
                    'freshness' => 'fresh',
                ],
            ]),
            $makeItem(902, 'Campaign Pendidikan Anak', 25000, 'mingguan', 'inactive', 'paused', '2026-12-03 06:00:00', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-03T06:00:00Z',
                    'freshness' => 'fresh',
                ],
            ]),
            $makeItem(903, 'Campaign Kesehatan Warga', 100000, 'bulanan', 'inactive', 'cancelled', '2026-12-02 22:24:35', [
                'cancellation' => [
                    'provider_confirmed' => true,
                    'provider_status' => 'inactive',
                    'confirmed_at' => '2026-11-25T16:39:06+00:00',
                ],
            ]),
            $makeItem(904, 'Campaign Pemulihan Bencana', 75000, 'bulanan', 'active', 'reconciliation', null, []),
        ];
    } elseif ($scenario === 'settings-e56-lifecycle') {
        $subscriptionItems = [
            $makeItem(901, 'Campaign Selesai Alami', 10000, 'mingguan', 'inactive', 'completed', null, [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-11-29T08:55:51Z',
                    'freshness' => 'fresh',
                ],
                'lifecycle' => [
                    'classification' => 'completed',
                    'reason' => 'verified_finite_schedule_completed',
                    'provider_status' => 'inactive',
                    'provider_reported_next_execution_utc' => '2026-12-06T08:55:51Z',
                ],
            ]),
            $makeItem(902, 'Campaign Jadwal Terkonfirmasi Baru', 50000, 'bulanan', 'active', 'active', '2026-12-26 06:00:00', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-26T06:00:00Z',
                    'freshness' => 'fresh',
                ],
            ]),
            $makeItem(903, 'Campaign Jadwal Lampau Menunggu Verifikasi', 10000, 'mingguan', 'active', null, '2026-11-26 03:00:00', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-11-26T03:00:00Z',
                    'freshness' => 'fresh',
                ],
            ]),
            $makeItem(904, 'Campaign Jadwal Stale Terjaga', 30000, 'bulanan', 'active', 'active', '2026-12-28 06:00:00', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-28T06:00:00Z',
                    'freshness' => 'stale_preserved',
                ],
            ]),
            $makeItem(905, 'Campaign Dijeda Historis', 25000, 'mingguan', 'inactive', 'paused', '2026-12-03 06:00:00', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-03T06:00:00Z',
                    'freshness' => 'fresh',
                ],
            ]),
            $makeItem(906, 'Campaign Dibatalkan Historis', 15000, 'mingguan', 'inactive', 'cancelled', '2026-12-02 22:24:35', [
                'cancellation' => [
                    'provider_confirmed' => true,
                    'provider_status' => 'inactive',
                    'confirmed_at' => '2026-11-25T16:39:06+00:00',
                ],
            ]),
            $makeItem(907, 'Campaign Status Ambigu', 40000, 'bulanan', 'active', 'reconciliation', null, []),
            $makeItem(908, 'Campaign Jadwal Menunggu Verifikasi', 60000, 'bulanan', 'active', 'active', null, [
                'schedule' => ['next_execution_source' => 'awaiting_verification'],
            ]),
        ];
    } else {
        $subscriptionItems = [
            $makeItem(901, 'Campaign Bantuan Banjir', 50000, 'bulanan', 'active', 'active', '2026-12-24 06:23:36', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-24T06:23:36Z',
                    'freshness' => 'fresh',
                ],
            ]),
            $makeItem(902, 'Campaign Pendidikan Anak', 25000, 'mingguan', 'inactive', 'paused', '2026-12-03 06:00:00', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-03T06:00:00Z',
                    'freshness' => 'fresh',
                ],
            ]),
            $makeItem(903, 'Campaign Kesehatan Warga', 100000, 'bulanan', 'inactive', 'cancelled', '2026-12-02 22:24:35', [
                'cancellation' => [
                    'provider_confirmed' => true,
                    'provider_status' => 'inactive',
                    'confirmed_at' => '2026-11-25T16:39:06+00:00',
                ],
            ]),
            $makeItem(904, 'Campaign Pangan Keluarga', 75000, 'bulanan', 'active', 'reconciliation', null, []),
            $makeItem(905, 'Campaign Historis Uji', 50000, 'bulanan', 'active', null, '2026-12-24 13:23:36', []),
            $makeItem(906, 'Campaign Jadwal Lampau', 30000, 'bulanan', 'active', 'active', '2026-11-20 06:00:00', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-11-20T06:00:00Z',
                    'freshness' => 'fresh',
                ],
            ]),
            $makeItem(907, 'Campaign Jadwal Stale', 40000, 'bulanan', 'active', 'active', '2026-12-28 06:00:00', [
                'schedule' => [
                    'next_execution_source' => 'provider_confirmed',
                    'next_execution_utc' => '2026-12-28T06:00:00Z',
                    'freshness' => 'stale_preserved',
                ],
            ]),
            $makeItem(908, 'Campaign tidak tersedia', 35000, 'bulanan', 'active', 'active', null, [
                'schedule' => ['next_execution_source' => 'unavailable'],
            ]),
            $makeItem(909, 'Campaign Status Belum Pasti', 60000, 'bulanan', 'inactive', null, null, []),
            $makeItem(910, 'Campaign State Tidak Dikenal', 20000, 'bulanan', 'suspended_custom', null, null, []),
            $makeItem(911, 'Campaign Guard Aktif', 80000, 'bulanan', 'active', 'active', null, [], true),
            $makeItem(912, '<img src=x onerror="window.__xssTriggered=true"> Campaign XSS Uji', 45000, 'bulanan', 'active', 'active', null, []),
        ];
    }

    $subscriptionsIndexUrl = route('donatur.subscriptions.index');
    echo view('donatur.settings', compact('user', 'subscriptionItems', 'subscriptionsIndexUrl'))->render();
} finally {
    Carbon::setTestNow();
}
