<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\SetInboxStatus;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * El equipo en orden (0.88.0, hub/CLAUDE.md §4): el estado de una persona vale en un negocio y no en otro, y «Ahora», pasar chats y
 * «Avísame» de un negocio no se ven ni se tocan desde otro.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $agent = $this->addMember($ws, WorkspaceRole::Agent);
        $chat = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k, $agent) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "400{$k}", 'config' => []]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO']);

            return Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open',
                'assignee_id' => $agent->id, 'awaiting_since' => now()->subMinutes(30), 'last_inbound_at' => now()->subMinutes(30), 'last_message_at' => now()->subMinutes(30)]);
        });
        $this->{$k} = (object) ['owner' => $owner, 'agent' => $agent, 'ws' => $ws, 'chat' => $chat, 'api' => "/api/w/{$ws->publicId()}/inbox"];
    }
});

it('una pausa en un negocio no apaga a la persona en el otro', function () {
    // La misma persona atiende en los dos.
    $this->b->ws->users()->attach($this->a->agent->id, ['role' => WorkspaceRole::Agent->value]);
    foreach (['a', 'b'] as $k) {
        app(InboxPresence::class)->heartbeat($this->{$k}->ws->id, $this->a->agent->id, true);
    }
    $this->actingAs($this->a->agent)->putJson("{$this->a->api}/status", ['status' => 'lunch'])->assertOk();

    $presence = app(InboxPresence::class);
    expect($presence->isOnline($this->a->ws->id, $this->a->agent->id))->toBeFalse()->and($presence->isOnline($this->b->ws->id, $this->a->agent->id))->toBeTrue()
        ->and($this->actingAs($this->a->agent)->getJson("{$this->b->api}/status")->assertOk()->json('data.status'))->toBeNull()
        ->and(TeamStatus::isOut($this->b->ws->id, $this->a->agent->id))->toBeFalse();
});

it('nadie cambia el estado de una persona de otro negocio', function () {
    app(CurrentWorkspace::class)->run($this->a->ws, fn () => app(SetInboxStatus::class)->handle($this->a->ws->id, $this->a->agent->id, 'available', null, $this->a->agent->id));
    $this->actingAs($this->b->owner)->putJson("{$this->a->api}/people/{$this->a->agent->publicId()}/status", ['status' => 'off'])->assertNotFound();
    $this->actingAs($this->b->owner)->putJson("{$this->b->api}/people/{$this->a->agent->publicId()}/status", ['status' => 'off'])->assertNotFound();
    expect(InboxStatus::query()->withoutGlobalScopes()->get(['workspace_id', 'status'])->toArray())->toBe([['workspace_id' => $this->a->ws->id, 'status' => 'available']]);
});

it('«Ahora» de un negocio no cuenta ni muestra nada del otro', function () {
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/now")->assertNotFound();
    // Misma persona en los dos: en cada uno, sus chats de ese negocio.
    $this->b->ws->users()->attach($this->a->agent->id, ['role' => WorkspaceRole::Agent->value]);
    $now = $this->actingAs($this->a->owner)->getJson("{$this->a->api}/now")->assertOk()->json('data');
    $other = $this->actingAs($this->b->owner)->getJson("{$this->b->api}/now")->assertOk()->json('data');
    expect($now['waiting'])->toMatchArray(['total' => 1])->and(array_column($now['waiting']['rows'], 'id'))->toBe([$this->a->chat->publicId()])
        ->and(array_column($now['people'], 'id'))->not->toContain($this->b->agent->publicId())
        ->and(collect($now['people'])->firstWhere('id', $this->a->agent->publicId()))->toMatchArray(['open' => 1, 'waiting' => 1])
        ->and(collect($other['people'])->firstWhere('id', $this->a->agent->publicId()))->toMatchArray(['open' => 0, 'waiting' => 0]);
    // Los filtros de la lista tampoco cruzan.
    expect($this->actingAs($this->a->owner)->getJson("{$this->a->api}/conversations?assignee={$this->b->agent->publicId()}")->assertOk()->json('data'))->toBe([]);
});

it('nadie pasa, reparte ni deshace chats de otro negocio', function () {
    $people = "now/people/{$this->a->agent->publicId()}/hand-over";
    $team = app(CurrentWorkspace::class)->run($this->a->ws, fn () => InboxTeam::query()->create(['workspace_id' => $this->a->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->a->agent->id], 'method' => 'round_robin']));
    // Desde su negocio, con una persona o un equipo del otro: no hay nada que mover.
    $this->actingAs($this->b->owner)->postJson("{$this->a->api}/{$people}", ['to' => $this->b->agent->publicId()])->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/{$people}", ['to' => $this->b->agent->publicId()])->assertUnprocessable();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/now/share", ['team' => $team->publicId()])->assertNotFound();
    $this->actingAs($this->a->owner)->postJson("{$this->a->api}/{$people}", ['to' => $this->b->agent->publicId()])->assertUnprocessable();
    expect($this->a->chat->fresh()->assignee_id)->toBe($this->a->agent->id);

    $id = $this->actingAs($this->a->owner)->postJson("{$this->a->api}/{$people}", ['to' => $this->a->owner->publicId()])->assertOk()->json('data.id');
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/now/transfers/{$id}/undo")->assertNotFound();
    expect($this->a->chat->fresh()->assignee_id)->toBe($this->a->owner->id)->and($this->b->chat->fresh()->assignee_id)->toBe($this->b->agent->id)
        ->and($this->actingAs($this->b->owner)->getJson("{$this->b->api}/now")->json('data.transfers'))->toBe([]);
});

it('«Avísame» mira solo los chats de su negocio', function () {
    $this->actingAs($this->a->owner)->putJson("{$this->a->api}/now/watch", ['on' => true, 'chats' => 2])->assertOk();
    $this->artisan('igr:inbox:queue-watch')->assertSuccessful();
    expect(DB::table('notices')->where('kind', 'conversation.queue_waiting')->count())->toBe(0); // uno en cada negocio no son dos
    $this->actingAs($this->a->owner)->putJson("{$this->a->api}/now/watch", ['on' => true, 'chats' => 1])->assertOk();
    $this->artisan('igr:inbox:queue-watch')->assertSuccessful();
    expect(DB::table('notices')->where('kind', 'conversation.queue_waiting')->pluck('workspace_id')->all())->toBe([$this->a->ws->id])
        ->and($this->actingAs($this->b->owner)->getJson("{$this->b->api}/now")->json('data.watch.on'))->toBeFalse();
});
