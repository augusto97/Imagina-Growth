<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\SetInboxStatus;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * La pestaña «Ahora» (0.88.0, docs/diseno/equipo-en-orden.md §5): quién espera, quién atiende y qué hace la IA. Lo que más importa:
 * cada cifra abre exactamente esos chats, y no cuesta una consulta por persona.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
});

/** Un chat abierto en el que el cliente escribió hace tantos minutos y nadie le ha respondido (`waits` false: ya le respondieron). */
function nowChat($test, string $name, int $minutes, array $with = [], bool $waits = true): Conversation
{
    return ($test->in)(function () use ($test, $name, $minutes, $with, $waits) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'country' => 'CO']);

        return Conversation::query()->create($with + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => 'open', 'ai_mode' => 'off',
            'awaiting_since' => $waits ? now()->subMinutes($minutes) : null, 'last_inbound_at' => now()->subMinutes($minutes), 'last_message_at' => now()->subMinutes($waits ? $minutes : 1)]);
    });
}

function nowGet($test, ?User $as = null): array
{
    Cache::forget(RedisKey::for($test->ws->id, 'inbox:now'));

    return $test->actingAs($as ?? $test->owner)->getJson("{$test->api}/now")->assertOk()->json('data');
}

/** Los chats que abre una cifra, en el orden de la lista (todas las páginas). */
function nowList($test, string $query): array
{
    $ids = [];
    $before = '';
    do {
        $page = $test->actingAs($test->owner)->getJson("{$test->api}/conversations?{$query}".($before !== '' ? '&before='.urlencode($before) : ''))->assertOk()->json();
        array_push($ids, ...array_column($page['data'], 'id'));
        $before = (string) ($page['next_before'] ?? '');
    } while ($before !== '');

    return $ids;
}

function nowAgentOn($test, array $extra = []): void
{
    FakeAiGateway::install();
    ($test->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $test->ws->id], $extra + ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    Cache::forget(RedisKey::for($test->ws->id, 'inbox:ai-answers'));
}

function nowPerson(array $now, User $user): array
{
    return collect($now['people'])->firstWhere('id', $user->publicId());
}

it('cada cifra abre exactamente esos chats: los que llevan mucho, los de cada persona, los de nadie y los de cada equipo', function () {
    nowAgentOn($this);
    $ventas = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->laura->id], 'method' => 'round_robin']));
    $l1 = nowChat($this, 'Ana', 40, ['assignee_id' => $this->laura->id]);
    nowChat($this, 'Beto', 14, ['assignee_id' => $this->laura->id]);                                                 // espera, pero menos de 15
    $m1 = nowChat($this, 'Caro', 16, ['assignee_id' => $this->mateo->id]);
    $free = nowChat($this, 'Dani', 20);
    $queued = nowChat($this, 'Eva', 90, ['team_id' => $ventas->id]);
    // La IA lo pasó a una persona y le siguió contestando: no tiene `awaiting_since`, y sigue esperando desde que escribió.
    $handed = nowChat($this, 'Fabio', 25, ['assignee_id' => $this->mateo->id, 'ai_mode' => 'auto', 'ai_hold' => 'handoff'], false);
    nowChat($this, 'Gil', 5, ['ai_mode' => 'auto', 'ai_hold' => 'review', 'assignee_id' => $this->mateo->id]);       // espera su aprobación
    // Los que no esperan a nadie: ya le respondieron, en espera, cerrado, un familiar y uno que acaba de escribirle a la IA.
    nowChat($this, 'Hugo', 60, ['assignee_id' => $this->laura->id], false);
    nowChat($this, 'Iris', 300, ['assignee_id' => $this->laura->id, 'status' => 'pending']);
    nowChat($this, 'Jaime', 300, ['assignee_id' => $this->laura->id, 'status' => 'closed']);
    $family = nowChat($this, 'Mamá', 300, ['assignee_id' => $this->laura->id]);
    DB::table('contacts')->where('id', $family->contact_id)->update(['relationship' => 'personal']);
    $fresh = nowChat($this, 'Karen', 1, ['ai_mode' => 'auto']);

    $now = nowGet($this);
    expect($now['minutes'])->toBe(15)
        ->and($now['waiting'])->toMatchArray(['total' => 7, 'late' => 5, 'since' => now()->subMinutes(90)->toIso8601String()]);

    // «5 clientes llevan más de 15 minutos»: esos cinco, en el mismo orden (el que más lleva, primero).
    $late = [$queued, $l1, $handed, $free, $m1];
    expect(nowList($this, 'view=needs_person&sort=waiting&waited=15'))->toBe(array_map(fn ($c) => $c->publicId(), $late))
        ->and(array_column(array_filter($now['waiting']['rows'], fn (array $r) => $r['late']), 'id'))->toBe(array_map(fn ($c) => $c->publicId(), $late))
        ->and(array_column($now['waiting']['rows'], 'name'))->toBe(['Eva', 'Ana', 'Fabio', 'Dani', 'Caro', 'Beto', 'Gil'])
        ->and($now['waiting']['rows'][1])->toMatchArray(['since' => now()->subMinutes(40)->toIso8601String(), 'channel' => 'whatsapp', 'team' => null,
            'assignee' => ['id' => $this->laura->publicId(), 'name' => $this->laura->name]])
        ->and($now['waiting']['rows'][0])->toMatchArray(['assignee' => null, 'team' => 'Ventas'])
        ->and($now['waiting']['rows'][2])->toMatchArray(['hold' => 'handoff', 'since' => now()->subMinutes(25)->toIso8601String()]);
    // Todos los que esperan: el número de la lista y el del menú.
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/conversations?view=needs_person")->assertOk()->json();
    expect(nowList($this, 'view=needs_person'))->toHaveCount(7)->and($list['counts']['needs_person'])->toBe(7)
        ->and($list['next_waiting'])->toBe($now['waiting']['rows'][0]['id'])
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/badge")->assertOk()->json('waiting'))->toBe(7);

    // De cada persona: los que tiene abiertos y los que le esperan.
    foreach ([[$this->laura, 3, 2, 1, 40], [$this->mateo, 3, 3, 2, 25]] as [$person, $open, $waiting, $over, $minutes]) {
        $row = nowPerson($now, $person);
        expect($row)->toMatchArray(['open' => $open, 'waiting' => $waiting, 'late' => $over, 'since' => now()->subMinutes($minutes)->toIso8601String()])
            ->and(nowList($this, "assignee={$person->publicId()}"))->toHaveCount($open)
            ->and(nowList($this, "view=needs_person&assignee={$person->publicId()}"))->toHaveCount($waiting)
            ->and(nowList($this, "view=needs_person&waited=15&assignee={$person->publicId()}"))->toHaveCount($over);
    }
    // De nadie, y en la cola del equipo (también en Ajustes → Equipos).
    expect($now['ownerless'])->toBe(['waiting' => 2, 'late' => 2, 'since' => now()->subMinutes(90)->toIso8601String()])
        ->and(nowList($this, 'view=needs_person&sort=waiting&assignee=none'))->toBe([$queued->publicId(), $free->publicId()])
        ->and($now['teams'])->toBe([['id' => $ventas->publicId(), 'name' => 'Ventas', 'online' => 0, 'waiting' => 1, 'late' => 1, 'since' => now()->subMinutes(90)->toIso8601String()]])
        ->and(nowList($this, "view=needs_person&assignee=none&team={$ventas->publicId()}"))->toBe([$queued->publicId()])
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/teams")->assertOk()->json('data.0.waiting'))->toBe(1);
    // La IA, sola: el que acaba de escribir.
    expect($now['ai'])->toBe(['state' => 'auto', 'reason' => null, 'team_hours' => false, 'alone' => 1])
        ->and(nowList($this, 'ai_alone=1'))->toBe([$fresh->publicId()]);
});

it('donde la IA le pregunta algo al equipo espera una persona: lo cuentan igual «Ahora», la lista, el menú, el Inicio, «Pasar sus chats» y «Avísame»', function () {
    nowAgentOn($this);
    // La IA le dijo «te confirmo»: el chat no tiene mensajes sin responder, pero el cliente espera lo que conteste el equipo.
    $asks = nowChat($this, 'Ana', 20, ['assignee_id' => $this->laura->id, 'ai_mode' => 'auto'], false);
    $answered = nowChat($this, 'Beto', 20, ['assignee_id' => $this->laura->id, 'ai_mode' => 'auto'], false);
    foreach ([[$asks, 'pending'], [$answered, 'answered']] as [$chat, $status]) {
        ($this->in)(fn () => TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'contact_id' => $chat->contact_id,
            'question' => '¿Queda talla 38?', 'context' => '', 'reusable' => false, 'status' => $status, 'due_at' => now()->addMinutes(10), 'answered_at' => $status === 'answered' ? now() : null]));
    }

    $now = nowGet($this);
    expect($now['waiting'])->toMatchArray(['total' => 1, 'late' => 1, 'since' => now()->subMinutes(20)->toIso8601String()])
        ->and($now['waiting']['rows'])->toHaveCount(1)->and($now['waiting']['rows'][0])->toMatchArray(['id' => $asks->publicId(), 'asks' => true, 'hold' => null])
        ->and(nowPerson($now, $this->laura))->toMatchArray(['open' => 2, 'waiting' => 1, 'late' => 1])
        // La IA sola atiende el otro: en este necesita a alguien.
        ->and($now['ai']['alone'])->toBe(1)->and(nowList($this, 'ai_alone=1'))->toBe([$answered->publicId()])
        ->and(nowList($this, 'view=needs_person&waited=15'))->toBe([$asks->publicId()]);
    $rows = collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->json('data'))->pluck('waiting_since', 'id')->all();
    expect($rows)->toEqual([$asks->publicId() => now()->subMinutes(20)->toIso8601String(), $answered->publicId() => null])
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$asks->publicId()}")->assertOk()->json('waiting_since'))->toBe(now()->subMinutes(20)->toIso8601String())
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/badge")->assertOk()->json('waiting'))->toBe(1)
        ->and($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home")->assertOk()->json('conversations.waiting.count'))->toBe(1);

    // «Avísame» lo cuenta, y «Pasar sus chats», solo los que esperan, pasa ese.
    $this->actingAs($this->owner)->putJson("{$this->api}/now/watch", ['on' => true, 'chats' => 1, 'minutes' => 15])->assertOk();
    $this->artisan('igr:inbox:queue-watch')->assertSuccessful();
    expect(($this->in)(fn () => Notice::query()->where('kind', 'conversation.queue_waiting')->count()))->toBe(1);
    $this->actingAs($this->owner)->postJson("{$this->api}/now/people/{$this->laura->publicId()}/hand-over", ['to' => $this->mateo->publicId(), 'only' => 'waiting'])->assertSuccessful();
    expect($asks->fresh()?->assignee_id)->toBe($this->mateo->id)->and($answered->fresh()?->assignee_id)->toBe($this->laura->id);
});

it('cada fila de la lista dice el mismo tiempo que «Ahora», y nada si el cliente no espera a una persona', function () {
    nowAgentOn($this);
    nowChat($this, 'Ana', 40);
    nowChat($this, 'Beto', 25, ['ai_mode' => 'auto', 'ai_hold' => 'handoff'], false);   // la IA lo pasó y le siguió contestando
    $caro = nowChat($this, 'Caro', 20, ['ai_mode' => 'auto']);                           // la IA no le respondió
    nowChat($this, 'Dani', 1, ['ai_mode' => 'auto']);                                    // todavía le toca a la IA
    nowChat($this, 'Eva', 60, [], false);                                                // ya le respondieron
    nowChat($this, 'Fabio', 300, ['status' => 'pending']);
    $family = nowChat($this, 'Mamá', 300);
    DB::table('contacts')->where('id', $family->contact_id)->update(['relationship' => 'personal']);

    $rows = [];
    foreach (['all', 'personal'] as $view) {
        array_push($rows, ...$this->actingAs($this->owner)->getJson("{$this->api}/conversations?status=all&view={$view}")->assertOk()->json('data'));
    }
    $said = collect($rows)->pluck('waiting_since', 'contact.name')->all();
    $ago = fn (int $minutes): string => now()->subMinutes($minutes)->toIso8601String();
    expect($said)->toEqual(['Ana' => $ago(40), 'Beto' => $ago(25), 'Caro' => $ago(20), 'Dani' => null, 'Eva' => null, 'Fabio' => null, 'Mamá' => null])
        ->and(collect(nowGet($this)['waiting']['rows'])->pluck('since', 'name')->all())->toEqual(array_filter($said))
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$caro->publicId()}")->assertOk()->json('waiting_since'))->toBe($ago(20));

    // Dos minutos después la IA sigue sin responderle a Dani: ya espera a una persona.
    $this->travel(2)->minutes();
    $dani = collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->json('data'))->firstWhere('contact.name', 'Dani');
    expect($dani['waiting_since'])->toBe($ago(3))->and(collect(nowGet($this)['waiting']['rows'])->pluck('since', 'name')->all())->toHaveKey('Dani', $ago(3));
});

it('muestra los diez que más llevan y la lista sigue el mismo orden por páginas, con los que la IA pasó en su lugar', function () {
    foreach (range(1, 34) as $i) {
        // Uno de cada tres lo pasó la IA y le siguió contestando.
        nowChat($this, "Cliente {$i}", 10 + $i * 3, $i % 3 === 0 ? ['ai_mode' => 'auto', 'ai_hold' => 'handoff'] : [], $i % 3 !== 0);
    }
    $now = nowGet($this);
    $list = nowList($this, 'view=needs_person&sort=waiting');
    expect($now['waiting']['total'])->toBe(34)->and($list)->toHaveCount(34)->and(count(array_unique($list)))->toBe(34)
        ->and(array_column($now['waiting']['rows'], 'id'))->toBe(array_slice($list, 0, 10))
        ->and($now['waiting']['rows'][0]['name'])->toBe('Cliente 34')
        ->and($now['waiting']['rows'][1]['name'])->toBe('Cliente 33')   // de los que pasó la IA
        ->and(count(nowList($this, 'view=needs_person&sort=waiting&waited=15')))->toBe($now['waiting']['late']);
});

it('«llevan mucho» es el tiempo máximo de respuesta del negocio, si lo tiene', function () {
    nowChat($this, 'Ana', 40);
    nowChat($this, 'Beto', 20);
    $service = fn (bool $on) => $this->actingAs($this->owner)->putJson("{$this->api}/service", ['response' => ['enabled' => $on, 'minutes' => 30, 'hours_only' => true, 'reassign' => false],
        'rating' => ['enabled' => false], 'idle' => ['enabled' => false, 'remind' => true, 'remind_hours' => 4, 'close_hours' => 12, 'text' => null]])->assertOk();
    $service(true);
    expect(nowGet($this))->toMatchArray(['minutes' => 30])->and(nowGet($this)['waiting']['late'])->toBe(1);
    $service(false);
    expect(nowGet($this)['minutes'])->toBe(15)->and(nowGet($this)['waiting']['late'])->toBe(2);
});

it('dice en qué anda cada persona, cuántos chats tiene y el tope, sin decir desde cuándo está en pausa', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['auto_assign' => true, 'rules' => [], 'routing' => ['method' => 'round_robin', 'max_open' => 10, 'sticky' => false, 'reopen_offline' => false]])->assertOk();
    app(InboxPresence::class)->heartbeat($this->ws->id, $this->mateo->id, true);
    $row = ($this->in)(fn () => app(SetInboxStatus::class)->handle($this->ws->id, $this->laura->id, 'lunch', CarbonImmutable::now()->addHour(), $this->laura->id));
    $left = $this->addMember($this->ws, WorkspaceRole::Agent);
    nowChat($this, 'Ana', 30, ['assignee_id' => $left->id]);
    $this->ws->users()->updateExistingPivot($left->id, ['role' => WorkspaceRole::Viewer->value]);

    $now = nowGet($this);
    expect($now['max_open'])->toBe(10)->and($now['online'])->toBe(1)
        ->and(nowPerson($now, $this->laura))->toMatchArray(['status' => 'lunch', 'back_at' => now()->addHour()->toIso8601String(), 'online' => false, 'me' => false, 'version' => TeamStatus::version($row)])
        ->and(nowPerson($now, $this->mateo))->toMatchArray(['status' => 'available', 'back_at' => null, 'online' => true, 'open' => 0])
        ->and(nowPerson($now, $this->owner))->toMatchArray(['me' => true, 'status' => 'off', 'version' => 'none'])
        // Cambió de rol y ya no atiende, pero alguien sigue esperando a su nombre: se ve, para pasarlo.
        ->and(nowPerson($now, $left))->toMatchArray(['status' => null, 'open' => 1, 'waiting' => 1])
        ->and(json_encode($now['people']))->not->toContain($row->since->toIso8601String());
});

it('dice si la IA está apagada, sugiere, no puede responder o a esta hora le toca al equipo', function () {
    expect(nowGet($this)['ai'])->toBe(['state' => 'off', 'reason' => null, 'team_hours' => false, 'alone' => 0]);

    nowAgentOn($this, ['default_mode' => 'assist']);
    expect(nowGet($this)['ai'])->toMatchArray(['state' => 'assist', 'alone' => 0]);

    // Uno que alguien le dio a la IA a mano, otro que atiende por los ajustes y tres que no: lo tomó el equipo, el cliente no escribe hace días y uno que espera.
    nowAgentOn($this);
    $given = nowChat($this, 'Ana', 30, ['ai_mode' => 'auto', 'ai_hold' => 'person'], false);
    $auto = nowChat($this, 'Beto', 10, ['ai_mode' => 'auto'], false);
    nowChat($this, 'Caro', 10, ['ai_mode' => 'off', 'ai_hold' => 'team'], false);
    nowChat($this, 'Dani', 60 * 24 * 3, ['ai_mode' => 'auto'], false);
    nowChat($this, 'Eva', 10, ['ai_mode' => 'auto']);
    expect(nowGet($this)['ai'])->toBe(['state' => 'auto', 'reason' => null, 'team_hours' => false, 'alone' => 2])
        ->and(collect(nowList($this, 'ai_alone=1'))->sort()->values()->all())->toBe(collect([$given->publicId(), $auto->publicId()])->sort()->values()->all());

    // Solo fuera del horario: el martes a las 10 responde el equipo; a las 9 de la noche, ella.
    nowAgentOn($this, ['attention' => ['when' => 'out_of_hours']]);
    expect(nowGet($this)['ai']['team_hours'])->toBeTrue();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 21:00:00', 'America/Bogota'));
    expect(nowGet($this)['ai'])->toMatchArray(['state' => 'auto', 'team_hours' => false]);

    // Prendida y sin poder responder: con el motivo, y no atiende ningún chat.
    config(['igr-ai.monthly_budget_usd' => 0]);
    Cache::flush();
    expect(nowGet($this)['ai'])->toBe(['state' => 'no_ai', 'reason' => 'plan', 'team_hours' => false, 'alone' => 0]);
});

it('solo la ve quien ve todos los chats', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $analyst = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($this->laura)->getJson("{$this->api}/now")->assertForbidden();
    $this->actingAs($analyst)->getJson("{$this->api}/now")->assertForbidden();
    expect($this->actingAs($marketing)->getJson("{$this->api}/now")->assertOk()->json('data.can.status'))->toBeFalse()
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/now")->assertOk()->json('data.can.status'))->toBeTrue();
});

it('no hace una consulta por persona ni por chat, y lo pesado se recuerda unos segundos sin datos personales', function () {
    $count = function (): int {
        Cache::forget(RedisKey::for($this->ws->id, 'inbox:now'));
        $n = 0;
        $listening = true;
        DB::listen(function () use (&$n, &$listening) {
            $n += $listening ? 1 : 0;
        });
        $this->actingAs($this->owner)->getJson("{$this->api}/now")->assertOk();
        $listening = false;

        return $n;
    };
    nowChat($this, 'Zoraida', 30, ['assignee_id' => $this->laura->id]);
    $few = $count();
    foreach (range(1, 28) as $i) {
        $person = $this->addMember($this->ws, WorkspaceRole::Agent);
        ($this->in)(fn () => app(SetInboxStatus::class)->handle($this->ws->id, $person->id, $i % 2 ? 'lunch' : 'available', null, $person->id));
        foreach (range(1, 4) as $j) {
            nowChat($this, Str::random(8), $i + $j, ['assignee_id' => $person->id]);
        }
    }
    expect($count())->toBeLessThanOrEqual($few + 1)->and($few)->toBeLessThan(30);

    // Se recuerda: dentro de los 5 segundos, otro que la abre no vuelve a contar.
    $cached = Cache::get(RedisKey::for($this->ws->id, 'inbox:now'));
    expect($cached['waiting']['total'])->toBe(113)->and(json_encode($cached))->not->toContain('Zoraida');
    nowChat($this, 'Recién', 60);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/now")->json('data.waiting.total'))->toBe(113);
    $this->travel(6)->seconds();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/now")->json('data.waiting.total'))->toBe(114);
});

it('el tope cuenta los mismos chats que se ven al abrir los de una persona: sin los de familia', function () {
    $mine = nowChat($this, 'Ana', 10, ['assignee_id' => $this->laura->id]);
    $family = nowChat($this, 'Mamá', 10, ['assignee_id' => $this->laura->id]);
    DB::table('contacts')->where('id', $family->contact_id)->update(['relationship' => 'personal']);
    expect(($this->in)(fn () => AssignConversation::openCounts($this->ws->id, [$this->laura->id])))->toBe([$this->laura->id => 1])
        ->and(nowList($this, "assignee={$this->laura->publicId()}"))->toBe([$mine->publicId()])
        ->and(nowPerson(nowGet($this), $this->laura)['open'])->toBe(1);
});
