<?php

use App\Models\Campaign;
use App\Models\PenerimaProfile;
use App\Models\User;
use App\Notifications\ApprovalDecisionNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// Pest.php milik proyek sudah memakai DatabaseTransactions.
// Jangan menjalankan test ini pada database lokal wecare (data utama).
beforeEach(function () {
    $database = config('database.connections.mysql.database');
    if ($database !== 'wecare_testing') {
        throw new RuntimeException("SAFETY: Approval tests must run on wecare_testing; current database: {$database}");
    }

    Notification::fake();
});

function jejeApprovalAdmin(): User
{
    return User::factory()->create(['role' => 'admin', 'status_verifikasi' => null]);
}

function jejeApprovalMitra(): User
{
    $mitra = User::factory()->create([
        'role' => 'penerima',
        'status_verifikasi' => 'pending',
    ]);

    PenerimaProfile::create([
        'user_id' => $mitra->id,
        'nama_organisasi' => 'Yayasan Testing Jefferson',
        'jenis_organisasi' => 'yayasan',
        'alamat' => 'Alamat khusus testing',
    ]);

    return $mitra;
}

function jejeApprovalCampaign(User $mitra): Campaign
{
    return Campaign::create([
        'user_id' => $mitra->id,
        'judul' => 'Campaign Uji ' . Str::random(8),
        'slug' => 'campaign-jeje-' . strtolower(Str::random(16)),
        'deskripsi' => 'Campaign test notifikasi approval.',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 500000,
        'terkumpul_nominal' => 0,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(15)->toDateString(),
        'status' => 'pending_approval',
    ]);
}

test('admin approving pending mitra queues exactly one approval email notification', function () {
    $admin = jejeApprovalAdmin();
    $mitra = jejeApprovalMitra();

    $this->actingAs($admin)
        ->put(route('admin.verifikasi-mitra.approve', $mitra))
        ->assertRedirect();

    expect($mitra->fresh()->status_verifikasi)->toBe('approved');
    Notification::assertSentTo($mitra, ApprovalDecisionNotification::class,
        fn (ApprovalDecisionNotification $n) => $n->jenis === 'mitra' && $n->disetujui);
    Notification::assertSentToTimes($mitra, ApprovalDecisionNotification::class, 1);
});

test('admin rejecting mitra includes reason and never double sends', function () {
    $admin = jejeApprovalAdmin();
    $mitra = jejeApprovalMitra();
    $alasan = 'Dokumen legalitas belum lengkap';

    $this->actingAs($admin)
        ->put(route('admin.verifikasi-mitra.reject', $mitra), ['alasan_ditolak' => $alasan])
        ->assertRedirect();

    expect($mitra->fresh()->status_verifikasi)->toBe('rejected');
    expect($mitra->PenerimaProfile()->first()->alasan_ditolak)->toBe($alasan);
    Notification::assertSentTo($mitra, ApprovalDecisionNotification::class,
        function (ApprovalDecisionNotification $n) use ($mitra, $alasan) {
            return $n->jenis === 'mitra'
                && !$n->disetujui
                && $n->alasanPenolakan === $alasan
                && in_array('Alasan penolakan: ' . $alasan, $n->toMail($mitra)->introLines, true);
        });

    $this->actingAs($admin)
        ->put(route('admin.verifikasi-mitra.reject', $mitra), ['alasan_ditolak' => $alasan])
        ->assertStatus(409);
    Notification::assertSentToTimes($mitra, ApprovalDecisionNotification::class, 1);
});

test('rejecting mitra without reason is invalid and does not notify', function () {
    $admin = jejeApprovalAdmin();
    $mitra = jejeApprovalMitra();

    $this->actingAs($admin)
        ->put(route('admin.verifikasi-mitra.reject', $mitra), ['alasan_ditolak' => ''])
        ->assertSessionHasErrors('alasan_ditolak');

    expect($mitra->fresh()->status_verifikasi)->toBe('pending');
    Notification::assertNothingSent();
});

test('campaign approval notifies campaign owner not admin or donors', function () {
    $admin = jejeApprovalAdmin();
    $mitra = jejeApprovalMitra();
    $campaign = jejeApprovalCampaign($mitra);

    $this->actingAs($admin)
        ->put(url('admin/approve-campaign/' . $campaign->id . '/approve'))
        ->assertRedirect();

    expect($campaign->fresh()->status)->toBe('aktif');
    Notification::assertSentTo($mitra, ApprovalDecisionNotification::class,
        fn (ApprovalDecisionNotification $n) => $n->jenis === 'campaign'
            && $n->disetujui && $n->judulCampaign === $campaign->judul);
    Notification::assertNotSentTo($admin, ApprovalDecisionNotification::class);
});

test('campaign rejection email contains title and reason', function () {
    $admin = jejeApprovalAdmin();
    $mitra = jejeApprovalMitra();
    $campaign = jejeApprovalCampaign($mitra);
    $alasan = 'Target dan laporan perlu diperjelas';

    $this->actingAs($admin)
        ->put(url('admin/approve-campaign/' . $campaign->id . '/reject'), ['alasan_ditolak' => $alasan])
        ->assertRedirect();

    expect($campaign->fresh()->status)->toBe('ditolak');
    expect($campaign->fresh()->alasan_ditolak)->toBe($alasan);
    Notification::assertSentTo($mitra, ApprovalDecisionNotification::class,
        fn (ApprovalDecisionNotification $n) => $n->jenis === 'campaign'
            && !$n->disetujui
            && $n->alasanPenolakan === $alasan
            && in_array('Alasan penolakan: ' . $alasan, $n->toMail($mitra)->introLines, true));

    $this->actingAs($admin)
        ->put(url('admin/approve-campaign/' . $campaign->id . '/reject'), ['alasan_ditolak' => $alasan])
        ->assertRedirect();
    Notification::assertSentToTimes($mitra, ApprovalDecisionNotification::class, 1);
});

test('non-admin cannot approve campaign or send decision email', function () {
    $mitra = jejeApprovalMitra();
    $campaign = jejeApprovalCampaign($mitra);

    $this->actingAs($mitra)
        ->put(url('admin/approve-campaign/' . $campaign->id . '/approve'))
        ->assertForbidden();

    expect($campaign->fresh()->status)->toBe('pending_approval');
    Notification::assertNothingSent();
});
