<?php

use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Data\AiUsage;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Http\Middleware\MemoizeSafeRequests;
use App\Support\Cache\RequestMemo;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * La memoria de una petición de lectura (auditoría de rendimiento, docs/rendimiento.md): solo guarda mientras
 * `MemoizeSafeRequests` la enciende en un GET o HEAD de la API, se vacía al responder y quien escribe borra lo suyo.
 * Fuera de eso (jobs, comandos, peticiones que escriben) todo se calcula de nuevo.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
});

afterEach(fn () => RequestMemo::current()->disable());

/** Consultas de MariaDB que hace `$fn` a la tabla `$table`. */
function memoQueries(string $table, callable $fn): int
{
    $n = 0;
    DB::listen(function ($q) use (&$n, $table) {
        if (str_contains($q->sql, "from `{$table}`")) {
            $n++;
        }
    });
    $fn();

    return $n;
}

it('apagada calcula siempre; encendida guarda (también un null), respeta el tope por bucket y se vacía al apagarse', function () {
    $memo = RequestMemo::current();
    $calls = 0;
    $fn = function () use (&$calls) {
        $calls++;

        return null;
    };
    $memo->remember('b', 'k', $fn);
    $memo->remember('b', 'k', $fn);
    expect($calls)->toBe(2)->and($memo->has('b', 'k'))->toBeFalse();

    $memo->enable();
    $memo->remember('b', 'k', $fn);
    $memo->remember('b', 'k', $fn);
    expect($calls)->toBe(3)->and($memo->has('b', 'k'))->toBeTrue();

    foreach (['x', 'y', 'z'] as $k) {
        $memo->remember('t', $k, fn () => $k, 2);
    }
    expect($memo->has('t', 'x'))->toBeFalse()->and($memo->get('t', 'z'))->toBe('z');

    $memo->remember('big', 'k', fn () => range(1, 10), 4, fn (array $v) => count($v) < 5);
    expect($memo->has('big', 'k'))->toBeFalse();

    $memo->forget('t', 'z');
    expect($memo->has('t', 'z'))->toBeFalse()->and($memo->has('t', 'y'))->toBeTrue();

    $memo->disable();
    expect($memo->enabled())->toBeFalse()->and($memo->has('b', 'k'))->toBeFalse();
});

it('el middleware la enciende solo en GET y HEAD y la apaga al terminar, también si la petición falla', function () {
    $middleware = app(MemoizeSafeRequests::class);
    $seen = null;
    $next = function () use (&$seen) {
        $seen = RequestMemo::current()->enabled();

        return new Response('ok');
    };

    $middleware->handle(Request::create('/api/me', 'GET'), $next);
    expect($seen)->toBeTrue()->and(RequestMemo::current()->enabled())->toBeFalse();

    $middleware->handle(Request::create('/api/me', 'HEAD'), $next);
    expect($seen)->toBeTrue();

    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        $middleware->handle(Request::create('/api/x', $method), $next);
        expect($seen)->toBeFalse();
    }

    expect(fn () => $middleware->handle(Request::create('/api/me', 'GET'), function () {
        RequestMemo::current()->put('b', 'k', 1);
        throw new RuntimeException('falla');
    }))->toThrow(RuntimeException::class);
    expect(RequestMemo::current()->enabled())->toBeFalse()->and(RequestMemo::current()->has('b', 'k'))->toBeFalse();

    // Una petición de lectura de verdad deja la memoria apagada y vacía al responder.
    $this->actingAs($this->owner->fresh())->getJson('/api/me')->assertOk();
    expect(RequestMemo::current()->enabled())->toBeFalse();
});

it('la configuración del agente se lee una vez por petición, cada quien recibe su copia y guardarla la vuelve a leer', function () {
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    RequestMemo::current()->enable();

    ($this->in)(function () {
        $n = memoQueries('ai_agent_settings', function () use (&$first, &$second) {
            $first = AgentSettings::current($this->ws->id);
            $second = AgentSettings::current($this->ws->id);
        });
        expect($n)->toBe(1)->and($first)->not->toBe($second);

        $first->default_mode = 'suggest';
        expect(AgentSettings::current($this->ws->id)->default_mode)->toBe('auto');

        $first->save();
        expect(memoQueries('ai_agent_settings', fn () => expect(AgentSettings::current($this->ws->id)->default_mode)->toBe('suggest')))->toBe(1);
    });
});

it('si la IA está disponible se pregunta una vez por petición y gastar IA lo vuelve a preguntar', function () {
    $memo = RequestMemo::current();
    $memo->enable();
    $memo->put(AiAvailability::MEMO_BUCKET, (string) $this->ws->id, 'guardado');
    expect(app(AiAvailability::class)->reason((string) $this->ws->id))->toBe('guardado');

    app(AiMeter::class)->record((string) $this->ws->id, 'agent', 'modelo', new AiUsage(inputTokens: 10, outputTokens: 5, costUsd: 0.001, requests: 1));
    expect($memo->has(AiAvailability::MEMO_BUCKET, (string) $this->ws->id))->toBeFalse();
});

it('los equipos de una persona se leen una vez por petición y crear un equipo los vuelve a leer', function () {
    RequestMemo::current()->enable();
    $userId = (string) $this->owner->id;
    ($this->in)(function () use ($userId) {
        expect(memoQueries('inbox_teams', function () use ($userId) {
            expect(InboxTeam::idsOf($userId))->toBe([]);
            expect(InboxTeam::idsOf($userId))->toBe([]);
        }))->toBe(1);

        $team = InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$userId], 'method' => 'round_robin']);
        expect(InboxTeam::idsOf($userId))->toBe([(string) $team->id]);
    });
});

it('las llamadas de varios espacios de trabajo salen en una consulta y dicen lo mismo que uno por uno', function () {
    $other = $this->workspaceFor($this->owner, 'Otro negocio');
    $empty = $this->workspaceFor($this->owner, 'Sin WhatsApp');
    config(['igr-messaging.meta.calls.enabled' => true]);
    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => true]));
    app(CurrentWorkspace::class)->run($other, fn () => DB::table('channel_accounts')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $other->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WhatsApp', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]));
    $ids = [(string) $this->ws->id, (string) $other->id, (string) $empty->id];

    $all = null;
    $n = memoQueries('channel_accounts', function () use ($ids, &$all) {
        $all = CallingAccount::forWorkspaces($ids);
    });
    expect($n)->toBe(1)
        ->and($all)->toBe([(string) $this->ws->id => ['enabled' => true], (string) $other->id => ['enabled' => false], (string) $empty->id => null]);
    foreach ($ids as $id) {
        expect(CallingAccount::forWorkspace($id))->toBe($all[$id]);
    }

    config(['igr-messaging.meta.calls.enabled' => false]);
    expect(CallingAccount::forWorkspaces($ids))->toBe(array_fill_keys($ids, null));
});
