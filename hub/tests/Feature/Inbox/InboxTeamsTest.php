<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Strategies\Blocks\InboxAssignmentBlock;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Equipos y reparto de chats (0.39.0, modulos.md M11): equipos por espacio de trabajo, reglas por canal, número, intención,
 * etiqueta, anuncio y horario hacia una persona o un equipo, «a quien tiene menos», tope de chats abiertos, «al mismo
 * asesor de antes», repartir otra vez un chat que vuelve y la cola del equipo.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->sofia = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->lucia = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
});

function teamsInbound($test, string $text, string $id, string $from = '573001234567')
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

function teamsChat($test): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)->firstOrFail());
}

function teamsOnline($test, User ...$users): void
{
    foreach ($users as $u) {
        app(InboxPresence::class)->heartbeat($test->ws->id, $u->id, true);
    }
}

/** Chats abiertos de otras personas para alguien (para el tope y «a quien tiene menos»). */
function teamsOpenChats($test, User $user, int $n): void
{
    app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $user, $n) {
        foreach (range(1, $n) as $i) {
            $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => "Otro {$i}", 'country' => 'CO']);
            Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id,
                'status' => 'open', 'assignee_id' => $user->id, 'last_message_at' => now()]);
        }
    });
}

function teamsCreate($test, string $name, array $members, string $method = 'round_robin'): string
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/teams", ['name' => $name, 'members' => array_map(fn (User $u) => $u->publicId(), $members), 'method' => $method])
        ->assertCreated()->json('id');
}

function teamsSettings($test, array $rules, array $routing = [], bool $auto = true): void
{
    $test->actingAs($test->owner)->putJson("{$test->api}/settings", ['auto_assign' => $auto, 'rules' => $rules,
        'routing' => array_replace(['method' => 'round_robin', 'max_open' => null, 'sticky' => false, 'reopen_offline' => false], $routing)])->assertOk();
}

/** Un chat de Lucía que se cerró, con ella ya «No disponible»: lo que falta es que el cliente vuelva a escribir. */
function teamsAwayChat($test): Conversation
{
    teamsInbound($test, 'Hola', 'wamid.A0');
    $chat = teamsChat($test);
    $test->actingAs($test->owner)->postJson("{$test->api}/conversations/{$chat->publicId()}/assign", ['user_id' => $test->lucia->publicId()])->assertOk();
    $test->actingAs($test->lucia)->patchJson("{$test->api}/conversations/{$chat->publicId()}", ['status' => 'closed'])->assertOk();
    app(InboxPresence::class)->heartbeat($test->ws->id, $test->lucia->id, false);
    $test->since = (int) DB::table('conversation_events')->max('id');

    return $chat->refresh();
}

/**
 * El cliente vuelve a escribir: de quién queda el chat, los cambios de manos que se ven en su historia y a quién se le avisó.
 *
 * @return array{assignee: string|null, moves: list<string>, notices: list<string>}
 */
function teamsReturn($test, string $text = 'Volví, ¿me ayudan?'): array
{
    Queue::fake([DeliverTeamNotice::class]);
    teamsInbound($test, $text, 'wamid.A1');
    $chat = teamsChat($test);
    expect($chat->status)->toBe('open');

    return [
        'assignee' => $chat->assignee_id,
        'moves' => array_values(DB::table('conversation_events')->where('conversation_id', $chat->id)->where('id', '>', $test->since)
            ->whereIn('kind', ['assigned', 'unassigned', 'team'])->orderBy('id')->pluck('kind')->all()),
        'notices' => Queue::pushed(DeliverTeamNotice::class)->map(fn (DeliverTeamNotice $j): string => (string) $j->notice['kind'])->values()->all(),
    ];
}

it('crea, cambia y borra equipos por espacio de trabajo con quienes atienden la bandeja', function () {
    $this->actingAs($this->sofia)->postJson("{$this->api}/teams", ['name' => 'Ventas', 'members' => [], 'method' => 'round_robin'])->assertForbidden();
    $id = teamsCreate($this, 'Ventas', [$this->sofia, $this->mateo]);
    expect($id)->toStartWith('itm_');

    // Un mismo nombre, alguien que no atiende la bandeja o un reparto que no existe no se guardan.
    $this->actingAs($this->owner)->postJson("{$this->api}/teams", ['name' => ' Ventas ', 'members' => [], 'method' => 'round_robin'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->actingAs($this->owner)->postJson("{$this->api}/teams", ['name' => 'Soporte', 'members' => [$this->viewer->publicId()], 'method' => 'round_robin'])->assertUnprocessable()->assertJsonValidationErrors('members.0');
    $this->actingAs($this->owner)->postJson("{$this->api}/teams", ['name' => 'Soporte', 'members' => [], 'method' => 'random'])->assertUnprocessable()->assertJsonValidationErrors('method');

    // Cualquiera que atiende la bandeja ve los equipos, con quién está disponible y cuántos chats abiertos tiene.
    teamsOnline($this, $this->sofia);
    teamsOpenChats($this, $this->mateo, 2);
    $list = $this->actingAs($this->sofia)->getJson("{$this->api}/teams")->assertOk();
    expect($list->json('data.0.name'))->toBe('Ventas')->and($list->json('data.0.mine'))->toBeTrue()->and($list->json('max'))->toBe(InboxTeam::MAX_PER_WORKSPACE);
    $members = collect($list->json('data.0.members'))->keyBy('id');
    expect($members[$this->sofia->publicId()]['online'])->toBeTrue()->and($members[$this->mateo->publicId()]['open'])->toBe(2);

    $this->actingAs($this->owner)->putJson("{$this->api}/teams/{$id}", ['name' => 'Ventas Bogotá', 'members' => [$this->lucia->publicId()], 'method' => 'least_busy'])->assertOk();
    $team = app(CurrentWorkspace::class)->run($this->ws, fn () => InboxTeam::findByPublicId($id));
    expect($team->name)->toBe('Ventas Bogotá')->and($team->members())->toBe([$this->lucia->id])->and($team->method)->toBe('least_busy');
    expect(DB::table('audit_logs')->where('action', 'inbox.team_saved')->count())->toBe(2);

    // Borrar: el chat sale del equipo y la regla que lo usaba se quita.
    teamsSettings($this, [['when' => ['channel' => 'whatsapp'], 'to' => ['team' => $id]], ['when' => ['intent' => 'complaint'], 'to' => ['user' => $this->sofia->publicId()]]]);
    teamsInbound($this, 'Hola', 'wamid.T1');
    expect(teamsChat($this)->team_id)->toBe($team->id);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/teams/{$id}")->assertOk();
    expect(teamsChat($this)->team_id)->toBeNull();
    $rules = $this->actingAs($this->owner)->getJson("{$this->api}/settings")->assertOk()->json('rules');
    expect($rules)->toHaveCount(1)->and($rules[0]['to'])->toBe(['user' => $this->sofia->publicId()]);
    expect(DB::table('audit_logs')->where('action', 'inbox.team_deleted')->exists())->toBeTrue();
});

it('una regla manda el chat a un equipo, que lo reparte entre sus miembros disponibles', function () {
    $ventas = teamsCreate($this, 'Ventas', [$this->sofia, $this->mateo]);
    teamsSettings($this, [['when' => ['channel' => 'whatsapp', 'account' => $this->wa->publicId()], 'to' => ['team' => $ventas]]]);
    teamsOnline($this, $this->mateo, $this->lucia);

    teamsInbound($this, '¿Tienen la pintura azul?', 'wamid.T2');
    $chat = teamsChat($this);
    expect($chat->assignee_id)->toBe($this->mateo->id)->and($chat->team_id)->not->toBeNull();

    $event = app(CurrentWorkspace::class)->run($this->ws, fn () => ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'assigned')->latest('id')->first());
    expect($event->data)->toBe(['user' => $this->mateo->publicId(), 'team' => $ventas, 'via' => 'team']);

    // La historia lo dice con el nombre del equipo y el motivo; el chat lleva su equipo.
    $detail = $this->actingAs($this->mateo)->getJson("{$this->api}/conversations/{$chat->publicId()}")->assertOk();
    $line = collect($detail->json('events'))->firstWhere('kind', 'assigned');
    expect($line['data']['team'])->toBe('Ventas')->and($line['data']['via'])->toBe('team')->and($detail->json('team.name'))->toBe('Ventas');
});

it('sin nadie disponible el chat espera en la cola del equipo, lo ven sus miembros y se les avisa', function () {
    Queue::fake([DeliverTeamNotice::class]);
    $soporte = teamsCreate($this, 'Soporte', [$this->sofia, $this->mateo]);
    teamsSettings($this, [['when' => ['intent' => 'complaint'], 'to' => ['team' => $soporte]]]);
    teamsOnline($this, $this->lucia); // disponible, pero no es del equipo

    teamsInbound($this, 'Pésimo servicio, mi pedido nunca llegó', 'wamid.T3');
    $chat = teamsChat($this);
    expect($chat->assignee_id)->toBeNull()->and($chat->team_id)->not->toBeNull();
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'conversation.team_queue'
        && collect($j->notice['userIds'])->sort()->values()->all() === collect([$this->sofia->id, $this->mateo->id])->sort()->values()->all());

    // Los miembros lo ven en la lista (filtro por equipo); alguien de fuera del equipo, no.
    $mine = $this->actingAs($this->sofia)->getJson("{$this->api}/conversations?team={$soporte}")->assertOk();
    expect(collect($mine->json('data'))->pluck('id')->all())->toBe([$chat->publicId()])->and(collect($mine->json('teams'))->firstWhere('id', $soporte)['mine'])->toBeTrue();
    $this->actingAs($this->lucia)->getJson("{$this->api}/conversations/{$chat->publicId()}")->assertNotFound();
    expect($this->actingAs($this->lucia)->getJson("{$this->api}/conversations")->assertOk()->json('data'))->toBe([]);

    // Cuando alguien del equipo se conecta y el cliente vuelve a escribir, el chat le llega.
    teamsOnline($this, $this->sofia);
    teamsInbound($this, '¿Hay alguien?', 'wamid.T4');
    expect(teamsChat($this)->assignee_id)->toBe($this->sofia->id);
});

it('«Pasar a un equipo» desde el chat y sacarlo del equipo', function () {
    $ventas = teamsCreate($this, 'Ventas', [$this->mateo]);
    teamsInbound($this, 'Hola', 'wamid.T5');
    $chat = teamsChat($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat->publicId()}/assign", ['user_id' => $this->sofia->publicId()])->assertOk();
    teamsOnline($this, $this->mateo);

    // Sofía no es del equipo: el chat pasa al equipo y ya no lo ve.
    $res = $this->actingAs($this->sofia)->postJson("{$this->api}/conversations/{$chat->publicId()}/team", ['team_id' => $ventas])->assertOk();
    expect($res->json('gone'))->toBeTrue()->and(teamsChat($this)->assignee_id)->toBe($this->mateo->id);

    $this->actingAs($this->mateo)->postJson("{$this->api}/conversations/{$chat->publicId()}/team", ['team_id' => null])->assertOk()->assertJsonPath('team', null);
    expect(teamsChat($this)->team_id)->toBeNull()->and(teamsChat($this)->assignee_id)->toBe($this->mateo->id);
    $this->actingAs($this->mateo)->postJson("{$this->api}/conversations/{$chat->publicId()}/team", ['team_id' => 'itm_01JD3QG7Y2V8K6N4M5P9R0S1T2'])->assertNotFound();
});

it('«a quien tiene menos chats» y el tope de chats abiertos por persona', function () {
    teamsOnline($this, $this->sofia, $this->mateo);
    teamsOpenChats($this, $this->sofia, 2);
    teamsSettings($this, [], ['method' => 'least_busy']);
    teamsInbound($this, 'Hola', 'wamid.T6');
    expect(teamsChat($this)->assignee_id)->toBe($this->mateo->id);
    $event = app(CurrentWorkspace::class)->run($this->ws, fn () => ConversationEvent::query()->where('kind', 'assigned')->latest('id')->first());
    expect($event->data['via'])->toBe('least_busy');

    // Con el tope en 2, Sofía no recibe más; con los dos en el tope, el chat espera sin asignar.
    $chat = teamsChat($this);
    app(CurrentWorkspace::class)->run($this->ws, fn () => $chat->forceFill(['assignee_id' => null])->save());
    teamsOpenChats($this, $this->mateo, 2);
    teamsSettings($this, [], ['method' => 'round_robin', 'max_open' => 2]);
    expect(app(AssignConversation::class)->auto($chat))->toBeNull();
    teamsSettings($this, [], ['method' => 'round_robin', 'max_open' => 3]);
    expect(app(AssignConversation::class)->auto($chat->refresh()))->not->toBeNull();
});

it('«al mismo asesor de antes» y repartir otra vez un chat que vuelve si su persona no está', function () {
    teamsInbound($this, 'Hola', 'wamid.T7');
    $chat = teamsChat($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat->publicId()}/assign", ['user_id' => $this->lucia->publicId()])->assertOk();

    // Sin dueño, con Lucía disponible y «al mismo asesor de antes», le llega a ella aunque los turnos digan otra cosa.
    app(CurrentWorkspace::class)->run($this->ws, fn () => $chat->refresh()->forceFill(['assignee_id' => null])->save());
    teamsOnline($this, $this->sofia, $this->lucia);
    teamsSettings($this, [], ['sticky' => true]);
    expect(app(AssignConversation::class)->auto($chat->refresh()))->toBe($this->lucia->id);
    $event = app(CurrentWorkspace::class)->run($this->ws, fn () => ConversationEvent::query()->where('kind', 'assigned')->latest('id')->first());
    expect($event->data['via'])->toBe('sticky');

    // El chat se cierra; Lucía ya no está y el cliente vuelve: con `reopen_offline` lo toma quien está.
    $this->actingAs($this->lucia)->patchJson("{$this->api}/conversations/{$chat->publicId()}", ['status' => 'closed'])->assertOk();
    app(InboxPresence::class)->heartbeat($this->ws->id, $this->lucia->id, false);
    teamsSettings($this, [], ['reopen_offline' => true]);
    teamsInbound($this, 'Volví, ¿me ayudan?', 'wamid.T8');
    expect(teamsChat($this)->assignee_id)->toBe($this->sofia->id);
});

it('con el reparto apagado, un chat que vuelve sigue a nombre de su asesor aunque no esté', function () {
    teamsAwayChat($this);
    teamsOnline($this, $this->sofia);
    teamsSettings($this, [], ['reopen_offline' => true], auto: false);

    expect(teamsReturn($this))->toBe(['assignee' => $this->lucia->id, 'moves' => [], 'notices' => []]);
});

it('si nadie lo puede tomar, un chat que vuelve sigue a nombre de su asesor, sin movimientos en su historia ni avisos', function (Closure $situation) {
    teamsAwayChat($this);
    $situation($this);

    expect(teamsReturn($this))->toBe(['assignee' => $this->lucia->id, 'moves' => [], 'notices' => []]);
})->with([
    'no hay nadie disponible' => [fn ($t) => teamsSettings($t, [], ['reopen_offline' => true])],
    'quienes están ya llegaron a su tope' => [function ($t) {
        teamsOnline($t, $t->sofia, $t->mateo);
        teamsOpenChats($t, $t->sofia, 1);
        teamsOpenChats($t, $t->mateo, 1);
        teamsSettings($t, [], ['reopen_offline' => true, 'max_open' => 1]);
    }],
    'una regla se lo da a esa misma persona' => [function ($t) {
        teamsOnline($t, $t->sofia);
        teamsSettings($t, [['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $t->lucia->publicId()]]], ['reopen_offline' => true]);
    }],
    'al mismo asesor de antes, que es quien no está' => [fn ($t) => teamsSettings($t, [], ['reopen_offline' => true, 'sticky' => true])],
]);

it('en un equipo donde no hay nadie más, el chat que vuelve sigue a nombre de su asesor', function (bool $member) {
    $ventas = teamsCreate($this, 'Ventas', $member ? [$this->lucia] : []);
    teamsAwayChat($this);
    teamsOnline($this, $this->sofia);
    teamsSettings($this, [['when' => ['channel' => 'whatsapp'], 'to' => ['team' => $ventas]]], ['reopen_offline' => true]);

    // La regla lo pone en el equipo; como nadie más lo podría ver en su cola, no se le quita a quien lo tenía.
    expect(teamsReturn($this))->toBe(['assignee' => $this->lucia->id, 'moves' => ['team'], 'notices' => []]);
    expect(teamsChat($this)->team_id)->not->toBeNull();
})->with(['solo está esa persona' => [true], 'el equipo está vacío' => [false]]);

it('si alguien lo toma, el chat que vuelve pasa directo: una sola línea en su historia y un solo aviso', function () {
    teamsAwayChat($this);
    teamsOnline($this, $this->sofia);
    teamsSettings($this, [], ['reopen_offline' => true]);

    expect(teamsReturn($this))->toBe(['assignee' => $this->sofia->id, 'moves' => ['assigned'], 'notices' => ['conversation.assigned']]);
});

it('si una regla lo manda a un equipo sin nadie disponible, el chat que vuelve espera en la cola del equipo', function () {
    $soporte = teamsCreate($this, 'Soporte', [$this->lucia, $this->mateo]);
    teamsAwayChat($this);
    teamsOnline($this, $this->sofia); // disponible, pero no es del equipo
    teamsSettings($this, [['when' => ['channel' => 'whatsapp'], 'to' => ['team' => $soporte]]], ['reopen_offline' => true]);

    expect(teamsReturn($this))->toBe(['assignee' => null, 'moves' => ['team', 'unassigned'], 'notices' => ['conversation.team_queue']]);
});

it('en un equipo con alguien más disponible, el chat que vuelve pasa a esa persona aunque quien lo tenía sea del equipo', function () {
    $ventas = teamsCreate($this, 'Ventas', [$this->lucia, $this->mateo]);
    teamsAwayChat($this);
    teamsOnline($this, $this->mateo);
    teamsSettings($this, [['when' => ['channel' => 'whatsapp'], 'to' => ['team' => $ventas]]], ['reopen_offline' => true]);

    expect(teamsReturn($this))->toBe(['assignee' => $this->mateo->id, 'moves' => ['team', 'assigned'], 'notices' => ['conversation.assigned']]);
});

it('quien ya no atiende la bandeja no se queda con el chat, esté el reparto prendido o apagado', function (bool $auto, array $moves) {
    teamsAwayChat($this);
    $this->ws->users()->detach($this->lucia->id);
    teamsSettings($this, [], [], auto: $auto);

    expect(teamsReturn($this))->toBe(['assignee' => null, 'moves' => $moves, 'notices' => []]);
})->with(['prendido, sin nadie disponible' => [true, ['unassigned']], 'apagado' => [false, ['unassigned']]]);

it('un chat cuya persona salió del espacio de trabajo vuelve al reparto', function () {
    teamsInbound($this, 'Hola', 'wamid.T9');
    $chat = teamsChat($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat->publicId()}/assign", ['user_id' => $this->lucia->publicId()])->assertOk();
    $this->ws->users()->detach($this->lucia->id);
    teamsOnline($this, $this->mateo);

    teamsInbound($this, '¿Siguen ahí?', 'wamid.T10');
    expect(teamsChat($this)->assignee_id)->toBe($this->mateo->id);
});

it('las reglas: la primera que cumple todo gana, por anuncio y por persona; las de antes se leen igual', function () {
    teamsOnline($this, $this->sofia, $this->mateo);
    // La primera pide un anuncio (no cumple); la segunda, el canal: gana Mateo.
    teamsSettings($this, [
        ['when' => ['from_ad' => true], 'to' => ['user' => $this->sofia->publicId()]],
        ['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->mateo->publicId()]],
    ]);
    teamsInbound($this, 'Hola', 'wamid.T11');
    $chat = teamsChat($this);
    expect($chat->assignee_id)->toBe($this->mateo->id);

    // Llegó de un anuncio en este ciclo: gana la primera.
    app(CurrentWorkspace::class)->run($this->ws, function () use ($chat) {
        $chat->forceFill(['assignee_id' => null])->save();
        DB::table('ad_chat_arrivals')->insert(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'conversation_id' => $chat->id,
            'message_id' => (string) Str::ulid(), 'channel' => 'whatsapp', 'arrived_at' => now()]);
    });
    expect(app(AssignConversation::class)->auto($chat->refresh()))->toBe($this->sofia->id);

    // Una regla de antes de la 0.39.0 guardada tal cual sigue funcionando.
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->settings, ['inbox' => ['auto_assign' => true, 'rules' => [['intent' => 'purchase', 'user' => $this->mateo->publicId()]]]])])->save();
    app(CurrentWorkspace::class)->run($this->ws, fn () => $chat->refresh()->forceFill(['assignee_id' => null, 'intent' => 'purchase'])->save());
    expect(app(AssignConversation::class)->auto($chat->refresh()))->toBe($this->mateo->id);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/settings")->json('rules.0'))->toBe(['when' => ['intent' => 'purchase'], 'to' => ['user' => $this->mateo->publicId()]]);
});

it('valida las reglas y el reparto, y guardar no borra la bienvenida ni la ausencia', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/auto-reply", ['welcome' => ['enabled' => true, 'text' => null], 'away' => ['enabled' => false, 'text' => null], 'reply_minutes' => 30])->assertOk();

    $put = fn (array $rules, array $routing = ['method' => 'round_robin', 'max_open' => null, 'sticky' => false, 'reopen_offline' => false]) => $this->actingAs($this->owner)
        ->putJson("{$this->api}/settings", ['auto_assign' => true, 'rules' => $rules, 'routing' => $routing]);
    $put([['when' => [], 'to' => ['user' => $this->sofia->publicId()]]])->assertUnprocessable()->assertJsonValidationErrors('rules.0');
    $put([['when' => ['channel' => 'whatsapp'], 'to' => []]])->assertUnprocessable()->assertJsonValidationErrors('rules.0');
    $put([['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->viewer->publicId()]]])->assertUnprocessable()->assertJsonValidationErrors('rules.0.to');
    $put([['when' => ['channel' => 'whatsapp'], 'to' => ['team' => 'itm_01JD3QG7Y2V8K6N4M5P9R0S1T2']]])->assertUnprocessable()->assertJsonValidationErrors('rules.0.to');
    $put([['when' => ['account' => 'cha_01JD3QG7Y2V8K6N4M5P9R0S1T2'], 'to' => ['user' => $this->sofia->publicId()]]])->assertUnprocessable()->assertJsonValidationErrors('rules.0.when.account');
    $put([['when' => ['channel' => 'fax'], 'to' => ['user' => $this->sofia->publicId()]]])->assertUnprocessable();
    $put([], ['method' => 'round_robin', 'max_open' => 0, 'sticky' => false, 'reopen_offline' => false])->assertUnprocessable()->assertJsonValidationErrors('routing.max_open');

    $res = $put([['when' => ['hours' => 'out', 'label' => ' VIP '], 'to' => ['user' => $this->sofia->publicId()]]],
        ['method' => 'least_busy', 'max_open' => 15, 'sticky' => true, 'reopen_offline' => true])->assertOk();
    expect($res->json('rules.0.when'))->toBe(['label' => 'VIP', 'hours' => 'out'])
        ->and($res->json('routing'))->toBe(['method' => 'least_busy', 'max_open' => 15, 'sticky' => true, 'reopen_offline' => true])
        ->and($res->json('auto_reply.welcome.enabled'))->toBeTrue()
        ->and(collect($res->json('accounts'))->pluck('id')->all())->toBe([$this->wa->publicId()]);
    expect(DB::table('audit_logs')->where('action', 'inbox.settings_updated')->exists())->toBeTrue();

    // Pausar el reparto desde Estrategias tampoco borra lo demás.
    $this->ws->refresh();
    $ctx = new StrategyContext($this->ws);
    (new ReflectionMethod(InboxAssignmentBlock::class, 'set'))->invoke(app(InboxAssignmentBlock::class), $ctx, false, $this->owner->id);
    $after = $this->actingAs($this->owner)->getJson("{$this->api}/settings")->assertOk();
    expect($after->json('auto_assign'))->toBeFalse()->and($after->json('routing.method'))->toBe('least_busy')->and($after->json('auto_reply.welcome.enabled'))->toBeTrue();
});
