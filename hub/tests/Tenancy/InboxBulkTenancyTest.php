<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Varios chats a la vez (0.88.0, hub/CLAUDE.md §4): los de otro negocio no se ven ni se tocan aunque lleguen mezclados con los propios, no se
 * le pasa un chat a una persona o un equipo de otro, y lo que se hizo en uno no se deshace desde el otro.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$chat, $team] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $owner, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "400{$k}", 'config' => []]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO']);

            return [
                Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'ai_mode' => 'off',
                    'awaiting_since' => now()->subMinutes(30), 'last_inbound_at' => now()->subMinutes(30), 'last_message_at' => now()->subMinutes(30), 'unread_count' => 1]),
                InboxTeam::query()->create(['workspace_id' => $ws->id, 'name' => 'Ventas', 'member_ids' => [$owner->id], 'method' => 'round_robin']),
            ];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'chat' => $chat, 'team' => $team, 'api' => "/api/w/{$ws->publicId()}/inbox"];
    }
});

it('hacer algo en varios chats no toca los de otro negocio', function () {
    $row = fn () => app(CurrentWorkspace::class)->run($this->a->ws, fn () => $this->a->chat->fresh()->only(['status', 'assignee_id', 'team_id', 'labels', 'unread_count']));
    $before = $row();
    $b = $this->b;
    foreach ([['labels', ['labels_add' => ['VIP']]], ['read', []], ['snooze', ['preset' => 'in_1h']], ['assign', ['user_id' => $b->owner->publicId()]], ['close', []]] as [$action, $with]) {
        $this->actingAs($b->owner)->postJson("{$b->api}/bulk", ['action' => $action, 'conversations' => [$this->a->chat->publicId(), $b->chat->publicId()]] + $with)->assertOk()
            ->assertJsonPath('done', 1)->assertJsonPath('skipped', [['reason' => 'gone', 'count' => 1]]);
    }
    expect($row())->toBe($before);
    app(CurrentWorkspace::class)->run($this->a->ws, function () {
        expect(ConversationEvent::query()->count())->toBe(0)->and(InboxReminder::query()->count())->toBe(0);
    });

    // Ni a una persona ni a un equipo de otro negocio.
    $this->postJson("{$b->api}/bulk", ['action' => 'assign', 'conversations' => [$b->chat->publicId()], 'user_id' => $this->a->owner->publicId()])->assertUnprocessable();
    $this->postJson("{$b->api}/bulk", ['action' => 'assign', 'conversations' => [$b->chat->publicId()], 'team_id' => $this->a->team->publicId()])->assertUnprocessable();
    $this->postJson("{$this->a->api}/bulk", ['action' => 'close', 'conversations' => [$this->a->chat->publicId()]])->assertNotFound();
});

it('lo que se hizo en un negocio no se deshace desde otro, ni por la misma persona', function () {
    $this->b->ws->users()->attach($this->a->owner->id, ['role' => 'owner']);
    $token = $this->actingAs($this->a->owner)->postJson("{$this->a->api}/bulk", ['action' => 'close', 'conversations' => [$this->a->chat->publicId()]])->assertOk()->json('undo');
    $this->postJson("{$this->b->api}/bulk/undo", ['token' => $token])->assertStatus(409);
    expect(app(CurrentWorkspace::class)->run($this->a->ws, fn () => $this->a->chat->fresh()->status))->toBe('closed');
    $this->postJson("{$this->a->api}/bulk/undo", ['token' => $token])->assertOk()->assertJson(['undone' => 1]);
});
