<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Leído» y a quién se le avisa (0.78.0): el contador es de todo el equipo, así que solo lo quita quien atiende el chat;
 * «Marcar como no leído» lo devuelve; y la señal en vivo dice en la cola de qué equipo espera un chat sin dueño.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->chat = fn (array $over = []): Conversation => app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'country' => 'CO'])->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'unread_count' => 3,
        'last_message_at' => now(), ...$over,
    ]));
    $this->unread = fn (Conversation $c): int => (int) DB::table('conversations')->where('id', $c->id)->value('unread_count');
});

it('mirar el chat de otra persona no se lo quita de «No leídos»; abrirlo quien lo atiende, sí', function () {
    $c = ($this->chat)(['assignee_id' => $this->agent->id]);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/read")->assertOk()->assertJson(['read' => false]);
    expect(($this->unread)($c))->toBe(3);
    $this->actingAs($this->agent)->postJson("{$this->api}/conversations/{$c->publicId()}/read")->assertOk()->assertJson(['read' => true]);
    expect(($this->unread)($c))->toBe(0);

    // Sin dueño, o si su dueño ya no está en el equipo, lo marca quien lo abre.
    $free = ($this->chat)();
    $gone = ($this->chat)(['assignee_id' => $this->userWith2fa()->id]);
    foreach ([$free, $gone] as $chat) {
        $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat->publicId()}/read")->assertOk();
        expect(($this->unread)($chat))->toBe(0);
    }
});

it('«Marcar como no leído» lo devuelve a «No leídos», con los permisos del chat', function () {
    $c = ($this->chat)(['assignee_id' => $this->owner->id, 'unread_count' => 0]);
    $this->actingAs($this->agent)->postJson("{$this->api}/conversations/{$c->publicId()}/unread")->assertNotFound();
    $stranger = $this->userWith2fa();
    $other = $this->workspaceFor($stranger);
    $this->actingAs($stranger)->postJson("/api/w/{$other->publicId()}/inbox/conversations/{$c->publicId()}/unread")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/unread")->assertOk();
    expect(($this->unread)($c))->toBe(1)
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/conversations?view=all&unread=1")->assertOk()->json('data.*.id'))->toBe([$c->publicId()]);
});

it('la señal de un chat sin dueño dice en la cola de qué equipo espera, y cada persona sabe cuáles son los suyos', function () {
    $team = app(CurrentWorkspace::class)->run($this->ws, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Soporte', 'member_ids' => [$this->agent->id], 'method' => 'round_robin']));
    $c = ($this->chat)(['team_id' => $team->id]);
    $signal = fn (string $reason, ?string $assignee = null) => (new InboxUpdated($this->ws->id, $c->publicId(), $reason, $assignee))->broadcastWith();

    expect($signal('inbound')['team'] ?? null)->toBe($team->publicId())
        ->and($signal('handoff')['team'] ?? null)->toBe($team->publicId())
        ->and($signal('inbound', $this->agent->id))->not->toHaveKey('team')
        ->and($signal('read'))->not->toHaveKey('team');
    $this->actingAs($this->agent)->getJson("{$this->api}/badge")->assertOk()->assertJson(['teams' => [$team->publicId()]]);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/badge")->assertOk()->json())->not->toHaveKey('teams');
});
