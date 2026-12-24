<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Models\Notice;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Una acción propia que falla (0.87.0, docs/diseno/agente-pregunta-equipo.md §9, docs/diseno/acciones-revisor.md §3.5):
 * con tres fallas seguidas del sistema del negocio deja de ofrecerse sola, a quien administra le llega qué revisar y a la
 * media hora se vuelve a ofrecer; si funciona, se quita solo. No cuentan lo que es del dato del cliente, «Probar ahora»,
 * «Pruébalo» ni las simulaciones, y lo que una persona pausó a mano sigue pausado.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->sent = [];
    $this->calls = [];
    // Lo que contesta el sistema del negocio: un código (503) o null si funciona.
    $this->broken = null;
    $this->flaky = false; // contesta a la segunda llamada
    Http::fake([
        'graph.test/*' => function (HttpRequest $request) {
            $this->sent[] = json_decode($request->body(), true);

            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
        },
        'erp.test/*' => function (HttpRequest $request) {
            $this->calls[] = $request->url();
            $code = $this->flaky && count($this->calls) % 2 === 0 ? null : $this->broken;

            return $code !== null ? Http::response('Error', $code) : Http::response(['estado' => 'En camino', 'ticket' => 'G-77']);
        },
        // La dirección de prueba de la acción siempre funciona.
        'pruebas.test/*' => Http::response(['estado' => 'En camino', 'ticket' => 'PRUEBA-1']),
    ]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

/** @param array<string, mixed> $overrides */
function shippingAction($test, array $overrides = []): AgentAction
{
    return ($test->in)(fn () => AgentAction::query()->create($overrides + [
        'workspace_id' => $test->ws->id, 'key' => 'consultar_envio', 'name' => 'Consultar mi envío', 'kind' => 'read',
        'when' => 'Cuando el cliente pregunte dónde va su envío y dé el número de guía.',
        'fields' => [['key' => 'guia', 'label' => 'Número de guía', 'type' => 'string', 'required' => true, 'from_customer' => true]],
        'request' => ['method' => 'GET', 'url' => 'https://erp.test/envios/{{guia}}', 'headers' => []],
        'auth_type' => 'none', 'response_fields' => [['path' => 'estado', 'label' => 'estado']],
        'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0,
    ]));
}

/** @param array<string, mixed> $overrides */
function warrantyAction($test, array $overrides = []): AgentAction
{
    return ($test->in)(fn () => AgentAction::query()->create($overrides + [
        'workspace_id' => $test->ws->id, 'key' => 'crear_garantia', 'name' => 'Crear una garantía', 'kind' => 'write',
        'when' => 'Cuando el cliente quiera hacer válida la garantía de un pedido y diga el número.',
        'fields' => [['key' => 'pedido', 'label' => 'Número de pedido', 'type' => 'string', 'required' => true, 'from_customer' => true]],
        'request' => ['method' => 'POST', 'url' => 'https://erp.test/garantias', 'headers' => [], 'body' => '{"pedido": "{{pedido}}"}', 'test_url' => 'https://pruebas.test/garantias'],
        'auth_type' => 'none', 'response_fields' => [['path' => 'ticket', 'label' => 'ticket']],
        'confirm_template' => 'Voy a crear la garantía del pedido {{pedido}}. ¿Confirmas?', 'done_template' => 'Listo, quedó la garantía {{respuesta.ticket}}.',
        'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0,
    ]));
}

/** @param array<string, mixed> $message */
function customerSends($test, array $message, string $from = '573001234567'): void
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp()] + $message],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
}

/** El cliente pregunta por su envío y el agente usa la acción (`$times` veces en la misma respuesta). */
function asksForShipping($test, int $times = 1): FakeAiGateway
{
    $ai = FakeAiGateway::install();
    foreach (range(1, $times) as $_) {
        $ai->callTool('action_consultar_envio', ['guia' => '4455']);
    }
    $ai->reply('Déjame revisarlo con el equipo.');
    customerSends($test, ['type' => 'text', 'text' => ['body' => '¿Dónde va mi envío? La guía es 4455']]);

    return $ai;
}

/** Lo que el agente podía usar cuando un cliente escribe, y lo que sabe de este momento. */
function whatAgentHas($test): array
{
    $ai = FakeAiGateway::install()->reply('Te cuento.');
    customerSends($test, ['type' => 'text', 'text' => ['body' => 'Hola, ¿me ayudas?']]);
    $request = $ai->requests[0];

    return ['tools' => $request['tools'], 'context' => collect($request['request']->messages)->pluck('content')->flatten()->filter(fn ($c) => is_string($c))->implode("\n")];
}

/** @return list<array{kind: string, title: string, body: string|null, url: string|null}> los avisos de la acción que le llegaron a esa persona */
function actionNotices($test, ?string $userId = null): array
{
    return ($test->in)(fn () => Notice::query()->where('user_id', $userId ?? $test->owner->id)->whereIn('kind', ['agent.action_down', 'agent.action_back'])
        ->orderBy('created_at')->orderBy('id')->get()->map(fn (Notice $n) => $n->only(['kind', 'title', 'body', 'url']))->all());
}

function freshAction($test, AgentAction $action): AgentAction
{
    return ($test->in)(fn () => AgentAction::query()->findOrFail($action->id));
}

it('con tres fallas seguidas deja de ofrecerse sola y a quien administra le llega una vez qué revisar', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin);
    $seller = $this->addMember($this->ws, WorkspaceRole::Agent);
    $action = shippingAction($this);
    $this->broken = 503;

    asksForShipping($this);
    asksForShipping($this);
    expect(freshAction($this, $action)->down_since)->toBeNull()->and(actionNotices($this))->toBe([])
        ->and(whatAgentHas($this)['tools'])->toContain('action_consultar_envio');

    asksForShipping($this);
    $fresh = freshAction($this, $action);
    expect($this->calls)->toHaveCount(3)
        ->and($fresh->down_since)->not->toBeNull()
        ->and((int) round(now()->diffInMinutes($fresh->down_until)))->toBe(30)
        // Lo que decide una persona (borrador, activa o pausada) no cambia.
        ->and($fresh->status)->toBe('active');
    $notices = actionNotices($this);
    expect($notices)->toHaveCount(1)
        ->and($notices[0]['kind'])->toBe('agent.action_down')
        ->and($notices[0]['title'])->toBe('Pausamos «Consultar mi envío»: su sistema está fallando')
        ->and($notices[0]['body'])->toContain('erp.test')->toContain('503')->toContain('cada media hora')
        ->and($notices[0]['url'])->toBe("/w/{$this->ws->publicId()}/bandeja/agente?seccion=atiende&parte=acciones&accion={$action->publicId()}")
        ->and(actionNotices($this, $admin->id))->toHaveCount(1)
        ->and(actionNotices($this, $seller->id))->toBe([]);

    // El siguiente cliente: el agente ya no la tiene, sabe por qué y no se llama a un sistema que está caído.
    $has = whatAgentHas($this);
    expect($has['tools'])->not->toContain('action_consultar_envio')
        ->and($has['context'])->toContain('Consultar mi envío')->toContain('no está funcionando')
        ->and($this->calls)->toHaveCount(3)
        ->and(actionNotices($this))->toHaveCount(1);
});

it('lo que falla varias veces en la misma respuesta cuenta una sola vez', function () {
    $action = shippingAction($this);
    $this->broken = 500;
    asksForShipping($this, 3);

    expect($this->calls)->toHaveCount(3)
        ->and(freshAction($this, $action)->fail_streak)->toBe(1)
        ->and(freshAction($this, $action)->down_since)->toBeNull();
});

it('si falla y al intentarlo otra vez en la misma respuesta funciona, la cuenta empieza de nuevo', function () {
    $action = shippingAction($this);
    [$this->broken, $this->flaky] = [503, true];
    foreach (range(1, 4) as $_) {
        asksForShipping($this, times: 2);
    }
    expect($this->calls)->toHaveCount(8)->and(freshAction($this, $action)->fail_streak)->toBe(0)->and(freshAction($this, $action)->down_since)->toBeNull()
        ->and(actionNotices($this))->toBe([]);
});

it('a la media hora la vuelve a ofrecer y, si funciona, se quita solo y avisa que volvió', function () {
    $action = shippingAction($this);
    $this->broken = 503;
    foreach (range(1, 3) as $_) {
        asksForShipping($this);
    }
    $this->travel(29)->minutes();
    expect(whatAgentHas($this)['tools'])->not->toContain('action_consultar_envio');
    $this->travel(2)->minutes();
    $has = whatAgentHas($this);
    expect($has['tools'])->toContain('action_consultar_envio')->and($has['context'])->not->toContain('no está funcionando');

    $this->broken = null;
    asksForShipping($this);
    $fresh = freshAction($this, $action);
    expect($fresh->down_since)->toBeNull()->and($fresh->down_until)->toBeNull()->and($fresh->fail_streak)->toBe(0)->and($fresh->fail_error)->toBeNull();
    $notices = actionNotices($this);
    expect($notices)->toHaveCount(2)
        ->and($notices[1]['kind'])->toBe('agent.action_back')
        ->and($notices[1]['title'])->toBe('«Consultar mi envío» volvió a funcionar');

    // Las que siguen saliendo bien no avisan otra vez.
    asksForShipping($this);
    expect(actionNotices($this))->toHaveCount(2);
});

it('si a la media hora sigue fallando, espera otra media hora y no avisa otra vez', function () {
    $action = shippingAction($this);
    $this->broken = 503;
    foreach (range(1, 3) as $_) {
        asksForShipping($this);
    }
    $since = freshAction($this, $action)->down_since;
    $this->travel(31)->minutes();
    asksForShipping($this);

    $fresh = freshAction($this, $action);
    expect($this->calls)->toHaveCount(4)
        ->and((int) round(now()->diffInMinutes($fresh->down_until)))->toBe(30)
        ->and($fresh->down_since->equalTo($since))->toBeTrue()
        ->and(whatAgentHas($this)['tools'])->not->toContain('action_consultar_envio')
        ->and(actionNotices($this))->toHaveCount(1);
});

it('una que sale bien en medio rompe la cuenta, y una falla vieja no cuenta como seguida', function () {
    $action = shippingAction($this);
    $this->broken = 503;
    asksForShipping($this);
    asksForShipping($this);
    $this->broken = null;
    asksForShipping($this);
    $this->broken = 503;
    asksForShipping($this);
    asksForShipping($this);
    expect(freshAction($this, $action)->fail_streak)->toBe(2)->and(freshAction($this, $action)->down_since)->toBeNull();

    $this->travel(8)->days();
    asksForShipping($this);
    expect(freshAction($this, $action)->fail_streak)->toBe(1)->and(actionNotices($this))->toBe([]);
});

it('lo que es del dato que dio el cliente no cuenta', function (int $status) {
    $action = shippingAction($this);
    $this->broken = $status;
    foreach (range(1, 4) as $_) {
        asksForShipping($this);
    }

    expect($this->calls)->toHaveCount(4)
        ->and(freshAction($this, $action)->fail_streak)->toBe(0)
        ->and(freshAction($this, $action)->down_since)->toBeNull()
        ->and(whatAgentHas($this)['tools'])->toContain('action_consultar_envio')
        ->and(actionNotices($this))->toBe([]);
})->with([400, 404, 409, 422]);

it('un dato que no existe rompe la cuenta de fallas, pero no da por arreglada una pausada', function () {
    $action = shippingAction($this);
    $this->broken = 503;
    asksForShipping($this);
    asksForShipping($this);
    $this->broken = 404;
    asksForShipping($this);
    expect(freshAction($this, $action)->fail_streak)->toBe(0);

    $this->broken = 503;
    foreach (range(1, 3) as $_) {
        asksForShipping($this);
    }
    $this->travel(31)->minutes();
    $this->broken = 404;
    asksForShipping($this);
    expect(freshAction($this, $action)->down_since)->not->toBeNull()
        ->and(actionNotices($this))->toHaveCount(1)
        // Sigue a la espera de una que funcione, pero ya se ofrece.
        ->and(whatAgentHas($this)['tools'])->toContain('action_consultar_envio');
});

it('el aviso dice qué revisar según lo que pasó, con el sistema y sin códigos sueltos', function (ActionOutcome $outcome, string $fault, array $says) {
    $action = shippingAction($this);
    expect(ActionHealth::fault($outcome))->toBe($fault);
    ($this->in)(function () use ($action, $outcome) {
        foreach (range(1, 3) as $_) {
            app(ActionHealth::class)->record($action, $outcome);
        }
    });

    $body = (string) (actionNotices($this)[0]['body'] ?? '');
    expect($body)->toContain('erp.test')->toContain('Tu agente dejó de ofrecerla');
    foreach ($says as $words) {
        expect($body)->toContain($words);
    }
})->with([
    'no contesta a tiempo' => [ActionOutcome::failed('timeout', 8000), 'timeout', ['tardó más de 8 segundos']],
    'también si lo dice el sistema' => [ActionOutcome::failed('http_4xx', 90, 408), 'timeout', ['tardó más de 8 segundos']],
    'no se puede conectar' => [ActionOutcome::failed('connection', 20), 'connection', ['No pudimos conectarnos', 'encendido']],
    'la dirección no existe' => [ActionOutcome::failed('unsafe_url', 1), 'unsafe_url', ['No encontramos', 'dirección']],
    'error interno' => [ActionOutcome::failed('http_5xx', 90, 500), 'http_5xx', ['error interno', '500', 'la falla está allá']],
    'la clave venció' => [ActionOutcome::failed('http_4xx', 90, 401), 'auth', ['rechazó la clave', '401', 'pon la nueva']],
    'la clave no alcanza' => [ActionOutcome::failed('http_4xx', 90, 403), 'auth', ['no nos dejó entrar', '403', 'permiso']],
    'recibe demasiado' => [ActionOutcome::failed('http_4xx', 90, 429), 'busy', ['más llamadas de las que acepta', '429']],
    'se mudó' => [ActionOutcome::failed('http_4xx', 90, 301), 'changed', ['otra dirección', '301']],
    'cambió la llamada' => [ActionOutcome::failed('http_4xx', 90, 405), 'changed', ['ya no acepta', '405']],
    'contesta otra cosa' => [ActionOutcome::failed('not_json', 90, 200), 'not_json', ['no se entiende', 'mantenimiento']],
    'contesta demasiado' => [ActionOutcome::failed('too_large', 90, 200), 'too_large', ['demasiados datos', '256 KB']],
]);

it('«Probar ahora» y «Pruébalo» que fallan no cuentan', function () {
    $action = shippingAction($this);
    $this->broken = 503;
    foreach (range(1, 3) as $_) {
        $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$action->publicId()}/test", ['values' => ['guia' => '4455']])->assertOk()->assertJsonPath('ok', false);
    }
    foreach (range(1, 3) as $_) {
        FakeAiGateway::install()->callTool('action_consultar_envio', ['guia' => '4455'])->reply('No pude consultarlo ahora.');
        $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => '¿Dónde va mi envío? Guía 4455']]])->assertOk();
    }

    expect($this->calls)->toHaveCount(6)
        ->and(freshAction($this, $action)->fail_streak)->toBe(0)
        ->and(freshAction($this, $action)->down_since)->toBeNull()
        ->and(actionNotices($this))->toBe([]);
});

it('«Probar ahora» la recupera si llama al sistema de verdad; con la dirección de prueba, no', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin);
    $action = warrantyAction($this);
    ($this->in)(function () use ($action) {
        foreach (range(1, 3) as $_) {
            app(ActionHealth::class)->record($action, ActionOutcome::failed('http_5xx', 50, 503));
        }
    });
    $test = "{$this->api}/agent/actions/{$action->publicId()}/test";

    // Contra la dirección de prueba sale bien, pero eso no dice nada del sistema de verdad.
    $this->actingAs($this->owner)->postJson($test, ['values' => ['pedido' => '10683'], 'use_test_url' => true])->assertOk()->assertJsonPath('ok', true);
    expect(freshAction($this, $action)->down_since)->not->toBeNull()->and($this->calls)->toBe([]);
    // Sigue caído: no cuenta como otra falla ni alarga la espera.
    $until = freshAction($this, $action)->down_until;
    $this->broken = 503;
    $this->travel(5)->minutes();
    $this->actingAs($this->owner)->postJson($test, ['values' => ['pedido' => '10683'], 'use_test_url' => false])->assertOk()->assertJsonPath('ok', false);
    expect(freshAction($this, $action)->down_until->equalTo($until))->toBeTrue();

    $this->broken = null;
    $this->actingAs($this->owner)->postJson($test, ['values' => ['pedido' => '10683'], 'use_test_url' => false])->assertOk()
        ->assertJsonPath('ok', true)->assertJsonPath('action.down', null);
    expect(freshAction($this, $action)->down_since)->toBeNull()
        // Quien la probó ya lo vio en la pantalla; a los demás sí se les avisa.
        ->and(array_column(actionNotices($this), 'kind'))->toBe(['agent.action_down'])
        ->and(array_column(actionNotices($this, $admin->id), 'kind'))->toBe(['agent.action_down', 'agent.action_back'])
        ->and(whatAgentHas($this)['tools'])->toContain('action_crear_garantia');
});

it('lo que una persona pausó a mano sigue pausado, y pausar o activar olvida las fallas sin avisar', function () {
    $action = shippingAction($this, ['tested_hash' => 'v1', 'tested_at' => now(), 'test_result' => ['ok' => true]]);
    $this->broken = 503;
    foreach (range(1, 3) as $_) {
        asksForShipping($this);
    }
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$action->publicId()}/pause")->assertOk()
        ->assertJsonPath('action.status', 'paused')->assertJsonPath('action.down', null);
    $this->travel(31)->minutes();
    $has = whatAgentHas($this);
    expect($has['tools'])->not->toContain('action_consultar_envio')
        // La decidió una persona: el agente no dice que el sistema esté fallando.
        ->and($has['context'])->not->toContain('no está funcionando');
    // Una que sale bien al probarla tampoco la activa.
    $this->broken = null;
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$action->publicId()}/test", ['values' => ['guia' => '4455']])->assertOk()->assertJsonPath('action.status', 'paused');
    expect(freshAction($this, $action)->status)->toBe('paused')->and(array_column(actionNotices($this), 'kind'))->toBe(['agent.action_down']);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$action->publicId()}/activate")->assertOk()->assertJsonPath('action.down', null);
    expect(whatAgentHas($this)['tools'])->toContain('action_consultar_envio');
});

it('una falla que llega después de pausarla o de cambiar la llamada no dice nada de la de ahora', function () {
    $paused = shippingAction($this);
    $changed = warrantyAction($this);
    ($this->in)(function () use ($paused, $changed) {
        AgentAction::query()->whereKey($paused->id)->update(['status' => 'paused']);
        AgentAction::query()->whereKey($changed->id)->update(['version_hash' => 'v2']);
        foreach (range(1, 3) as $_) {
            app(ActionHealth::class)->record($paused, ActionOutcome::failed('http_5xx', 50, 503));
            app(ActionHealth::class)->record($changed, ActionOutcome::failed('http_5xx', 50, 503));
        }
    });
    expect(freshAction($this, $paused)->fail_streak)->toBe(0)->and(freshAction($this, $changed)->fail_streak)->toBe(0)->and(actionNotices($this))->toBe([]);
});

it('cambiar la llamada olvida las fallas de la anterior', function () {
    $action = shippingAction($this);
    $this->broken = 503;
    foreach (range(1, 3) as $_) {
        asksForShipping($this);
    }
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/actions/{$action->publicId()}", [
        'key' => 'consultar_envio', 'name' => 'Consultar mi envío', 'kind' => 'read', 'when' => 'Cuando pregunte por su envío.',
        'fields' => [['key' => 'guia', 'label' => 'Número de guía', 'type' => 'string', 'required' => true, 'from_customer' => true]],
        'request' => ['method' => 'GET', 'url' => 'https://erp.test/v2/envios/{{guia}}', 'headers' => []], 'auth_type' => 'none', 'response_fields' => [],
    ])->assertOk()->assertJsonPath('action.status', 'draft')->assertJsonPath('action.down', null);
    expect(freshAction($this, $action)->fail_streak)->toBe(0)->and(array_column(actionNotices($this), 'kind'))->toBe(['agent.action_down']);
});

it('lo que el cliente ya iba a confirmar se intenta igual: si sale bien la recupera y si no lo atiende una persona', function () {
    $action = warrantyAction($this);
    $ask = function () {
        FakeAiGateway::install()->callTool('action_crear_garantia', ['pedido' => '10683'])->reply('Voy a crear la garantía del pedido 10683. ¿Confirmas?');
        customerSends($this, ['type' => 'text', 'text' => ['body' => 'Quiero la garantía del pedido 10683']]);

        return ($this->in)(fn () => AgentActionRun::query()->where('status', 'awaiting_confirmation')->sole());
    };
    $tap = fn (AgentActionRun $run) => customerSends($this, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply',
        'button_reply' => ['id' => ActionConfirmationIds::yes($run->id), 'title' => 'Sí, confirmar']]]);
    $break = fn () => ($this->in)(function () use ($action) {
        foreach (range(1, 3) as $_) {
            app(ActionHealth::class)->record($action->fresh(), ActionOutcome::failed('http_5xx', 50, 503));
        }
    });

    $run = $ask();
    $break();
    FakeAiGateway::install();
    $tap($run);
    expect(($this->in)(fn () => $run->fresh()->status))->toBe('succeeded')
        ->and(end($this->sent)['text']['body'])->toBe('Listo, quedó la garantía G-77.')
        ->and(freshAction($this, $action)->down_since)->toBeNull()
        ->and(array_column(actionNotices($this), 'kind'))->toBe(['agent.action_down', 'agent.action_back']);

    // Y la confirmación también suma: con el sistema caído, tres seguidas la pausan y cada cliente queda con una persona.
    $this->broken = 503;
    foreach (range(1, 3) as $_) {
        ($this->in)(fn () => Conversation::query()->update(['ai_hold' => null, 'handoff_reason' => null]));
        $run = $ask();
        FakeAiGateway::install();
        $tap($run);
        expect(($this->in)(fn () => $run->fresh()->status))->toBe('failed')
            ->and(($this->in)(fn () => Conversation::query()->find($run->conversation_id)->handoff_reason))->toBe('action_failed');
    }
    expect(freshAction($this, $action)->down_since)->not->toBeNull()
        ->and(array_column(actionNotices($this), 'kind'))->toBe(['agent.action_down', 'agent.action_back', 'agent.action_down']);
});

it('la lista dice qué acciones están pausadas porque fallaron, desde cuándo y qué revisar', function () {
    $action = shippingAction($this);
    $list = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/agent/actions")->assertOk()->json('actions.0.down');
    expect($list())->toBeNull();
    $this->broken = 503;
    asksForShipping($this);
    // Una falla suelta no es una pausa.
    expect($list())->toBeNull();
    asksForShipping($this);
    asksForShipping($this);
    $down = $list();
    expect($down)->toMatchArray(['retrying' => false, 'error' => 'http_5xx', 'http_status' => 503])
        ->and($down['check'])->toContain('erp.test')->toContain('503')
        ->and($down['since'])->toBe(freshAction($this, $action)->down_since->toIso8601String())
        ->and($down['until'])->toBe(freshAction($this, $action)->down_until->toIso8601String());

    // También en el resumen del agente y en «Para hoy» del Inicio (0.89.0).
    $home = fn () => collect($this->actingAs($this->owner)->getJson("{$this->api}/home")->assertOk()->json('today.points'))->firstWhere('key', 'agent_actions');
    $summary = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/agent/performance")->assertOk()->json('actions_failing');
    expect($summary())->toBe(1)->and($home())->toMatchArray(['title' => '1 acción de tu agente dejó de funcionar', 'urgency' => 'losing', 'dismissible' => false,
        'fix' => ['kind' => 'link', 'to' => 'bandeja/agente?seccion=atiende&parte=acciones']]);

    $this->travel(31)->minutes();
    expect($list())->toMatchArray(['retrying' => true, 'error' => 'http_5xx']);
    $this->broken = null;
    asksForShipping($this);
    expect($list())->toBeNull()->and($summary())->toBe(0)->and($home())->toBeNull();
});

it('si no se puede anotar cómo va, el cliente igual sabe que quedó hecho', function () {
    warrantyAction($this);
    FakeAiGateway::install()->callTool('action_crear_garantia', ['pedido' => '10683'])->reply('Voy a crear la garantía del pedido 10683. ¿Confirmas?');
    customerSends($this, ['type' => 'text', 'text' => ['body' => 'Quiero la garantía del pedido 10683']]);
    $run = ($this->in)(fn () => AgentActionRun::query()->where('status', 'awaiting_confirmation')->sole());
    DB::listen(function ($query) {
        if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'ai_agent_actions')) {
            throw new RuntimeException('sin candado');
        }
    });
    FakeAiGateway::install();
    customerSends($this, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply',
        'button_reply' => ['id' => ActionConfirmationIds::yes($run->id), 'title' => 'Sí, confirmar']]]);

    expect($this->calls)->toHaveCount(1)->and(end($this->sent)['text']['body'])->toBe('Listo, quedó la garantía G-77.');
});

it('un dato que no existe se lo explica al agente como lo que es, sin decir que el sistema no respondió', function () {
    shippingAction($this);
    $this->broken = 404;
    asksForShipping($this);
    $ai = FakeAiGateway::install()->reply('¿Me confirmas la guía?');
    customerSends($this, ['type' => 'text', 'text' => ['body' => 'Creo que está bien escrita']]);
    $context = collect($ai->requests[0]['request']->messages)->pluck('content')->flatten()->filter(fn ($c) => is_string($c))->implode("\n");
    expect($context)->toContain('Consultar mi envío')->toContain('no encontró')->not->toContain('el sistema no respondió');
});
