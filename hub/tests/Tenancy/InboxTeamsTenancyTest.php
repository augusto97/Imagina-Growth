<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Equipos de la bandeja (0.39.0, hub/CLAUDE.md §4): los equipos, las reglas y la cola de un espacio de trabajo no se ven,
 * no se cambian ni se usan desde otro.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $agent = $this->addMember($ws, WorkspaceRole::Agent);
        [$chat, $team, $account] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k, $agent) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}", 'config' => []]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO']);
            $team = InboxTeam::query()->create(['workspace_id' => $ws->id, 'name' => "Ventas {$k}", 'member_ids' => [$agent->id], 'method' => 'round_robin']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'team_id' => $team->id, 'last_message_at' => now()]);

            return [$chat, $team, $account];
        });
        $this->{$k} = (object) ['owner' => $owner, 'agent' => $agent, 'ws' => $ws, 'chat' => $chat, 'team' => $team, 'account' => $account,
            'api' => "/api/w/{$ws->publicId()}/inbox"];
    }
});

it('no deja ver, cambiar ni borrar los equipos de otro espacio de trabajo', function () {
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/teams")->assertNotFound();
    $names = collect($this->actingAs($this->b->owner)->getJson("{$this->b->api}/teams")->assertOk()->json('data'))->pluck('name')->all();
    expect($names)->toBe(['Ventas b']);

    $body = ['name' => 'Robado', 'members' => [], 'method' => 'round_robin'];
    $this->actingAs($this->b->owner)->putJson("{$this->b->api}/teams/{$this->a->team->publicId()}", $body)->assertNotFound();
    $this->actingAs($this->b->owner)->deleteJson("{$this->b->api}/teams/{$this->a->team->publicId()}")->assertNotFound();
    expect(InboxTeam::query()->withoutGlobalScopes()->whereKey($this->a->team->id)->value('name'))->toBe('Ventas a');

    // Una persona de A no entra a un equipo de B.
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/teams", ['name' => 'Mezcla', 'members' => [$this->a->agent->publicId()], 'method' => 'round_robin'])
        ->assertUnprocessable()->assertJsonValidationErrors('members.0');
});

it('una regla ni un chat usan el equipo o el número de otro espacio de trabajo', function () {
    $put = fn (array $rule) => $this->actingAs($this->b->owner)->putJson("{$this->b->api}/settings", ['auto_assign' => true, 'rules' => [$rule]]);
    $put(['when' => ['channel' => 'whatsapp'], 'to' => ['team' => $this->a->team->publicId()]])->assertUnprocessable()->assertJsonValidationErrors('rules.0.to');
    $put(['when' => ['account' => $this->a->account->publicId()], 'to' => ['team' => $this->b->team->publicId()]])->assertUnprocessable()->assertJsonValidationErrors('rules.0.when.account');

    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->b->chat->publicId()}/team", ['team_id' => $this->a->team->publicId()])->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->a->chat->publicId()}/team", ['team_id' => $this->b->team->publicId()])->assertNotFound();
    expect(Conversation::query()->withoutGlobalScopes()->whereKey($this->b->chat->id)->value('team_id'))->toBe($this->b->team->id);

    // Ni la acción acepta un equipo de otro espacio de trabajo.
    expect(fn () => app(AssignConversation::class)->toTeam($this->b->chat, $this->a->team, 'system'))->toThrow(InvalidArgumentException::class);
});

it('la cola de un equipo solo la ve su gente, y la lista no muestra los equipos de otro', function () {
    $list = $this->actingAs($this->b->agent)->getJson("{$this->b->api}/conversations")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$this->b->chat->publicId()])
        ->and(collect($list->json('teams'))->pluck('name')->all())->toBe(['Ventas b']);
    $this->actingAs($this->b->agent)->getJson("{$this->a->api}/conversations")->assertNotFound();
    expect($this->actingAs($this->b->agent)->getJson("{$this->b->api}/conversations?team={$this->a->team->publicId()}")->assertOk()->json('data'))->toBe([]);
});
