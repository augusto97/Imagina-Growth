<?php

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Los detalles de la bandeja de la 0.81.0 (docs/modulos.md M11): quién escribió el último mensaje de la lista, por qué se
 * reasignó un chat, el recordatorio de un chat cerrado, tomar un chat que otra persona acaba de tomar, las etiquetas que
 * editan dos a la vez y las métricas con fechas propias, su archivo y quienes ya no están en el equipo.
 */
beforeEach(function () {
    $this->setUpMessaging();
    // Martes 17 de noviembre de 2026, 10:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->sofia = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]])]);
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
        'status' => 'open', 'last_message_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay(), 'opened_at' => now()]));
    $this->url = "{$this->api}/conversations/{$this->chat->publicId()}";
});

/** Un mensaje que salió por el chat, con quién lo escribió (null: sin evento, como el de una campaña). */
function idOut($test, ?string $actor, string $source = 'inbox'): void
{
    $test->travel(1)->minutes();
    ($test->in)(function () use ($test, $actor, $source) {
        $m = Message::query()->forceCreate(['workspace_id' => $test->ws->id, 'conversation_id' => $test->chat->id, 'contact_id' => $test->contact->id, 'channel' => 'whatsapp', 'direction' => 'out',
            'kind' => 'service', 'source_type' => $source, 'status' => 'sent', 'payload' => ['type' => 'text', 'text' => 'Hola'], 'idempotency_key' => Str::random(20), 'created_at' => now(), 'queued_at' => now()]);
        if ($actor !== null) {
            ConversationEvent::record($test->ws->id, $test->chat->id, 'message', $actor, ['message' => $m->publicId(), 'type' => 'text']);
        }
    });
}

it('la lista dice quién escribió el último mensaje: «Tú» solo si fue quien la mira', function () {
    $this->sofia->forceFill(['name' => 'Sofía Peña'])->save();
    $preview = fn (User $who) => $this->actingAs($who)->getJson("{$this->api}/conversations")->assertOk()->json('data.0.preview');

    idOut($this, $this->sofia->id);
    expect($preview($this->owner)['author'])->toBe(['kind' => 'user', 'name' => 'Sofía Peña'])
        ->and($preview($this->owner)['by'])->toBeNull();
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $this->sofia->id])->save());
    expect($preview($this->sofia)['author'])->toBe(['kind' => 'me', 'name' => null]);

    // Una campaña no deja evento de autor; una automatización, el suyo.
    idOut($this, null, 'campaign');
    expect($preview($this->owner)['author'])->toBe(['kind' => 'auto', 'name' => null]);
    idOut($this, 'flow', 'flow');
    expect($preview($this->owner)['author'])->toBe(['kind' => 'auto', 'name' => null]);

    idOut($this, 'ai');
    expect($preview($this->owner)['by'])->toBe('ai')->and($preview($this->owner)['author'])->toBeNull();
});

it('un chat que se reasigna porque nadie respondió a tiempo dice por qué', function () {
    ($this->in)(fn () => app(AssignConversation::class)->assign($this->chat, $this->sofia->id, 'system', ['via' => 'late']));

    $event = collect($this->actingAs($this->owner)->getJson($this->url)->assertOk()->json('events'))->firstWhere('kind', 'assigned');
    expect($event['data']['via'])->toBe('late');
});

it('«Recuérdame» en un chat cerrado o en espera lo devuelve a «Abiertas»; uno bloqueado se queda como está', function (string $status, bool $blocked, string $after) {
    $this->actingAs($this->owner)->postJson("{$this->url}/reminders", ['preset' => 'in_1h'])->assertCreated();
    ($this->in)(fn () => $this->chat->forceFill(['status' => $status, 'blocked_at' => $blocked ? now() : null, 'blocked_scope' => $blocked ? 'chat' : null])->save());

    $this->travel(61)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();

    expect($this->chat->fresh()->status)->toBe($after);
    $line = collect($this->actingAs($this->owner)->getJson($this->url)->json('events'))->firstWhere('kind', 'status');
    expect($line['data']['reason'] ?? null)->toBe($after === 'open' ? 'reminder' : null);
    expect(DB::table('notices')->where('kind', 'conversation.reminder')->count())->toBe(1);
})->with([['closed', false, 'open'], ['pending', false, 'open'], ['closed', true, 'closed']]);

it('«Tomar el chat» avisa si otra persona lo acaba de tomar y no se lo quita sin decirlo', function () {
    $this->sofia->forceFill(['name' => 'Sofía Peña'])->save();
    // La dueña lo veía sin asignar; Sofía lo tomó un momento antes.
    ($this->in)(fn () => app(AssignConversation::class)->assign($this->chat, $this->sofia->id, $this->sofia->id));
    $this->actingAs($this->owner)->postJson("{$this->url}/take", ['seen' => null])->assertStatus(409)
        ->assertJsonPath('message', 'Sofía Peña acaba de tomar este chat.');
    expect($this->chat->fresh()->assignee_id)->toBe($this->sofia->id);

    $this->actingAs($this->owner)->postJson("{$this->url}/assign", ['user_id' => $this->owner->publicId(), 'seen' => null])->assertStatus(409);

    // Ya vio que lo tiene Sofía y lo toma igual: es su decisión.
    $this->actingAs($this->owner)->postJson("{$this->url}/take", ['seen' => $this->sofia->publicId()])->assertOk();
    expect($this->chat->fresh()->assignee_id)->toBe($this->owner->id);
});

it('a quien solo ve la cola de su equipo se le dice que otra persona lo tomó, no que el chat no existe', function () {
    ($this->in)(function () {
        $team = InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->sofia->id, $this->mateo->id], 'method' => 'round_robin']);
        $this->chat->forceFill(['team_id' => $team->id, 'assignee_id' => $this->mateo->id])->save();
    });
    $this->actingAs($this->sofia)->postJson("{$this->url}/take", ['seen' => null])->assertStatus(409)
        ->assertJsonPath('message', 'Otra persona de tu equipo acaba de tomar este chat.');
    $this->actingAs($this->sofia)->postJson("{$this->url}/assign", ['user_id' => $this->sofia->publicId(), 'seen' => null])->assertStatus(409);
    // Un chat que no es de su equipo sigue sin existir para esta persona.
    ($this->in)(fn () => $this->chat->fresh()->forceFill(['team_id' => null])->save());
    $this->actingAs($this->sofia)->postJson("{$this->url}/take", ['seen' => null])->assertNotFound();
});

it('dos personas que cambian las etiquetas a la vez no pierden las de la otra', function () {
    ($this->in)(fn () => $this->chat->forceFill(['labels' => ['mayorista']])->save());
    $this->actingAs($this->owner)->patchJson($this->url, ['labels_add' => ['urgente']])->assertOk()->assertJsonPath('labels', ['mayorista', 'urgente']);
    // La otra pantalla todavía mostraba solo «mayorista».
    $this->actingAs($this->owner)->patchJson($this->url, ['labels_add' => ['envío', 'urgente'], 'labels_remove' => ['mayorista']])->assertOk()
        ->assertJsonPath('labels', ['urgente', 'envío']);
    $this->actingAs($this->owner)->patchJson($this->url, ['labels_add' => array_map(fn ($i) => "e{$i}", range(1, 9))])->assertStatus(422);
    // Lo mismo si la IA la pone con una copia vieja del chat.
    ($this->in)(function () {
        $old = Conversation::query()->findOrFail($this->chat->id);
        app(UpdateConversation::class)->changeLabels(Conversation::query()->findOrFail($this->chat->id), ['factura'], [], $this->owner->id);
        app(UpdateConversation::class)->changeLabels($old, ['cotización'], [], 'ai');
    });
    expect($this->chat->fresh()->labels)->toBe(['urgente', 'envío', 'factura', 'cotización']);
});

it('Métricas: las fechas que elige la persona, y quien ya no está sale en el periodo en que atendió', function () {
    $this->sofia->forceFill(['name' => 'Sofía Peña'])->save();
    idOut($this, $this->sofia->id);
    DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('user_id', $this->sofia->id)->delete();
    $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'America/Bogota'));
    $people = fn (string $query) => collect($this->actingAs($this->owner)->getJson("{$this->api}/metrics?{$query}")->assertOk()->json('agents'));

    $november = $people('from=2026-11-01&to=2026-11-17')->firstWhere('id', $this->sofia->publicId());
    expect($november)->toMatchArray(['name' => 'Sofía Peña', 'gone' => true, 'messages' => 1, 'conversations' => 1])
        ->and($people('from=2026-11-01&to=2026-11-17')->firstWhere('id', $this->mateo->publicId())['gone'])->toBeFalse()
        // En los días en que no atendió, no aparece.
        ->and($people('from=2026-11-01&to=2026-11-16')->pluck('id'))->not->toContain($this->sofia->publicId())
        ->and($people('days=30')->pluck('id'))->not->toContain($this->sofia->publicId());

    $this->getJson("{$this->api}/metrics?from=2026-11-01")->assertStatus(422);
    $this->getJson("{$this->api}/metrics?from=2026-11-10&to=2026-11-01")->assertStatus(422);
    $this->getJson("{$this->api}/metrics?from=2025-01-01&to=2026-11-01")->assertStatus(422);

    $csv = $this->get("{$this->api}/metrics/export?from=2026-11-01&to=2026-11-17")->assertOk()->streamedContent();
    expect($csv)->toContain('Desde,2026-11-01')->toContain('Hasta,2026-11-17')->toMatch('/"?Sofía Peña"?,No,1,1/')
        ->and($csv)->not->toContain('Ana');
});

it('Métricas y su archivo son de quien atiende la bandeja', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->getJson("{$this->api}/metrics/export")->assertForbidden();
});
