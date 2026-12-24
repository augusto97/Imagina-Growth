<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\SetInboxStatus;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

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
