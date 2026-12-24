<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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

it('una respuesta rápida no llega ni cambia los chats de otro negocio, y su envío no se ve desde otro', function () {
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
    [$a, $b] = [$this->a, $this->b];
    $reply = fn ($side, array $with) => $this->actingAs($side->owner)->postJson("{$side->api}/quick-replies", $with + ['shortcut' => 'r'.Str::lower(Str::random(6)), 'title' => 'R'])->assertCreated()->json('id');
    $text = $reply($a, ['body' => 'Hola.']);
    $close = $reply($a, ['body' => '', 'steps' => [['type' => 'close']]]);
    $textB = $reply($b, ['body' => 'Hola.']);
    $closeB = $reply($b, ['body' => '', 'steps' => [['type' => 'close']]]);
    $both = [$a->chat->publicId(), $b->chat->publicId()];
    $status = fn () => app(CurrentWorkspace::class)->run($a->ws, fn () => $a->chat->fresh()->only(['status', 'last_outbound_at']));

    // Los pasos sin mensaje, en un chat y en varios.
    $this->postJson("{$b->api}/conversations/{$a->chat->publicId()}/quick-replies/{$closeB}/run", ['client_id' => (string) Str::uuid()])->assertNotFound();
    $this->postJson("{$b->api}/conversations/{$b->chat->publicId()}/quick-replies/{$close}/run", ['client_id' => (string) Str::uuid()])->assertNotFound();
    $this->postJson("{$b->api}/bulk", ['action' => 'quick_reply', 'quick_reply_id' => $close, 'conversations' => $both])->assertUnprocessable();
    $this->postJson("{$b->api}/bulk", ['action' => 'quick_reply', 'quick_reply_id' => $closeB, 'conversations' => [$a->chat->publicId()]])->assertOk()->assertJsonPath('done', 0)->assertJsonPath('skipped.0.reason', 'gone');

    // El mensaje a varios.
    $this->postJson("{$b->api}/bulk-sends/preview", ['quick_reply_id' => $text, 'conversations' => $both])->assertUnprocessable();
    $preview = $this->postJson("{$b->api}/bulk-sends/preview", ['quick_reply_id' => $textB, 'conversations' => $both])->assertOk();
    expect($preview->json('total'))->toBe(2)->and(collect($preview->json('skipped'))->firstWhere('reason', 'gone'))->toMatchArray(['count' => 1, 'people' => []]);
    $this->postJson("{$b->api}/bulk-sends", ['quick_reply_id' => $textB, 'conversations' => [$a->chat->publicId()], 'key' => (string) Str::uuid()])->assertUnprocessable();
    expect($status())->toBe(['status' => 'open', 'last_outbound_at' => null]);

    // El envío de uno no se ve ni se para desde el otro, aunque sea la misma persona.
    app(CurrentWorkspace::class)->run($a->ws, fn () => $a->chat->forceFill(['window_expires_at' => now()->addHours(20)])->save());
    $id = $this->actingAs($a->owner)->postJson("{$a->api}/bulk-sends", ['quick_reply_id' => $text, 'conversations' => [$a->chat->publicId()], 'key' => (string) Str::uuid()])->assertCreated()->json('send.id');
    $b->ws->users()->attach($a->owner->id, ['role' => 'owner']);
    expect($this->getJson("{$b->api}/bulk-sends")->assertOk()->json('send'))->toBeNull();
    $this->getJson("{$b->api}/bulk-sends/{$id}")->assertNotFound();
    $this->postJson("{$b->api}/bulk-sends/{$id}/stop")->assertNotFound();
    $this->getJson("{$a->api}/bulk-sends/{$id}")->assertOk();
});
