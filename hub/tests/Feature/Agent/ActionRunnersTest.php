<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentAction;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Agent\Support\EchoRunner;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Un permiso por cada cosa que hace el agente y varias formas de hacerla (0.90.0, docs/diseno/conexiones-abiertas.md §5 y §10): lo que
 * decide si pregunta es el permiso, no si cambia algo; cada tipo tiene quien lo haga; y lo que cambia algo sin preguntar se hace una
 * sola vez.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->graph = [];
    $this->erp = [];
    $this->erpDown = false;
    Http::fake([
        'graph.test/*' => function (HttpRequest $request) {
            $this->graph[] = json_decode($request->body(), true);

            return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
        },
        'erp.test/*' => function (HttpRequest $request) {
            $this->erp[] = $request;

            return $this->erpDown ? Http::response('Servicio no disponible', 503) : Http::response(['reserva' => 'R-15', 'cupos' => 3], 201);
        },
    ]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

/** @param array<string, mixed> $message */
function acrWebhook($test, array $message): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp()] + $message],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();
}

function acrSays($test, string $text): void
{
    acrWebhook($test, ['type' => 'text', 'text' => ['body' => $text]]);
}

function acrTaps($test, string $id): void
{
    acrWebhook($test, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => 'Sí, confirmar']]]);
}

/** Lo último que salió por WhatsApp. */
function acrLast($test): string
{
    $out = end($test->graph) ?: [];

    return (string) ($out['text']['body'] ?? $out['interactive']['body']['text'] ?? '');
}

/** @param array<string, mixed> $overrides */
function acrAction($test, array $overrides = []): AgentAction
{
    return ($test->in)(fn () => AgentAction::query()->create($overrides + [
        'workspace_id' => $test->ws->id, 'key' => 'reservar', 'name' => 'Reservar un cupo', 'kind' => 'write', 'when' => 'Cuando la persona quiera un cupo y diga el día.',
        'fields' => [['key' => 'dia', 'label' => 'Día', 'type' => 'string', 'required' => true, 'from_customer' => false]],
        'request' => ['method' => 'POST', 'url' => 'https://erp.test/reservas', 'headers' => [], 'body' => '{"dia": "{{dia}}"}'],
        'response_fields' => [['path' => 'reserva', 'label' => 'reserva'], ['path' => 'cupos', 'label' => 'cupos']],
        'confirm_template' => 'Voy a reservar tu cupo para el {{dia}}. ¿Confirmas?', 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0,
    ]));
}

/** Lo que la última respuesta recibió de sus herramientas. */
function acrTold($test): string
{
    return (string) json_encode(($test->in)(fn () => AgentTurn::query()->orderByDesc('id')->first())?->tool_calls, JSON_UNESCAPED_UNICODE);
}

it('una acción nueva nace con el permiso de siempre: la que consulta, sola; la que cambia algo, con la confirmación del cliente', function () {
    expect(acrAction($this)->permission)->toBe('customer')
        ->and(acrAction($this, ['key' => 'cupos', 'kind' => 'read'])->permission)->toBe('alone')
        ->and(acrAction($this, ['key' => 'otra'])->type)->toBe('http')
        ->and(acrAction($this, ['key' => 'pausada', 'status' => 'paused'])->mode())->toBe('off');
});

it('«La usa sola» y cambia algo: la hace una vez, con su clave, y la segunda vez con los mismos datos no la repite', function () {
    acrAction($this, ['permission' => 'alone']);
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('Listo, tu cupo del viernes quedó reservado: R-15.');
    acrSays($this, 'Quiero un cupo para el viernes');

    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($this->erp)->toHaveCount(1)
        ->and($this->erp[0]->header('Idempotency-Key')[0])->toBe($run->id)
        ->and($run->only(['status', 'kind']))->toBe(['status' => 'succeeded', 'kind' => 'write'])
        ->and($run->confirmed_at)->not->toBeNull()->and($run->output)->toBe(['reserva' => 'R-15', 'cupos' => 3])
        ->and(acrLast($this))->toBe('Listo, tu cupo del viernes quedó reservado: R-15.')
        // Un solo aviso en el chat, con lo que pasó.
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'action')->get())->map(fn ($e) => [$e->actor, $e->data['status']])->all())->toBe([['ai', 'succeeded']])
        ->and(($this->in)(fn () => AgentAction::query()->sole()->uses_count))->toBe(1);

    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('Ese cupo ya estaba reservado: R-15.');
    acrSays($this, '¿Me reservas el viernes?');
    expect($this->erp)->toHaveCount(1)->and(acrLast($this))->toBe('Ese cupo ya estaba reservado: R-15.')
        ->and(acrTold($this))->toContain('already_done');

    // Con otro dato sí es otra.
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'sábado'])->reply('Listo, el sábado también quedó: R-15.');
    acrSays($this, 'Y también el sábado');
    expect($this->erp)->toHaveCount(2);
});

it('«La usa sola» y el sistema no contesta: no dice que quedó hecho ni la repite', function () {
    acrAction($this, ['permission' => 'alone']);
    $this->erpDown = true;
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('No pude comprobar tu cupo; una persona del equipo lo revisa.');
    acrSays($this, 'Quiero un cupo para el viernes');

    expect(($this->in)(fn () => AgentActionRun::query()->sole()->only(['status', 'error'])))->toBe(['status' => 'failed', 'error' => 'http_5xx'])
        ->and(acrTold($this))->toContain('No digas que quedó hecho ni lo intentes otra vez')
        ->and(($this->in)(fn () => AgentAction::query()->sole()->fail_streak))->toBe(1);
});

it('una que se quedó a medias pasa al equipo sin decir que el cliente la confirmó', function () {
    $action = acrAction($this, ['permission' => 'alone']);
    FakeAiGateway::install()->reply('Hola, ¿en qué te ayudo?');
    acrSays($this, 'Hola');
    $chat = ($this->in)(fn () => Conversation::query()->sole());
    ($this->in)(fn () => AgentActionRun::query()->create(['workspace_id' => $this->ws->id, 'action_id' => $action->id, 'action_key' => $action->key, 'action_name' => $action->name,
        'kind' => 'write', 'conversation_id' => $chat->id, 'contact_id' => $chat->contact_id, 'status' => 'confirmed', 'confirmed_at' => now()->subMinutes(6), 'input' => ['dia' => 'viernes'], 'is_test' => false]));
    $this->artisan('igr:agent:actions-expire')->assertSuccessful();

    expect(($this->in)(fn () => $chat->fresh())->handoff_summary)->toContain('El agente iba a hacer «Reservar un cupo»')->not->toContain('El cliente confirmó')
        ->and($this->erp)->toBe([]);
});

it('«Le pide confirmación al cliente» también vale para una que consulta: al confirmar le contesta con el dato', function () {
    acrAction($this, ['kind' => 'read', 'permission' => 'customer', 'request' => ['method' => 'GET', 'url' => 'https://erp.test/cupos', 'headers' => []], 'confirm_template' => null]);
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('¿Reviso los cupos del viernes?');
    acrSays($this, '¿Quedan cupos el viernes?');
    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($this->erp)->toBe([])->and($run->status)->toBe('awaiting_confirmation')
        // Sin un resumen escrito por el negocio, el nombre y los datos.
        ->and(json_encode($this->graph, JSON_UNESCAPED_UNICODE))->toContain(ActionConfirmationIds::yes($run->id));

    FakeAiGateway::install();
    acrTaps($this, ActionConfirmationIds::yes($run->id));
    expect($this->erp)->toHaveCount(1)->and(acrLast($this))->toBe("Reserva: R-15\nCupos: 3");
});

it('«Le pregunta a tu equipo»: el agente no la hace y lo dice', function () {
    acrAction($this, ['permission' => 'team']);
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('Lo consulto con el equipo y te confirmo.');
    acrSays($this, 'Quiero un cupo para el viernes');

    expect($this->erp)->toBe([])->and(acrTold($this))->toContain('todavía no se ha hecho');
});

it('un dato que no vale se rechaza antes de preguntarle a nadie', function () {
    acrAction($this, ['kind' => 'write', 'request' => ['method' => 'POST', 'url' => 'https://erp.test/reservas/{{dia}}', 'headers' => []]]);
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => '..'])->reply('¿Para qué día lo quieres?');
    acrSays($this, 'Quiero un cupo para ..');

    expect(($this->in)(fn () => AgentActionRun::query()->sole()->only(['status', 'error'])))->toBe(['status' => 'rejected', 'error' => 'unsafe_url'])->and($this->erp)->toBe([]);
});

it('en «Pruébalo» una que usa sola tampoco cambia nada', function () {
    acrAction($this, ['permission' => 'alone']);
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('Es una prueba: tu cupo del viernes quedaría reservado.');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Quiero un cupo para el viernes']]])->assertOk();

    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($this->erp)->toBe([])->and($run->status)->toBe('simulated')->and($run->is_test)->toBeTrue()
        ->and($run->output['would_send']['url'])->toBe('https://erp.test/reservas');
});

it('un tipo que esta versión no conoce no se ofrece ni se enciende', function () {
    acrAction($this, ['type' => 'futuro', 'permission' => 'alone']);
    $ai = FakeAiGateway::install()->reply('Hola, ¿en qué te ayudo?');
    acrSays($this, 'Hola');
    expect($ai->requests[0]['tools'])->not->toContain('action_reservar');

    $id = ($this->in)(fn () => AgentAction::query()->sole()->publicId());
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$id}/activate")->assertStatus(422);
    $this->getJson("{$this->api}/agent/actions")->assertOk()->assertJsonPath('actions.0.system', null)->assertJsonPath('actions.0.type', 'futuro');
});

it('otro tipo de acción usa lo mismo: su permiso, su historial, su salud y su prueba', function () {
    $runner = EchoRunner::install();
    acrAction($this, ['type' => 'mcp', 'permission' => 'alone']);
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'viernes'])->reply('Listo: R-1.');
    acrSays($this, 'Quiero un cupo para el viernes');
    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($runner->calls)->toHaveCount(1)->and($runner->calls[0]->runId)->toBe($run->id)->and($runner->calls[0]->values)->toBe(['dia' => 'viernes'])
        ->and($runner->calls[0]->conversation?->id)->toBe($run->conversation_id)->and($run->status)->toBe('succeeded')->and($this->erp)->toBe([]);

    // Si se rompe por dentro, no se sabe si quedó hecho: se trata como una falla y nunca como hecho.
    $runner->breaks = true;
    FakeAiGateway::install()->callTool('action_reservar', ['dia' => 'jueves'])->reply('No pude comprobarlo; una persona lo revisa.');
    acrSays($this, 'Quiero un cupo para el jueves');
    expect(($this->in)(fn () => AgentActionRun::query()->orderByDesc('id')->first())->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'no_result']);
    $runner->breaks = false;

    // Con esa ya van tres seguidas: se pausa y dice qué revisar con las palabras de quien la hace.
    $runner->next = ActionOutcome::failed('changed', 5);
    foreach (['sábado', 'domingo'] as $day) {
        FakeAiGateway::install()->callTool('action_reservar', ['dia' => $day])->reply('No pude comprobarlo; una persona lo revisa.');
        acrSays($this, 'Quiero un cupo para el '.$day);
    }
    $action = ($this->in)(fn () => AgentAction::query()->sole());
    expect(ActionHealth::view($action)['check'] ?? null)->toBe('Revisa Mi otra app.');

    // «No con esos datos» no es una falla: la acción no se pausa por eso.
    expect(ActionHealth::fault(ActionOutcome::failed('refused', 5)))->toBeNull();

    // La API dice quién la hace y lo propio de su tipo; encenderla no pide la prueba si no se puede probar sin cambiar algo.
    $id = $action->publicId();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$id}/pause")->assertOk()->assertJsonPath('action.mode', 'off')->assertJsonPath('action.permission', 'alone');
    $this->postJson("{$this->api}/agent/actions/{$id}/activate")->assertOk()->assertJsonPath('action.mode', 'alone')
        ->assertJsonPath('action.system', 'Mi otra app')->assertJsonPath('action.detail.herramienta', 'crear_factura');
    $runner->tested = true;
    $this->postJson("{$this->api}/agent/actions/{$id}/activate")->assertStatus(422)->assertJsonPath('code', 'untested');
    // Y no se cambia con el formulario de las llamadas.
    $this->putJson("{$this->api}/agent/actions/{$id}", ['name' => 'Otra', 'key' => 'reservar', 'kind' => 'read', 'when' => 'Cuando la persona pregunte por cupos.'])->assertStatus(422)->assertJsonValidationErrors('type');
});

it('guardar una acción de otro tipo pasa por lo mismo: el tope, el nombre corto, la huella y las confirmaciones que esperaban', function () {
    EchoRunner::install();
    $save = app(SaveAgentAction::class);
    ($this->in)(function () use ($save) {
        $data = ['key' => SaveAgentAction::keyFor($this->ws->id, 'Crear una factura'), 'name' => 'Crear una factura', 'kind' => 'write', 'when' => 'Cuando la persona pida su factura.'];
        $action = $save->store($this->ws, null, 'mcp', $data + ['permission' => 'team'], AgentAction::fingerprint('mcp', ['app', 'crear']), $this->owner->id);
        expect($action->only(['type', 'permission', 'status', 'key']))->toBe(['type' => 'mcp', 'permission' => 'team', 'status' => 'draft', 'key' => 'crear_una_factura'])
            ->and(SaveAgentAction::keyFor($this->ws->id, 'Crear una factura'))->toBe('crear_una_factura_2')
            ->and(SaveAgentAction::keyFor($this->ws->id, '¿?'))->toBe('accion');
        expect(fn () => $save->store($this->ws, null, 'mcp', $data, 'otra', $this->owner->id))->toThrow(ValidationException::class);

        $action->forceFill(['status' => 'active'])->save();
        // La misma huella: solo cambió el texto, sigue encendida y con el permiso que tenía.
        expect($save->store($this->ws, $action, 'mcp', ['name' => 'Hacer una factura'] + $data, $action->version_hash, $this->owner->id)->status)->toBe('active');
        // Lo que hace cambió: vuelve a borrador. Y si pasó de cambiar algo a consultar, el permiso de antes no se queda.
        $changed = $save->store($this->ws, $action, 'mcp', ['kind' => 'read'] + $data, AgentAction::fingerprint('mcp', ['app', 'ver']), $this->owner->id);
        expect($changed->only(['status', 'permission']))->toBe(['status' => 'draft', 'permission' => 'alone']);
        $back = $save->store($this->ws, $changed, 'mcp', $data, AgentAction::fingerprint('mcp', ['app', 'crear']), $this->owner->id);
        expect($back->permission)->toBe('customer');
    });
});
