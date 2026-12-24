<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Acciones propias (0.22.0, docs/diseno/acciones-revisor.md §3.1, §3.2 y §4): el agente consulta el sistema del negocio
 * y responde con lo que devolvió (hechos de ReplyGuard); lo que cambia algo nunca se llama sin la confirmación del cliente
 * con los botones, una sola vez y con la clave de idempotencia. De punta a punta: webhook de Meta, agente con el modelo
 * simulado, despachador real, la Cloud API y el sistema del negocio simulados. Y la API del estudio.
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
            if ($this->erpDown) {
                return Http::response('Servicio no disponible', 503);
            }

            return str_contains($request->url(), '/garantias')
                ? Http::response(['ticket' => 'G-77', 'interno' => 'no se lee'], 201)
                : Http::response(['estado' => 'En camino', 'dias' => 4, 'bodega' => 'Funza']);
        },
    ]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
});

/** @param array<string, mixed> $message */
function actionWebhook($test, array $message, string $from = '573001234567'): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp()] + $message],
    ]]]]]]);

    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

function actionSays($test, string $text, string $from = '573001234567'): void
{
    actionWebhook($test, ['type' => 'text', 'text' => ['body' => $text]], $from);
}

function actionTaps($test, string $id, string $title, string $from = '573001234567'): void
{
    actionWebhook($test, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]], $from);
}

/** @return array<string, mixed> lo último que salió por la Cloud API */
function actionLastOut($test): array
{
    return end($test->graph) ?: [];
}

/** @param array<string, mixed> $overrides */
function readAction($test, array $overrides = []): AgentAction
{
    return ($test->in)(fn () => AgentAction::query()->create($overrides + [
        'workspace_id' => $test->ws->id, 'key' => 'consultar_envio', 'name' => 'Consultar mi envío', 'kind' => 'read',
        'when' => 'Cuando el cliente pregunte dónde va su envío y dé el número de guía.',
        'fields' => [['key' => 'guia', 'label' => 'Número de guía', 'type' => 'string', 'required' => true, 'from_customer' => true]],
        'request' => ['method' => 'GET', 'url' => 'https://erp.test/envios/{{guia}}', 'headers' => []],
        'auth_type' => 'bearer', 'auth_secret' => 'sk_live_supersecreto_1234',
        'response_fields' => [['path' => 'estado', 'label' => 'estado'], ['path' => 'dias', 'label' => 'dias']],
        'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0,
    ]));
}

/** @param array<string, mixed> $overrides */
function writeAction($test, array $overrides = []): AgentAction
{
    return ($test->in)(fn () => AgentAction::query()->create($overrides + [
        'workspace_id' => $test->ws->id, 'key' => 'crear_garantia', 'name' => 'Crear una garantía', 'kind' => 'write',
        'when' => 'Cuando el cliente quiera hacer válida la garantía de un pedido y diga el número y el motivo.',
        'fields' => [
            ['key' => 'pedido', 'label' => 'Número de pedido', 'type' => 'string', 'required' => true, 'from_customer' => true],
            ['key' => 'motivo', 'label' => 'Motivo', 'type' => 'string', 'required' => true, 'from_customer' => false],
        ],
        'request' => ['method' => 'POST', 'url' => 'https://erp.test/garantias', 'headers' => ['X-Canal' => 'whatsapp'],
            'body' => '{"pedido": "{{pedido}}", "motivo": "{{motivo}}", "telefono": "{{contacto.telefono}}"}'],
        'auth_type' => 'bearer', 'auth_secret' => 'sk_live_supersecreto_1234',
        'response_fields' => [['path' => 'ticket', 'label' => 'ticket']],
        'confirm_template' => 'Voy a crear la garantía del pedido {{pedido}} por «{{motivo}}». ¿Confirmas?',
        'done_template' => 'Listo, quedó creada la garantía {{respuesta.ticket}} del pedido {{pedido}}.',
        'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0,
    ]));
}

/** El cliente pide la garantía, el agente arma el resumen y queda esperando la confirmación. */
function askForWarranty($test): AgentActionRun
{
    FakeAiGateway::install()
        ->callTool('action_crear_garantia', ['pedido' => '10683', 'motivo' => 'la pintura salió defectuosa'])
        ->reply('Voy a crear la garantía del pedido 10683 por «la pintura salió defectuosa». ¿Confirmas?');
    actionSays($test, 'Quiero hacer válida la garantía del pedido 10683, la pintura salió defectuosa');

    return ($test->in)(fn () => AgentActionRun::query()->where('status', 'awaiting_confirmation')->sole());
}

function outboundCount($test): int
{
    return ($test->in)(fn () => Message::query()->where('direction', 'out')->count());
}

/** Lo que dice la historia del chat de lo que hizo la IA, como la recibe la bandeja. */
function actionLines($test): array
{
    $chat = ($test->in)(fn () => Conversation::query()->sole()->publicId());

    return collect($test->actingAs($test->owner)->getJson("{$test->api}/inbox/conversations/{$chat}")->assertOk()->json('events'))->where('kind', 'action')->pluck('data')->values()->all();
}

it('una acción que consulta responde con el dato del sistema y ReplyGuard acepta la cifra', function () {
    readAction($this);
    $ai = FakeAiGateway::install()
        ->callTool('action_consultar_envio', ['guia' => '4455'])
        ->reply('Tu envío 4455 va En camino y llega en 4 días.');
    actionSays($this, 'Hola, ¿dónde va mi envío? La guía es 4455');

    expect(actionLastOut($this)['text']['body'])->toBe('Tu envío 4455 va En camino y llega en 4 días.')
        ->and($ai->requests[0]['tools'])->toContain('action_consultar_envio')
        ->and($ai->requests[0]['request']->system)->toContain('Las herramientas que empiezan por action_');
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue();
    // La llamada: GET con el dato en la ruta, el secreto en la autenticación y los encabezados del hub.
    expect($this->erp)->toHaveCount(1)
        ->and($this->erp[0]->url())->toBe('https://erp.test/envios/4455')
        ->and($this->erp[0]->header('Authorization')[0])->toBe('Bearer sk_live_supersecreto_1234')
        ->and($this->erp[0]->header('X-IGR-Action')[0])->toBe('consultar_envio')
        ->and($this->erp[0]->hasHeader('Idempotency-Key'))->toBeFalse();
    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    // Solo lo que se pidió de la respuesta («bodega» no).
    expect($run->status)->toBe('succeeded')->and($run->output)->toBe(['estado' => 'En camino', 'dias' => 4])
        ->and($run->input)->toBe(['guia' => '4455'])->and($run->turn_id)->toBe($turn->id)->and($run->is_test)->toBeFalse()
        ->and(($this->in)(fn () => AgentAction::query()->sole()->uses_count))->toBe(1)
        // Lo que solo consultó está al pie de su mensaje, no llena la historia del chat.
        ->and(actionLines($this))->toBe([]);
});

it('con el sistema caído lo dice sin inventar; una cifra inventada se corrige y no sale', function () {
    readAction($this);
    $this->erpDown = true;
    FakeAiGateway::install()
        ->callTool('action_consultar_envio', ['guia' => '4455'])
        ->reply('Tu envío llega en 5 días.')
        ->reply('No pude consultar tu envío ahora: el sistema no responde. ¿Quieres que te pase con una persona del equipo?');
    actionSays($this, '¿Dónde va mi envío? Guía 4455');

    $out = actionLastOut($this)['text']['body'];
    expect($out)->toContain('No pude consultar tu envío')->not->toContain('5 días');
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->validation['attempts'][0]['unknown'])->not->toBeEmpty();
    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($run->status)->toBe('failed')->and($run->error)->toBe('http_5xx')->and($run->http_status)->toBe(503);
    // El evento del chat lleva la clase y el motivo, nunca la entrada.
    expect(($this->in)(fn () => ConversationEvent::query()->where('kind', 'action')->sole()->data))
        ->toBe(['run' => $run->publicId(), 'name' => 'Consultar mi envío', 'status' => 'failed', 'kind' => 'read', 'error' => 'http_5xx'])
        // Que falló sí se dice en el chat.
        ->and(actionLines($this))->toBe([['kind' => 'read', 'status' => 'failed', 'name' => 'Consultar mi envío', 'error' => 'http_5xx']]);
});

it('una acción que cambia algo no llama sin confirmar; «Sí» llama una vez con la clave de idempotencia y dos toques no repiten', function () {
    writeAction($this);
    $run = askForWarranty($this);

    // El resumen sale con los botones y el sistema del negocio no se ha llamado.
    $out = actionLastOut($this);
    expect($out['type'])->toBe('interactive')->and($out['interactive']['type'])->toBe('button')
        ->and($out['interactive']['body']['text'])->toContain('¿Confirmas?')
        ->and(collect($out['interactive']['action']['buttons'])->pluck('reply.id')->all())->toBe([ActionConfirmationIds::yes($run->id), ActionConfirmationIds::no($run->id)])
        ->and($this->erp)->toBe([])
        ->and($run->input)->toBe(['pedido' => '10683', 'motivo' => 'la pintura salió defectuosa'])
        ->and($run->expires_at->greaterThan(now()->addMinutes(29)))->toBeTrue();

    $ai = FakeAiGateway::install();
    actionTaps($this, ActionConfirmationIds::yes($run->id), 'Sí, confirmar');
    expect($this->erp)->toHaveCount(1)
        ->and($this->erp[0]->method())->toBe('POST')
        ->and($this->erp[0]->header('Idempotency-Key')[0])->toBe($run->id)
        ->and($this->erp[0]->header('X-Canal')[0])->toBe('whatsapp')
        ->and(json_decode($this->erp[0]->body(), true))->toBe(['pedido' => '10683', 'motivo' => 'la pintura salió defectuosa', 'telefono' => '+573001234567'])
        ->and(actionLastOut($this)['text']['body'])->toBe('Listo, quedó creada la garantía G-77 del pedido 10683.')
        // El toque lo atiende la confirmación, no el modelo.
        ->and($ai->requests)->toBe([]);
    $fresh = ($this->in)(fn () => $run->fresh());
    expect($fresh->status)->toBe('succeeded')->and($fresh->output)->toBe(['ticket' => 'G-77'])->and($fresh->confirmed_at)->not->toBeNull()
        ->and($fresh->confirmation_message_id)->not->toBeNull();
    $events = ($this->in)(fn () => ConversationEvent::query()->where('kind', 'action')->orderBy('id')->get());
    expect($events->pluck('data.status')->all())->toBe(['awaiting_confirmation', 'succeeded'])
        ->and($events->pluck('actor')->all())->toBe(['ai', 'contact'])
        ->and($events->last()->data)->toBe(['run' => $run->publicId(), 'name' => 'Crear una garantía', 'status' => 'succeeded', 'kind' => 'write']);
    // Y quien abre el chat lo ve en su historia (0.90.0).
    expect(actionLines($this))->toBe([
        ['kind' => 'write', 'status' => 'awaiting_confirmation', 'name' => 'Crear una garantía'], ['kind' => 'write', 'status' => 'succeeded', 'name' => 'Crear una garantía'],
    ]);

    // Un segundo toque no vuelve a llamar ni responde.
    $sent = outboundCount($this);
    actionTaps($this, ActionConfirmationIds::yes($run->id), 'Sí, confirmar');
    expect($this->erp)->toHaveCount(1)->and(outboundCount($this))->toBe($sent)->and($ai->requests)->toBe([]);
    // La respuesta de la confirmación es de la IA: no cuenta como respuesta de una persona.
    $last = ($this->in)(fn () => Message::query()->where('direction', 'out')->orderByDesc('id')->first());
    expect($last->idempotency_key)->toStartWith('agent:act:');
});

it('«No» no llama al sistema y lo dice', function () {
    writeAction($this);
    $run = askForWarranty($this);
    FakeAiGateway::install();
    actionTaps($this, ActionConfirmationIds::no($run->id), 'No');

    expect($this->erp)->toBe([])
        ->and(($this->in)(fn () => $run->fresh()->status))->toBe('declined')
        ->and(actionLastOut($this)['text']['body'])->toBe('Listo, no hice ningún cambio.');
});

it('una confirmación vencida no llama: el comando la vence y el toque lo explica una vez', function () {
    writeAction($this);
    $run = askForWarranty($this);
    $this->travel(31)->minutes();
    $this->artisan('igr:agent:actions-expire')->assertSuccessful();
    expect(($this->in)(fn () => $run->fresh()->status))->toBe('expired');

    FakeAiGateway::install();
    actionTaps($this, ActionConfirmationIds::yes($run->id), 'Sí, confirmar');
    expect($this->erp)->toBe([])->and(actionLastOut($this)['text']['body'])->toBe('Esa confirmación venció; si quieres, lo intentamos de nuevo.');
    $sent = outboundCount($this);
    actionTaps($this, ActionConfirmationIds::yes($run->id), 'Sí, confirmar');
    expect(outboundCount($this))->toBe($sent)->and($this->erp)->toBe([]);
});

it('una confirmada que se quedó sin resultado pasa al equipo y no se repite', function () {
    writeAction($this);
    $run = askForWarranty($this);
    FakeAiGateway::install();
    // El servidor se cortó entre la confirmación y la respuesta del sistema.
    ($this->in)(fn () => $run->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save());
    $this->travel(3)->minutes();
    $this->artisan('igr:agent:actions-expire')->assertSuccessful();
    expect(($this->in)(fn () => $run->fresh()->status))->toBe('confirmed');

    $this->travel(3)->minutes();
    $this->artisan('igr:agent:actions-expire')->assertSuccessful();
    $chat = ($this->in)(fn () => Conversation::query()->find($run->conversation_id));
    expect(($this->in)(fn () => $run->fresh()->only(['status', 'error'])))->toBe(['status' => 'failed', 'error' => 'no_result'])
        ->and($this->erp)->toBe([])
        ->and(actionLastOut($this)['text']['body'])->toBe('No pude comprobar si quedó hecho; una persona del equipo lo revisa y te escribe.')
        ->and($chat->ai_hold)->toBe('handoff')->and($chat->handoff_reason)->toBe('action_failed')
        ->and($chat->handoff_summary)->toContain('Crear una garantía')->toContain('antes de repetirlo')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'action')->orderByDesc('id')->first())->data['error'])->toBe('no_result');

    // Otra pasada no repite nada, y un segundo toque del cliente tampoco llama.
    $sent = outboundCount($this);
    $this->artisan('igr:agent:actions-expire')->assertSuccessful();
    actionTaps($this, ActionConfirmationIds::yes($run->id), 'Sí, confirmar');
    expect($this->erp)->toBe([])->and(outboundCount($this))->toBe($sent);
});

it('una confirmada de hace días solo se cierra: no se le escribe al cliente', function () {
    writeAction($this);
    $run = askForWarranty($this);
    ($this->in)(fn () => $run->forceFill(['status' => 'confirmed', 'confirmed_at' => now()->subDays(3)])->save());
    $sent = outboundCount($this);
    $this->artisan('igr:agent:actions-expire')->assertSuccessful();
    expect(($this->in)(fn () => $run->fresh()->error))->toBe('no_result')->and(outboundCount($this))->toBe($sent)
        ->and(($this->in)(fn () => Conversation::query()->find($run->conversation_id)->ai_hold))->not->toBe('handoff');
});

it('vencida sin que corra el comando: el toque tampoco llama', function () {
    writeAction($this);
    $run = askForWarranty($this);
    $this->travel(45)->minutes();
    FakeAiGateway::install();
    actionTaps($this, ActionConfirmationIds::yes($run->id), 'Sí, confirmar');

    expect($this->erp)->toBe([])->and(($this->in)(fn () => $run->fresh()->status))->toBe('expired');
});

it('un «sí» escrito confirma si hay una sola acción esperando, y no si hay dos', function () {
    writeAction($this);
    $run = askForWarranty($this);
    $ai = FakeAiGateway::install();
    actionSays($this, 'Sí, gracias');
    expect($this->erp)->toHaveCount(1)
        ->and(($this->in)(fn () => $run->fresh()->status))->toBe('succeeded')
        ->and($ai->requests)->toBe([]);

    // Dos esperando en el chat: «sí» no sabe cuál y no llama; la IA atiende el mensaje.
    $second = writeAction($this, ['key' => 'cambiar_direccion', 'name' => 'Cambiar la dirección de entrega', 'confirm_template' => 'Voy a cambiar la dirección del pedido {{pedido}}. ¿Confirmas?']);
    $first = askForWarranty($this);
    ($this->in)(fn () => AgentActionRun::query()->create([
        'workspace_id' => $this->ws->id, 'action_id' => $second->id, 'action_key' => $second->key, 'action_name' => $second->name, 'kind' => 'write',
        'conversation_id' => $first->conversation_id, 'contact_id' => $first->contact_id, 'status' => 'awaiting_confirmation',
        'input' => ['pedido' => '10683', 'motivo' => 'mudanza'], 'expires_at' => now()->addMinutes(30), 'is_test' => false,
    ]));
    $ai = FakeAiGateway::install()->reply('¿Cuál de los dos cambios confirmas: la garantía o la dirección?');
    actionSays($this, 'sí');
    expect($this->erp)->toHaveCount(1)
        ->and(($this->in)(fn () => AgentActionRun::query()->where('status', 'awaiting_confirmation')->count()))->toBe(2)
        ->and(actionLastOut($this)['text']['body'])->toContain('¿Cuál de los dos');
});

it('un toque desde otra conversación no hace nada', function () {
    writeAction($this);
    $run = askForWarranty($this);
    $sent = outboundCount($this);
    FakeAiGateway::install();
    actionTaps($this, ActionConfirmationIds::yes($run->id), 'Sí, confirmar', '573109998877');

    expect($this->erp)->toBe([])
        ->and(($this->in)(fn () => $run->fresh()->status))->toBe('awaiting_confirmation')
        ->and(outboundCount($this))->toBe($sent)
        ->and(($this->in)(fn () => Conversation::query()->count()))->toBe(2);
});

it('rechaza un dato «lo dice el cliente» que el cliente no escribió, sin llamar', function () {
    writeAction($this);
    FakeAiGateway::install()
        ->callTool('action_crear_garantia', ['pedido' => '99999', 'motivo' => 'defecto'])
        ->reply('Claro, ¿me confirmas el número de tu pedido?');
    actionSays($this, 'Quiero hacer válida la garantía, la pintura salió mala');

    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($run->status)->toBe('rejected')->and($run->input['pedido'])->toBe('99999')
        ->and($this->erp)->toBe([])
        ->and(actionLastOut($this)['text']['body'])->toBe('Claro, ¿me confirmas el número de tu pedido?')
        // Un rechazo no cuenta como uso, ni es una falla que haya que contarle al equipo: le faltaba un dato y lo pidió.
        ->and(($this->in)(fn () => AgentAction::query()->sole()->uses_count))->toBe(0)
        ->and(actionLines($this))->toBe([]);
});

it('un dato «..» que cambiaría la ruta de la llamada se rechaza sin llamar (0.67.0, E10)', function () {
    readAction($this, ['fields' => [['key' => 'guia', 'label' => 'Número de guía', 'type' => 'string', 'required' => true, 'from_customer' => false]]]);
    FakeAiGateway::install()
        ->callTool('action_consultar_envio', ['guia' => '..'])
        ->reply('¿Me confirmas el número de guía?');
    actionSays($this, 'Hola, ¿dónde va mi envío? La guía es ..');

    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($run->status)->toBe('rejected')->and($run->error)->toBe('unsafe_url')->and($this->erp)->toBe([])
        ->and(($this->in)(fn () => AgentAction::query()->sole()->uses_count))->toBe(0);
});

it('con la habilidad «acciones» apagada no ofrece las herramientas', function () {
    readAction($this);
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['skills' => json_encode(['actions' => false])]));
    $ai = FakeAiGateway::install()->reply('Déjame revisar con el equipo.');
    actionSays($this, '¿Dónde va mi envío? Guía 4455');

    expect($ai->requests[0]['tools'])->not->toContain('action_consultar_envio')
        ->and($ai->requests[0]['request']->system)->not->toContain('Las herramientas que empiezan por action_');
});

it('pausar o cambiar una acción vence lo que esperaba confirmación', function () {
    $action = writeAction($this);
    $run = askForWarranty($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$action->publicId()}/pause")->assertOk()->assertJsonPath('action.status', 'paused');
    expect(($this->in)(fn () => $run->fresh()->status))->toBe('expired');

    FakeAiGateway::install();
    actionTaps($this, ActionConfirmationIds::yes($run->id), 'Sí, confirmar');
    expect($this->erp)->toBe([]);
});

/** @return array<string, mixed> */
function actionPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'key' => 'consultar_envio', 'name' => 'Consultar mi envío', 'kind' => 'read',
        'when' => 'Cuando el cliente pregunte dónde va su envío y dé el número de guía.',
        'fields' => [['key' => 'guia', 'label' => 'Número de guía', 'type' => 'string', 'required' => true, 'from_customer' => true]],
        'request' => ['method' => 'GET', 'url' => 'https://erp.test/envios/{{guia}}', 'headers' => [['name' => 'X-Canal', 'value' => 'whatsapp']]],
        'auth_type' => 'bearer', 'auth_secret' => 'sk_live_supersecreto_1234',
        'response_fields' => [['path' => 'estado', 'label' => 'estado'], ['path' => 'dias', 'label' => 'dias']],
    ], $overrides);
}

it('API: crea en borrador sin devolver el secreto, prueba, activa y un cambio en la llamada la devuelve a borrador', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload())->assertCreated();
    expect($res->json('action.status'))->toBe('draft')
        ->and($res->json('action.auth_configured'))->toBeTrue()
        ->and($res->json('action.auth_hint'))->toBe('1234')
        ->and($res->json('action.request.headers'))->toBe(['X-Canal' => 'whatsapp'])
        ->and($res->json('action'))->not->toHaveKey('auth_secret')
        ->and($res->getContent())->not->toContain('supersecreto');
    $id = $res->json('action.id');
    // En la base, cifrado.
    $raw = ($this->in)(fn () => AgentAction::query()->toBase()->where('id', AgentAction::findByPublicId($id)?->id)->value('auth_secret'));
    expect($raw)->not->toContain('supersecreto');

    // Activar sin probar: 422.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$id}/activate")->assertUnprocessable()->assertJsonPath('code', 'untested');

    // Probar con valores de ejemplo: llama de verdad y queda en el historial como prueba.
    $test = $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$id}/test", ['values' => ['guia' => '123']])->assertOk();
    expect($test->json('ok'))->toBeTrue()->and($test->json('http_status'))->toBe(200)
        ->and($test->json('values'))->toBe(['estado' => 'En camino', 'dias' => 4])
        ->and($test->json('action.tested_current'))->toBeTrue()
        ->and($this->erp[0]->url())->toBe('https://erp.test/envios/123');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions/{$id}/activate")->assertOk()->assertJsonPath('action.status', 'active');

    // Cambiar solo el nombre no la desactiva; cambiar la dirección sí.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/actions/{$id}", actionPayload(['name' => 'Dónde va mi envío']))
        ->assertOk()->assertJsonPath('action.status', 'active');
    $res = $this->actingAs($this->owner)->putJson("{$this->api}/agent/actions/{$id}", actionPayload(['request' => ['url' => 'https://erp.test/v2/envios/{{guia}}']]))->assertOk();
    expect($res->json('action.status'))->toBe('draft')->and($res->json('action.tested_current'))->toBeFalse()
        // El secreto se conserva si no se manda.
        ->and($res->json('action.auth_configured'))->toBeTrue();

    // Lista con topes y variables; el historial y el detalle de una ejecución.
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/agent/actions")->assertOk();
    expect($list->json('actions'))->toHaveCount(1)->and($list->json('limits.used'))->toBe(1)
        ->and($list->json('variables'))->toContain('contacto.telefono')
        ->and($list->getContent())->not->toContain('supersecreto');
    $runs = $this->actingAs($this->owner)->getJson("{$this->api}/agent/actions/{$id}/runs")->assertOk()->json('runs');
    expect($runs)->toHaveCount(1)->and($runs[0]['is_test'])->toBeTrue()->and($runs[0]['status'])->toBe('succeeded')->and($runs[0])->not->toHaveKey('input');
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/agent/actions/runs/{$runs[0]['id']}")->assertOk();
    expect($detail->json('run.input'))->toBe(['guia' => '123'])->and($detail->json('run.output'))->toBe(['estado' => 'En camino', 'dias' => 4])
        ->and($detail->json('run.action.key'))->toBe('consultar_envio');

    // Borrar.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/agent/actions/{$id}")->assertOk()->assertJsonPath('deleted', true);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/agent/actions")->json('actions'))->toBe([]);
});

it('API: la clave guardada no viaja a otro sitio: al cambiar la dirección hay que escribir la de ese sitio', function () {
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload())->assertCreated()->json('action.id');
    $sin = fn (array $over): array => array_diff_key(actionPayload($over), ['auth_secret' => true]);
    $saved = fn (): ?AgentAction => ($this->in)(fn () => AgentAction::findByPublicId($id));

    // Otra dirección del mismo sitio: la clave se queda.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/actions/{$id}", $sin(['request' => ['url' => 'https://erp.test/v3/envios/{{guia}}']]))->assertOk();
    // Otro sitio, otro puerto o un subdominio: no se guarda ni se llama.
    foreach (['https://otro.test/envios/{{guia}}' => 'otro.test', 'https://erp.test:8443/envios/{{guia}}' => 'erp.test:8443', 'https://robo.erp.test/envios/{{guia}}' => 'robo.erp.test'] as $url => $host) {
        $this->actingAs($this->owner)->putJson("{$this->api}/agent/actions/{$id}", $sin(['request' => ['url' => $url]]))
            ->assertUnprocessable()->assertJsonPath('errors.auth_secret.0', "La clave guardada es de otro sitio. Escribe la de {$host}.");
    }
    // Tampoco por la dirección de prueba de una que cambia algo.
    $write = ['kind' => 'write', 'confirm_template' => '¿Confirmas {{guia}}?', 'request' => ['method' => 'POST', 'url' => 'https://erp.test/envios', 'body' => '{"guia": "{{guia}}"}']];
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/actions/{$id}", $sin(array_replace_recursive($write, ['request' => ['test_url' => 'https://otro.test/prueba']])))
        ->assertUnprocessable()->assertJsonValidationErrors('auth_secret');
    expect($saved()?->requestSpec()['url'])->toBe('https://erp.test/v3/envios/{{guia}}')->and($saved()?->auth_secret)->toBe('sk_live_supersecreto_1234');

    // Con la clave de ese sitio, o sin ninguna, sí.
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/actions/{$id}", actionPayload(['request' => ['url' => 'https://otro.test/envios/{{guia}}'], 'auth_secret' => 'la-de-otro']))->assertOk();
    expect($saved()?->auth_secret)->toBe('la-de-otro');
    $this->actingAs($this->owner)->putJson("{$this->api}/agent/actions/{$id}", $sin(['request' => ['url' => 'https://tercero.test/envios/{{guia}}'], 'auth_type' => 'none']))->assertOk();
    expect($saved()?->auth_secret)->toBeNull();
});

it('API: rechaza URL privadas, datos en el dominio, encabezados de autenticación y cuerpos que no son JSON', function () {
    config(['igr.webhooks.allow_private_urls' => false]);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['request' => ['url' => 'https://10.0.0.5/envios/{{guia}}']]))
        ->assertUnprocessable()->assertJsonValidationErrors('request.url');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['request' => ['url' => 'https://{{guia}}.erp.test/envios']]))
        ->assertUnprocessable()->assertJsonValidationErrors('request.url');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['request' => ['url' => 'http://erp.test/envios/{{guia}}']]))
        ->assertUnprocessable()->assertJsonValidationErrors('request.url');
    config(['igr.webhooks.allow_private_urls' => true]);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['request' => ['headers' => [['name' => 'Authorization', 'value' => 'Bearer abc']]]]))
        ->assertUnprocessable()->assertJsonValidationErrors('request.headers.0.name');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['request' => ['headers' => [['name' => 'X-Api-Key', 'value' => 'abc']]]]))
        ->assertUnprocessable()->assertJsonValidationErrors('request.headers.0.name');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['request' => ['url' => 'https://erp.test/envios/{{otro}}']]))
        ->assertUnprocessable()->assertJsonValidationErrors('request.url');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['kind' => 'write', 'confirm_template' => 'Vas a consultar {{guia}}. ¿Confirmas?',
        'request' => ['method' => 'POST', 'body' => '{"guia": "{{guia}}"']]))
        ->assertUnprocessable()->assertJsonValidationErrors('request.body');
    // Con `basic`, el secreto es usuario:contraseña.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['auth_type' => 'basic', 'auth_secret' => 'solo-una-clave']))
        ->assertUnprocessable()->assertJsonValidationErrors('auth_secret');
    // Una que cambia algo necesita el resumen para confirmar.
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['kind' => 'write', 'request' => ['method' => 'POST', 'body' => '{"guia": "{{guia}}"}']]))
        ->assertUnprocessable()->assertJsonValidationErrors('confirm_template');
    expect(($this->in)(fn () => AgentAction::query()->count()))->toBe(0);
});

it('API: un agente ve las acciones pero no las cambia, no las prueba ni ve lo que se mandó', function () {
    $action = readAction($this, ['status' => 'draft']);
    ($this->in)(fn () => AgentActionRun::query()->create([
        'workspace_id' => $this->ws->id, 'action_id' => $action->id, 'action_key' => $action->key, 'action_name' => $action->name, 'kind' => 'read',
        'status' => 'succeeded', 'input' => ['guia' => '4455'], 'output' => ['estado' => 'En camino'], 'is_test' => false,
    ]));
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $id = $action->publicId();

    $list = $this->actingAs($agent)->getJson("{$this->api}/agent/actions")->assertOk();
    expect($list->json('actions.0.key'))->toBe('consultar_envio')->and($list->json('actions.0.uses_30d'))->toBe(1);
    $runs = $this->actingAs($agent)->getJson("{$this->api}/agent/actions/{$id}/runs")->assertOk()->json('runs');
    $this->actingAs($agent)->getJson("{$this->api}/agent/actions/runs/{$runs[0]['id']}")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/actions", actionPayload(['key' => 'otra']))->assertForbidden();
    $this->actingAs($agent)->putJson("{$this->api}/agent/actions/{$id}", actionPayload())->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/actions/{$id}/test", ['values' => ['guia' => '1']])->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/actions/{$id}/activate")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/agent/actions/{$id}/pause")->assertForbidden();
    $this->actingAs($agent)->deleteJson("{$this->api}/agent/actions/{$id}")->assertForbidden();
    expect($this->erp)->toBe([]);
});

it('API: tope de acciones por espacio de trabajo y nombre corto único', function () {
    config(['igr-ai.actions.max_per_workspace' => 1]);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload())->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload(['key' => 'otra']))->assertUnprocessable()->assertJsonValidationErrors('key');
    config(['igr-ai.actions.max_per_workspace' => 5]);
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/actions", actionPayload())->assertUnprocessable()->assertJsonValidationErrors('key');
});

it('«Pruébalo» simula lo que cambia algo sin llamar al sistema', function () {
    writeAction($this, ['status' => 'draft']);
    FakeAiGateway::install()
        ->callTool('action_crear_garantia', ['pedido' => '10683', 'motivo' => 'defecto de fábrica'])
        ->reply('Voy a crear la garantía del pedido 10683. ¿Confirmas?');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Garantía del pedido 10683, salió con defecto de fábrica']]])->assertOk();

    expect($res->json('reply'))->toContain('¿Confirmas?')->and($this->erp)->toBe([]);
    // Lo que lee la SPA de la herramienta: pediría confirmar, con el resumen (en la prueba no se ejecuta).
    expect(json_decode((string) $res->json('tool_calls.0.output'), true))->toMatchArray(['needs_confirmation' => true, 'summary' => 'Voy a crear la garantía del pedido 10683 por «defecto de fábrica». ¿Confirmas?']);
    $run = ($this->in)(fn () => AgentActionRun::query()->sole());
    expect($run->status)->toBe('simulated')->and($run->is_test)->toBeTrue()
        ->and($run->output['would_send']['url'])->toBe('https://erp.test/garantias')
        ->and($run->output['would_send']['body'])->toContain('"telefono": "+573000000000"');
});

it('un procedimiento puede nombrar una acción propia del espacio de trabajo', function () {
    readAction($this);
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/agent/procedures")->assertOk();
    expect($list->json('tools'))->toContain('action_consultar_envio', 'get_order_status');

    $body = ['name' => 'Envíos', 'key' => 'envios', 'trigger' => 'El cliente pregunta por su envío.',
        'steps' => "1. Pide el número de guía.\n2. Consulta el envío con action_consultar_envio.", 'tools' => ['action_consultar_envio'], 'status' => 'active'];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", $body)->assertCreated();
    expect($res->json('procedure.tools'))->toBe(['action_consultar_envio']);

    $this->actingAs($this->owner)->postJson("{$this->api}/agent/procedures", ['key' => 'otro', 'tools' => ['action_no_existe']] + $body)
        ->assertUnprocessable()->assertJsonValidationErrors('tools.0');
});
