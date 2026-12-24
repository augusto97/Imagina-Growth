<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Engine\Handlers\AssignAgentHandler;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Jobs\AskIfBack;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Realtime\InboxPeopleChanged;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Messaging\Calls\Support\CallRinging;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\ReleaseMember;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Los estados del equipo (0.88.0, docs/diseno/equipo-en-orden.md §6): Disponible, En pausa, Almuerzo, En reunión y No
 * disponible, con hora de regreso. Valen para todos los aparatos de la persona, y fuera de «Disponible» nada automático le pasa
 * chats ni le suena una llamada: aquí se prueba cada lugar que pregunta quién está.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 13:00:00', 'America/Bogota')); // martes
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
});

/** Las personas tienen la app abierta en este negocio (el latido de su navegador). */
function crewOpen($test, User ...$users): void
{
    foreach ($users as $u) {
        app(InboxPresence::class)->heartbeat($test->ws->id, $u->id, true);
    }
}

/** La persona se pone un estado desde su menú; su celular queda con la app abierta y su marca de latido puesta. */
function crewSet($test, User $user, string $status, array $extra = [])
{
    $response = $test->actingAs($user)->putJson("{$test->api}/status", ['status' => $status] + $extra);
    Cache::put(RedisKey::for($test->ws->id, 'inbox:online:'.$user->id), 1, 120);

    return $response;
}

function crewChat($test, array $with = [], string $name = 'Camila'): Conversation
{
    return ($test->in)(function () use ($test, $with, $name) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'country' => 'CO']);

        return Conversation::query()->create($with + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id,
            'status' => 'open', 'last_message_at' => now(), 'last_inbound_at' => now()]);
    });
}

function crewRouting($test, array $rules = [], array $routing = []): void
{
    $test->actingAs($test->owner)->putJson("{$test->api}/settings", ['auto_assign' => true, 'rules' => $rules,
        'routing' => array_replace(['method' => 'round_robin', 'max_open' => null, 'sticky' => false, 'reopen_offline' => false], $routing)])->assertOk();
}

function crewAuto($test, Conversation $chat, array $among = [], bool $reopened = false): ?string
{
    return ($test->in)(fn () => app(AssignConversation::class)->auto($chat->fresh(), $among, $reopened));
}

it('cada estado propone hasta cuándo: con un toque basta, y la hora propia va en la hora del negocio', function () {
    $status = fn (string $s, array $extra = []) => crewSet($this, $this->laura, $s, $extra)->assertOk()->json('data');

    expect($status('pause')['back_at'])->toBe('2026-11-17T18:15:00+00:00')          // 1:15 p. m. en Bogotá
        ->and($status('lunch')['back_at'])->toBe('2026-11-17T19:00:00+00:00')       // 2:00 p. m.
        ->and($status('meeting', ['minutes' => 30])['back_at'])->toBe('2026-11-17T18:30:00+00:00')
        ->and($status('meeting', ['at' => '15:45'])['back_at'])->toBe('2026-11-17T20:45:00+00:00')
        ->and($status('off', ['minutes' => 30])['back_at'])->toBeNull()
        ->and($status('available')['back_at'])->toBeNull();

    // Un estado que no existe, uno que solo pone la app, menos de 5 minutos o más de 12 horas no se guardan.
    foreach ([['status' => 'fiesta'], ['status' => 'absent'], ['status' => 'pause', 'minutes' => 1], ['status' => 'pause', 'minutes' => 800], ['status' => 'pause', 'at' => '25:00']] as $bad) {
        $this->actingAs($this->laura)->putJson("{$this->api}/status", $bad)->assertUnprocessable();
    }
    // Una hora que ya pasó no se deja para mañana: se dice.
    crewSet($this, $this->laura, 'meeting', ['at' => '12:30'])->assertUnprocessable()->assertJsonValidationErrors('at');
    expect(($this->in)(fn () => InboxStatus::query()->sole())->status)->toBe('available');
});

it('cerca de la medianoche la hora de volver es la del día siguiente, en la zona horaria del negocio', function (string $zone, string $now, string $at, string $utc, string $words) {
    $this->ws->forceFill(['timezone' => $zone])->save();
    $this->travelTo(CarbonImmutable::parse($now, $zone));

    $back = TeamStatus::backAt($this->ws, 'pause', null, $at);
    expect($back->toIso8601String())->toBe($utc)->and(TeamStatus::clock($this->ws, $back))->toBe($words);
})->with([
    'Bogotá' => ['America/Bogota', '2026-11-17 23:50:00', '00:20', '2026-11-18T05:20:00+00:00', 'mañana a las 12:20 a. m.'],
    'Ciudad de México' => ['America/Mexico_City', '2026-11-17 23:50:00', '01:10', '2026-11-18T07:10:00+00:00', 'mañana a la 1:10 a. m.'],
    'la misma tarde en Caracas' => ['America/Caracas', '2026-11-17 13:50:00', '14:30', '2026-11-17T18:30:00+00:00', 'a las 2:30 p. m.'],
]);

it('vale para todos sus aparatos: la pausa del computador apaga el celular que quedó abierto, y el latido nunca cambia el estado', function () {
    crewOpen($this, $this->laura);
    crewSet($this, $this->laura, 'pause')->assertOk();
    $presence = app(InboxPresence::class);
    expect($presence->isOnline($this->ws->id, $this->laura->id))->toBeFalse();

    // El celular, que todavía no se enteró, sigue avisando que está abierta: se le contesta con el estado de verdad.
    $beat = $this->actingAs($this->laura)->postJson("{$this->api}/presence", ['available' => true])->assertOk();
    expect($beat->json('data.status'))->toBe('pause')->and($beat->json('data.back_at'))->toBe('2026-11-17T18:15:00+00:00')
        ->and($presence->isOnline($this->ws->id, $this->laura->id))->toBeFalse()
        // La pausa no cuenta como tiempo conectado.
        ->and(DB::table('inbox_presence_sessions')->where('user_id', $this->laura->id)->whereNull('ended_at')->exists())->toBeFalse();

    // Vuelve en cualquiera de los dos y recibe en los dos.
    crewSet($this, $this->laura, 'available')->assertOk();
    expect($presence->isOnline($this->ws->id, $this->laura->id))->toBeTrue()
        ->and($this->actingAs($this->laura)->getJson("{$this->api}/status")->assertOk()->json('data.status'))->toBe('available');
});

it('sin haber elegido nunca un estado manda el latido, como siempre', function () {
    crewOpen($this, $this->laura);
    $people = app(InboxPresence::class)->people($this->ws->id, [$this->laura->id, $this->mateo->id]);
    expect($people[$this->laura->id])->toMatchArray(['status' => 'available', 'back_at' => null, 'online' => true])
        ->and($people[$this->mateo->id])->toMatchArray(['status' => 'off', 'back_at' => null, 'online' => false])
        ->and($this->actingAs($this->laura)->getJson("{$this->api}/status")->json('data'))->toMatchArray(['status' => null, 'version' => 'none', 'agent' => true, 'team' => true]);
});

it('avisa a los demás aparatos y al equipo con cada cambio, sin decir en qué estado quedó', function () {
    Event::fake([InboxPeopleChanged::class]);
    crewSet($this, $this->laura, 'lunch')->assertOk();
    Event::assertDispatched(InboxPeopleChanged::class, fn (InboxPeopleChanged $e) => $e->broadcastWith() === ['user' => $this->laura->publicId()]
        && $e->broadcastOn()[0]->name === 'private-workspace.'.$this->ws->publicId().'.inbox');
});

it('a la hora de volver pregunta en la app y en el celular, y no la pone disponible sola', function () {
    Queue::fake([AskIfBack::class]);
    crewOpen($this, $this->laura);
    crewSet($this, $this->laura, 'lunch')->assertOk();
    $job = Queue::pushed(AskIfBack::class)->sole();
    expect(CarbonImmutable::instance($job->delay)->toIso8601String())->toBe('2026-11-17T19:00:00+00:00');

    $push = FakePushNotifier::install();
    Event::fake([InboxPeopleChanged::class]);
    $ask = fn () => ($this->in)(fn () => app()->call([$job, 'handle']));
    // Todavía no es la hora.
    $ask();
    expect($push->sent)->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-11-17 14:00:00', 'America/Bogota'));
    $ask();
    $ask(); // la cola lo repite: se pregunta una vez
    expect($push->sent)->toHaveCount(1)
        ->and($push->sent[0])->toMatchArray(['user' => $this->laura->id, 'title' => '¿Ya volviste?', 'body' => 'Estás en «Almuerzo». Mientras tanto no te llegan chats nuevos ni llamadas.', 'url' => "/w/{$this->ws->publicId()}/bandeja"])
        ->and(array_column($push->sent[0]['actions'], 'action'))->toBe(['back', 'more']);
    Event::assertDispatched(InboxPeopleChanged::class);
    expect(($this->in)(fn () => InboxStatus::query()->sole())->status)->toBe('lunch')
        ->and(app(InboxPresence::class)->isOnline($this->ws->id, $this->laura->id))->toBeFalse();
});

it('si volvió antes o pidió más tiempo, la pregunta de antes no llega', function (string $status, array $extra) {
    Queue::fake([AskIfBack::class]);
    crewSet($this, $this->laura, 'lunch')->assertOk();
    $job = Queue::pushed(AskIfBack::class)->sole();
    $this->travel(50)->minutes();
    crewSet($this, $this->laura, $status, $extra)->assertOk();

    $push = FakePushNotifier::install();
    $this->travel(10)->minutes();
    ($this->in)(fn () => app()->call([$job, 'handle']));
    expect($push->sent)->toBe([]);
})->with(['volvió' => ['available', []], '15 minutos más' => ['lunch', ['minutes' => 15]]]);

it('si cambió en otro aparato, un botón viejo no le pisa el estado y dice cómo quedó', function () {
    $seen = crewSet($this, $this->laura, 'lunch')->assertOk()->json('data.version');
    $this->travel(5)->minutes();
    crewSet($this, $this->laura, 'available')->assertOk();

    $res = crewSet($this, $this->laura, 'lunch', ['minutes' => 15, 'seen' => $seen])->assertStatus(409);
    expect($res->json('data.status'))->toBe('available')->and($res->json('message'))->toBe('Ya habías cambiado tu estado en otro dispositivo.')
        ->and(($this->in)(fn () => InboxStatus::query()->sole())->status)->toBe('available');
});

it('una persona que administra cambia el estado de quien se fue con la app en «Disponible», y se le avisa', function () {
    Queue::fake([DeliverTeamNotice::class]);
    crewOpen($this, $this->laura);
    $this->owner->forceFill(['name' => 'Marta'])->save();
    $url = "{$this->api}/people/{$this->laura->publicId()}/status";
    $this->actingAs($this->mateo)->putJson($url, ['status' => 'off'])->assertForbidden();
    $this->actingAs($this->owner)->putJson($url, ['status' => 'off'])->assertOk();

    expect(app(InboxPresence::class)->isOnline($this->ws->id, $this->laura->id))->toBeFalse();
    // Su celular sigue abierto: no vuelve a recibir hasta que ella lo cambie, y ve quién lo hizo.
    $beat = $this->actingAs($this->laura)->postJson("{$this->api}/presence", ['available' => true])->assertOk();
    expect($beat->json('data.status'))->toBe('off')->and($beat->json('data.by'))->toBe('Marta')
        ->and(app(InboxPresence::class)->isOnline($this->ws->id, $this->laura->id))->toBeFalse();
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['title'] === 'Marta te puso en «No disponible»' && $j->notice['userIds'] === [$this->laura->id]);
    expect(AuditLog::query()->where('action', 'inbox.status_changed')->sole()->subject_id)->toBe($this->laura->id);

    // Alguien que no atiende aquí no tiene estado.
    $other = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($this->owner)->putJson("{$this->api}/people/{$other->publicId()}/status", ['status' => 'off'])->assertNotFound();
});

it('si la persona lo cambia mientras alguien lo cambia por ella, gana la persona', function () {
    crewOpen($this, $this->laura);
    // Quien administra abrió el menú cuando Laura no había elegido ningún estado.
    crewSet($this, $this->laura, 'meeting', ['minutes' => 30])->assertOk();
    $this->laura->forceFill(['name' => 'Laura'])->save();
    $res = $this->actingAs($this->owner)->putJson("{$this->api}/people/{$this->laura->publicId()}/status", ['status' => 'off', 'seen' => 'none'])->assertStatus(409);
    expect($res->json('message'))->toBe('Laura acaba de cambiar su estado a «En reunión». Vuelve a la 1:30 p. m.')
        ->and(($this->in)(fn () => InboxStatus::query()->sole())->status)->toBe('meeting');
});

it('ponerla disponible desde afuera no la deja recibiendo si no tiene la app abierta', function () {
    $this->actingAs($this->laura)->putJson("{$this->api}/status", ['status' => 'pause'])->assertOk();
    $this->actingAs($this->owner)->putJson("{$this->api}/people/{$this->laura->publicId()}/status", ['status' => 'available'])->assertOk();
    $people = app(InboxPresence::class)->people($this->ws->id, [$this->laura->id]);
    expect($people[$this->laura->id])->toMatchArray(['status' => 'available', 'back_at' => null, 'online' => false]);
});

/*
 * Cada lugar que pregunta quién está.
 */

dataset('fuera de «Disponible»', ['En pausa' => ['pause'], 'Almuerzo' => ['lunch'], 'En reunión' => ['meeting'], 'No disponible' => ['off']]);

it('el reparto por turnos y «a quien tiene menos» se saltan a quien está fuera, aunque tenga la app abierta', function (string $status) {
    crewOpen($this, $this->laura, $this->mateo);
    crewSet($this, $this->laura, $status)->assertOk();
    crewRouting($this);
    foreach (range(1, 3) as $i) {
        expect(crewAuto($this, crewChat($this, name: "Turno {$i}")))->toBe($this->mateo->id);
    }
    // Mateo ya tiene tres y Laura ninguno: ni así le toca a ella.
    crewRouting($this, [], ['method' => 'least_busy']);
    expect(crewAuto($this, crewChat($this)))->toBe($this->mateo->id);
})->with('fuera de «Disponible»');

it('con el tope lleno de quien sí está, el chat espera sin dueño: no le llega a quien está en pausa', function () {
    crewOpen($this, $this->laura, $this->mateo);
    crewSet($this, $this->laura, 'pause')->assertOk();
    crewRouting($this, [], ['max_open' => 1]);
    expect(crewAuto($this, crewChat($this)))->toBe($this->mateo->id)->and(crewAuto($this, crewChat($this, name: 'Otra')))->toBeNull();
});

it('«al mismo asesor de antes» lo pasa a otra persona si el de antes está fuera', function () {
    crewOpen($this, $this->laura, $this->mateo);
    $chat = crewChat($this);
    ($this->in)(fn () => app(AssignConversation::class)->assign($chat, $this->laura->id, 'system'));
    ($this->in)(fn () => $chat->fresh()->forceFill(['assignee_id' => null])->save());
    crewRouting($this, [], ['sticky' => true]);
    crewSet($this, $this->laura, 'lunch')->assertOk();
    expect(crewAuto($this, $chat))->toBe($this->mateo->id);
});

it('una regla que nombra a una persona fuera de «Disponible» no aplica: decide la siguiente o el reparto', function () {
    crewOpen($this, $this->laura, $this->mateo, $this->owner);
    $rules = [['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->laura->publicId()]], ['when' => ['channel' => 'whatsapp'], 'to' => ['user' => $this->owner->publicId()]]];
    crewRouting($this, $rules);
    crewSet($this, $this->laura, 'meeting')->assertOk();
    expect(crewAuto($this, crewChat($this)))->toBe($this->owner->id);

    crewRouting($this, [$rules[0]]);
    crewSet($this, $this->owner, 'off')->assertOk();
    expect(crewAuto($this, crewChat($this, name: 'Otra')))->toBe($this->mateo->id);

    // Con la app cerrada y sin haber elegido un estado sigue como antes: lo pidió el dueño.
    ($this->in)(fn () => InboxStatus::query()->where('user_id', $this->laura->id)->delete());
    app(InboxPresence::class)->heartbeat($this->ws->id, $this->laura->id, false);
    expect(crewAuto($this, crewChat($this, name: 'Tercera')))->toBe($this->laura->id);
});

it('un equipo con todos fuera deja el chat en su cola y les avisa', function () {
    Queue::fake([DeliverTeamNotice::class]);
    crewOpen($this, $this->laura, $this->mateo, $this->owner);
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Soporte', 'member_ids' => [$this->laura->id, $this->mateo->id], 'method' => 'round_robin']));
    crewRouting($this, [['when' => ['channel' => 'whatsapp'], 'to' => ['team' => $team->publicId()]]]);
    crewSet($this, $this->laura, 'lunch')->assertOk();
    expect(crewAuto($this, crewChat($this)))->toBe($this->mateo->id);

    crewSet($this, $this->mateo, 'pause')->assertOk();
    $chat = crewChat($this, name: 'Otra');
    expect(crewAuto($this, $chat))->toBeNull()->and(($this->in)(fn () => $chat->fresh()->team_id))->toBe($team->id);
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'conversation.team_queue'
        && collect($j->notice['userIds'])->sort()->values()->all() === collect([$this->laura->id, $this->mateo->id])->sort()->values()->all());
});

it('la IA que pasa el chat a ciertas personas elige entre las que sí están', function () {
    crewOpen($this, $this->laura, $this->mateo, $this->owner);
    crewSet($this, $this->laura, 'pause')->assertOk();
    expect(crewAuto($this, crewChat($this), [$this->laura->id, $this->owner->id]))->toBe($this->owner->id);
});

it('un chat que vuelve busca a otra persona si la suya está fuera, y los que ya tiene siguen a su nombre', function () {
    crewOpen($this, $this->laura, $this->mateo);
    $chat = crewChat($this, ['assignee_id' => $this->laura->id]);
    crewRouting($this, [], ['reopen_offline' => true]);
    crewSet($this, $this->laura, 'lunch')->assertOk();

    expect(crewAuto($this, $chat))->toBe($this->laura->id)                       // abierto: sigue con ella
        ->and(crewAuto($this, $chat, reopened: true))->toBe($this->mateo->id);   // estaba cerrado y el cliente volvió
});

it('un chat que pasó el tiempo máximo no se le pasa a quien está fuera', function () {
    crewOpen($this, $this->laura, $this->mateo);
    crewRouting($this);
    $chat = crewChat($this, ['assignee_id' => $this->mateo->id]);
    crewSet($this, $this->laura, 'meeting')->assertOk();
    expect(($this->in)(fn () => app(AssignConversation::class)->reassignLate($chat->fresh())))->toBeNull();

    crewSet($this, $this->laura, 'available')->assertOk();
    expect(($this->in)(fn () => app(AssignConversation::class)->reassignLate($chat->fresh())))->toBe($this->laura->id);
});

it('las llamadas no le suenan', function () {
    crewOpen($this, $this->laura, $this->mateo, $this->owner);
    $chat = crewChat($this, ['assignee_id' => $this->laura->id]);
    $ring = fn (): array => ($this->in)(fn () => app(CallRinging::class)->eligible($chat->fresh()));
    expect($ring())->toEqualCanonicalizing([$this->laura->id, $this->owner->id]);

    crewSet($this, $this->laura, 'meeting')->assertOk();
    expect($ring())->toBe([$this->owner->id]);
});

it('si todo el equipo está fuera, el chat espera sin dueño y la bandeja dice que no hay nadie disponible', function () {
    crewOpen($this, $this->laura, $this->mateo, $this->owner);
    $chat = crewChat($this, ['awaiting_since' => now()->subMinutes(4), 'last_inbound_at' => now()->subMinutes(4)]);
    $nobody = fn (): int => $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->json('counts.nobody');
    expect($nobody())->toBe(0);
    foreach ([$this->laura, $this->mateo, $this->owner] as $u) {
        crewSet($this, $u, 'pause')->assertOk();
        crewOpen($this, $u); // la app sigue abierta
    }
    expect(crewAuto($this, $chat))->toBeNull()->and($nobody())->toBe(1);
});

it('una automatización que asigna a una persona respeta su estado: el chat lo toma quien está', function () {
    crewOpen($this, $this->laura, $this->mateo);
    crewRouting($this);
    $assign = function (Conversation $chat): array {
        $node = ['id' => 'a', 'type' => 'assign_agent', 'config' => ['mode' => 'user', 'user_id' => $this->laura->publicId()]];
        $run = (new FlowRun)->forceFill(['id' => '01JD3QG7Y2V8K6N4M5P9R0S1T2', 'contact_id' => $chat->contact_id, 'is_holdout' => false, 'context' => []]);
        $state = new RunState($this->ws, (new Flow)->forceFill(['id' => '01JD3QG7Y2V8K6N4M5P9R0S1T3']), $run, Graph::fromArray([]), null, 1, null, CarbonImmutable::now());

        return ($this->in)(fn () => app(AssignAgentHandler::class)->handle($state, $node))->details;
    };
    expect($assign(crewChat($this)))->toBe(['conversation' => $this->laura->id]);

    crewSet($this, $this->laura, 'lunch')->assertOk();
    expect($assign(crewChat($this, name: 'Otra')))->toBe(['conversation' => $this->mateo->id]);
    // Un chat que ya tiene a alguien no se mueve.
    expect($assign(crewChat($this, ['assignee_id' => $this->mateo->id], 'Tercera')))->toBe(['conversation' => $this->mateo->id]);
});

it('una persona del equipo sí le puede asignar un chat, viendo por qué no está y hasta cuándo', function () {
    crewOpen($this, $this->laura, $this->mateo);
    crewSet($this, $this->laura, 'lunch')->assertOk();
    $agents = collect($this->actingAs($this->owner)->getJson("{$this->api}/agents")->assertOk()->json('data'))->keyBy('id');
    expect($agents[$this->laura->publicId()])->toMatchArray(['status' => 'lunch', 'back_at' => '2026-11-17T19:00:00+00:00', 'online' => false])
        ->and($agents[$this->mateo->publicId()])->toMatchArray(['status' => 'available', 'back_at' => null, 'online' => true])
        ->and($agents[$this->owner->publicId()])->toMatchArray(['status' => 'off', 'online' => false]);

    $chat = crewChat($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat->publicId()}/assign", ['user_id' => $this->laura->publicId()])->assertOk();
    expect(($this->in)(fn () => $chat->fresh()->assignee_id))->toBe($this->laura->id);

    // Lo mismo en los equipos y en la pantalla de Equipo.
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->laura->id], 'method' => 'round_robin']));
    expect($this->actingAs($this->owner)->getJson("{$this->api}/teams")->json('data.0.members.0'))->toMatchArray(['status' => 'lunch', 'online' => false, 'open' => 1]);
    $members = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/members")->assertOk()->json('members'))->keyBy('id');
    expect($members[$this->laura->publicId()])->toMatchArray(['status' => 'lunch', 'back_at' => '2026-11-17T19:00:00+00:00', 'online' => false]);
});

it('no es vigilancia: una fila por persona que se reemplaza, sin rastro en la actividad, y se borra cuando sale', function () {
    foreach (['lunch', 'available', 'pause', 'meeting', 'available', 'off'] as $status) {
        crewSet($this, $this->laura, $status)->assertOk();
        $this->travel(7)->minutes();
    }
    expect(DB::table('inbox_statuses')->where('user_id', $this->laura->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'like', 'inbox.%')->count())->toBe(0);

    app(ReleaseMember::class)->handle($this->ws, $this->laura);
    expect(DB::table('inbox_statuses')->where('user_id', $this->laura->id)->exists())->toBeFalse();
});

it('quien no atiende en este negocio no tiene estado, y a una persona sola se le dice que no hay equipo', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$this->api}/status")->assertForbidden();
    $solo = $this->workspaceFor($this->userWith2fa(), 'Taller');
    expect($this->actingAs($solo->users()->first())->getJson("/api/w/{$solo->publicId()}/inbox/status")->assertOk()->json('data'))->toMatchArray(['agent' => true, 'team' => false]);
});
