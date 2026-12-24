<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationMention;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Nombrar a un compañero (0.88.0, hub/CLAUDE.md §4): un nombramiento vale en el negocio donde se hizo. Nadie nombra a una persona o a un
 * equipo de otro negocio, y quien atiende en dos no se lleva los chats de uno al otro.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $agent = $this->addMember($ws, WorkspaceRole::Agent);
        $agent->forceFill(['name' => "Laura {$k}"])->save();
        [$chat, $team] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k, $agent, $owner) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "500{$k}", 'config' => []]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Cliente {$k}", 'country' => 'CO']);

            return [Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'assignee_id' => $owner->id, 'last_message_at' => now()]),
                InboxTeam::query()->create(['workspace_id' => $ws->id, 'name' => "Ventas {$k}", 'member_ids' => [$agent->id], 'method' => 'round_robin'])];
        });
        $this->{$k} = (object) ['owner' => $owner, 'agent' => $agent, 'ws' => $ws, 'chat' => $chat, 'team' => $team, 'api' => "/api/w/{$ws->publicId()}/inbox"];
    }
});

it('nadie nombra a una persona ni a un equipo de otro negocio', function () {
    $body = '@Laura b y @Ventas b miren, @Laura a también';
    $done = $this->actingAs($this->a->owner)->postJson("{$this->a->api}/conversations/{$this->a->chat->publicId()}/notes", ['body' => $body,
        'mentions' => [$this->b->agent->publicId(), $this->b->team->publicId(), $this->a->agent->publicId()]])->assertCreated()->json();
    // «@Laura» sola es la de este negocio: la de otro no existe aquí.
    expect(ConversationMention::query()->withoutGlobalScopes()->get(['workspace_id', 'user_id'])->toArray())->toBe([['workspace_id' => $this->a->ws->id, 'user_id' => $this->a->agent->id]])
        ->and($done['told'])->not->toContain('Laura b')->not->toContain('Ventas b');
    $this->actingAs($this->b->agent)->getJson("{$this->b->api}/conversations/{$this->a->chat->publicId()}")->assertNotFound();
    $this->actingAs($this->b->agent)->getJson("{$this->a->api}/conversations/{$this->a->chat->publicId()}")->assertNotFound();
});

it('nadie deja notas ni marca como visto un nombramiento desde otro negocio', function () {
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->a->chat->publicId()}/notes", ['body' => '@Laura a mira'])->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->a->api}/conversations/{$this->a->chat->publicId()}/mentions/seen")->assertNotFound();
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/conversations/{$this->a->chat->publicId()}/mentions/seen")->assertNotFound();
});

it('quien atiende en dos negocios abre donde lo nombraron y nada del otro', function () {
    $this->b->ws->users()->attach($this->a->agent->id, ['role' => WorkspaceRole::Agent->value]);
    $this->actingAs($this->a->owner)->postJson("{$this->a->api}/conversations/{$this->a->chat->publicId()}/notes", ['body' => '@Laura a mira'])->assertCreated();
    $list = fn (string $k, string $query = '') => $this->actingAs($this->a->agent)->getJson("{$this->{$k}->api}/conversations{$query}")->assertOk()->json();
    expect(array_column($list('a', '?view=mentioned')['data'], 'id'))->toBe([$this->a->chat->publicId()])
        ->and($list('b', '?view=mentioned')['data'])->toBe([])->and($list('b')['counts']['mentioned'])->toBe(0)->and($list('b')['data'])->toBe([]);
    $this->actingAs($this->a->agent)->getJson("{$this->b->api}/conversations/{$this->b->chat->publicId()}")->assertNotFound();
    app(CurrentWorkspace::class)->run($this->b->ws, function () {
        expect(ConversationMention::chatsOf($this->a->agent->id))->toBe([])->and(ChatAccess::among($this->b->chat, [$this->a->agent->id]))->toBe([])
            ->and(InboxAlerts::canSee($this->b->ws, $this->b->chat, $this->a->agent->id))->toBeFalse();
    });
});
