<?php

use App\Models\Campaign;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function () {
    if (config('database.default') !== 'mysql'
        || config('database.connections.mysql.database') !== 'wecare_testing') {
        throw new RuntimeException('SAFETY: chat tests require separate mysql/wecare_testing database.');
    }
});

function chatAuditCampaign(User $owner): Campaign
{
    return Campaign::create([
        'user_id' => $owner->id,
        'judul' => 'Chat audit ' . Str::random(10),
        'slug' => 'chat-audit-' . Str::lower(Str::random(16)),
        'deskripsi' => 'Internal chat QA',
        'tipe_bantuan' => 'uang',
        'target_nominal' => 300000,
        'urgensi' => 'biasa',
        'tanggal_mulai' => now()->subDay()->toDateString(),
        'tanggal_selesai' => now()->addDays(10)->toDateString(),
        'status' => 'aktif',
    ]);
}

test('opening conversation marks only incoming unread messages as read', function () {
    $owner = User::factory()->create(['role' => 'penerima']);
    $donor = User::factory()->create(['role' => 'donatur']);
    $campaign = chatAuditCampaign($owner);
    $chat = Conversation::create(['campaign_id' => $campaign->id, 'donatur_id' => $donor->id]);
    $fromDonor = Message::create(['conversation_id' => $chat->id, 'sender_id' => $donor->id, 'isi' => 'Halo pemilik']);
    $fromOwner = Message::create(['conversation_id' => $chat->id, 'sender_id' => $owner->id, 'isi' => 'Halo donatur']);

    $this->actingAs($owner)->get(route('mitra.chat.show', $chat))->assertOk();
    expect($fromDonor->fresh()->read_at)->not->toBeNull();
    expect($fromOwner->fresh()->read_at)->toBeNull();

    $this->actingAs($donor)->get(route('donatur.chat.show', $chat))->assertOk();
    expect($fromOwner->fresh()->read_at)->not->toBeNull();
});

test('unread message count is scoped to the current conversation participant', function () {
    $owner = User::factory()->create(['role' => 'penerima']);
    $donorA = User::factory()->create(['role' => 'donatur']);
    $donorB = User::factory()->create(['role' => 'donatur']);
    $campaign = chatAuditCampaign($owner);
    $chatA = Conversation::create(['campaign_id' => $campaign->id, 'donatur_id' => $donorA->id]);
    $chatB = Conversation::create(['campaign_id' => $campaign->id, 'donatur_id' => $donorB->id]);
    Message::create(['conversation_id' => $chatA->id, 'sender_id' => $owner->id, 'isi' => 'Message for A']);
    Message::create(['conversation_id' => $chatB->id, 'sender_id' => $owner->id, 'isi' => 'Message for B']);

    $this->actingAs($donorA)->get(route('donatur.chat'))
        ->assertOk()
        ->assertSeeText($campaign->judul);
    $this->actingAs($donorA)->get(route('donatur.chat.show', $chatB))->assertForbidden();
    $this->actingAs($donorA)->get(route('donatur.chat.pesan', $chatB))->assertForbidden();

    $this->actingAs($donorA)->get(route('donatur.chat.pesan', $chatA))->assertOk();
    expect(Message::where('conversation_id', $chatA->id)->whereNull('read_at')->count())->toBe(0);
    expect(Message::where('conversation_id', $chatB->id)->whereNull('read_at')->count())->toBe(1);
});

test('another mitra cannot read or post messages on a different owner campaign', function () {
    $ownerA = User::factory()->create(['role' => 'penerima']);
    $ownerB = User::factory()->create(['role' => 'penerima']);
    $donor = User::factory()->create(['role' => 'donatur']);
    $campaign = chatAuditCampaign($ownerA);
    $chat = Conversation::create(['campaign_id' => $campaign->id, 'donatur_id' => $donor->id]);

    $this->actingAs($ownerB)->get(route('mitra.chat.show', $chat))->assertForbidden();
    $this->actingAs($ownerB)->get(route('mitra.chat.pesan', $chat))->assertForbidden();
    $this->actingAs($ownerB)->post(route('mitra.chat.kirim', $chat), ['isi' => 'Not allowed'])
        ->assertForbidden();
    expect(Message::where('conversation_id', $chat->id)->count())->toBe(0);
});

test('polling responds with the newest message identifier without leaking other chats', function () {
    $owner = User::factory()->create(['role' => 'penerima']);
    $donor = User::factory()->create(['role' => 'donatur']);
    $campaign = chatAuditCampaign($owner);
    $chat = Conversation::create(['campaign_id' => $campaign->id, 'donatur_id' => $donor->id]);
    $message = Message::create(['conversation_id' => $chat->id, 'sender_id' => $owner->id, 'isi' => 'Test polling']);

    $this->actingAs($donor)->get(route('donatur.chat.pesan', $chat))
        ->assertOk()->assertJsonPath('last_id', $message->id);
});
