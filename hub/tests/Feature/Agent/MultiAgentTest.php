<?php

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRouter;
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
 * Varios agentes por función (0.23.0, docs/diseno/varios-agentes.md §4): sin agentes todo sigue igual; con agentes, las
 * reglas eligen quién atiende cada chat (sin IA para canal, cuenta, anuncio, cliente y horario; con una sola pregunta para
 * el tema), cada agente lee su vista (lo suyo encima del principal) y puede pasar el chat a otro con topes contra el
 * ping-pong. De punta a punta con el webhook de Meta.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    $this->graph = [];
    Http::fake(['graph.test/*' => function (HttpRequest $request) {
        $this->graph[] = json_decode($request->body(), true);

        return Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]]);
    }]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'persona_name' => 'Laura']));
});

function maSays($test, string $text, string $from = '573001234567'): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);

    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

/** @return list<string> los textos que salieron por la Cloud API */
function maSent($test): array
{
    $messages = array_filter($test->graph, fn (array $m) => in_array($m['type'] ?? null, ['text', 'interactive'], true));

    return array_values(array_map(fn (array $m) => (string) ($m['text']['body'] ?? $m['interactive']['body']['text'] ?? ''), $messages));
}

/**
 * Un agente publicado (como si se hubiera publicado el borrador).
 *
 * @param  array<string, mixed>  $fields
 */
function maAgent($test, string $key, string $name, array $fields = [], bool $publish = true): AgentProfile
{
    return ($test->in)(function () use ($test, $key, $name, $fields, $publish) {
        $agent = AgentProfile::query()->create($fields + [
            'workspace_id' => $test->ws->id, 'key' => $key, 'name' => $name, 'role' => 'custom', 'status' => 'active',
            'position' => (int) AgentProfile::query()->max('position') + 1, 'pending_delete' => false,
        ]);
        if ($publish) {
            $agent->forceFill(['published' => $agent->snapshot()])->save();
        }

        return $agent->refresh();
    });
}

/** @param list<array<string, mixed>> $rules las reglas publicadas de «A quién va cada chat» */
function maRules($test, array $rules): void
{
    ($test->in)(fn () => AgentSettings::query()->whereKey($test->ws->id)->update(['routing' => json_encode($rules)]));
}

function maConversation($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->sole());
}

/** @return list<string> los tipos de evento del chat, en orden */
function maEvents($test, string $kind): array
{
    return ($test->in)(fn () => ConversationEvent::query()->where('kind', $kind)->orderBy('id')->get()->map(fn ($e) => (array) $e->data)->all());
}

it('sin agentes nada cambia: el mismo system, sin transfer_to_agent ni payload.ai_agent y la bandeja sin agentes', function () {
    $ai = FakeAiGateway::install()->reply('Hola Ana, claro que sí. ¿Qué producto buscas?');
    maSays($this, 'Hola, quiero comprar');

    expect(maSent($this))->toBe(['Hola Ana, claro que sí. ¿Qué producto buscas?']);
    $system = $ai->requests[0]['request']->system;
    expect($ai->requests[0]['tools'])->not->toContain('transfer_to_agent')
        ->and($system)->not->toContain('Otros agentes del equipo')->not->toContain('Tu función en el equipo');
    $out = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect((array) $out->payload)->not->toHaveKey('ai_agent');
    $c = maConversation($this);
    expect($c->ai_agent_id)->toBeNull()->and(maEvents($this, 'agent_routed'))->toBe([]);

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations")->assertOk();
    expect($list->json('ai_agents'))->toBe([])->and($list->json('data.0.ai_agent'))->toBeNull();

    // Un agente solo en el borrador no cambia lo que lee el chat: el system es el mismo, byte por byte.
    maAgent($this, 'soporte', 'Soporte', ['description' => 'Pedidos y reclamos'], false);
    $ai->reply('Hola Ana, claro que sí. ¿Qué producto buscas?');
    maSays($this, 'Hola, quiero comprar');
    expect($ai->requests[1]['request']->system)->toBe($system)->and($ai->requests[1]['tools'])->not->toContain('transfer_to_agent');
});

it('la vista de un agente: lo suyo encima del principal, las secciones compartidas, sus procedimientos, habilidades y acciones', function () {
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update([
        'scope' => 'pinturas y acabados', 'personality' => json_encode(['style' => 'direct']),
        'instruction_sections' => json_encode([
            ['title' => 'Horarios', 'body' => 'Atendemos de lunes a sábado.', 'shared' => true],
            ['title' => 'Ventas', 'body' => 'Ofrece el kit completo.'],
        ]),
    ]));
    $agent = maAgent($this, 'soporte', 'Soporte', [
        'persona_name' => 'Mateo', 'instruction_sections' => [['title' => 'Garantías', 'body' => 'Pide la foto del producto.']],
        'skills' => ['products' => false, 'cart' => false, 'orders' => true], 'actions' => ['consultar_guia'],
    ]);
    ($this->in)(function () {
        foreach ([['envios', 'Envíos', null], ['garantia', 'Garantía', ['soporte']], ['cotizar', 'Cotizar', ['main']]] as [$key, $name, $agents]) {
            $p = AgentProcedure::query()->create(['workspace_id' => $this->ws->id, 'key' => $key, 'name' => $name, 'trigger' => 'Cuando pregunta por '.$name,
                'steps' => 'Responde con lo que sabes.', 'status' => 'active', 'origin' => 'own', 'reviewed' => true, 'agents' => $agents]);
            $p->forceFill(['published' => $p->snapshot()])->save();
        }
    });

    $view = ($this->in)(fn () => AgentConfig::forAgent(AgentConfig::published($this->ws->id), 'soporte'));
    expect($view->agent->id)->toBe($agent->id)
        ->and($view->settings->persona_name)->toBe('Mateo')
        // Lo que no personaliza, del principal.
        ->and($view->settings->scope)->toBe('pinturas y acabados')
        ->and($view->settings->personalityRules()['style'])->toBe('direct')
        // Sus secciones y las compartidas del principal; no las demás.
        ->and(array_column($view->settings->instructionSections(), 'title'))->toBe(['Garantías', 'Horarios'])
        ->and($view->settings->instructionsText())->toContain('Pide la foto del producto.')->toContain('Atendemos de lunes a sábado.')->not->toContain('Ofrece el kit completo.')
        ->and($view->settings->allowsTool('search_products'))->toBeFalse()
        ->and($view->settings->allowsTool('get_order_status'))->toBeTrue()
        ->and(array_map(fn ($p) => $p->key, $view->procedures))->toBe(['envios', 'garantia']);

    $main = ($this->in)(fn () => AgentConfig::forAgent(AgentConfig::published($this->ws->id), null));
    expect($main->agent)->toBeNull()->and($main->settings->persona_name)->toBe('Laura')
        ->and(array_column($main->settings->instructionSections(), 'title'))->toBe(['Horarios', 'Ventas'])
        ->and(array_map(fn ($p) => $p->key, $main->procedures))->toBe(['envios', 'cotizar']);
});

it('las reglas sin IA: canal, cuenta, anuncio, cliente nuevo o recurrente y horario; gana la primera', function () {
    maAgent($this, 'ventas', 'Ventas');
    maAgent($this, 'soporte', 'Soporte');
    maAgent($this, 'noche', 'Noche');
    $ai = FakeAiGateway::install();
    maRules($this, [
        ['agent' => 'noche', 'conditions' => ['hours' => 'closed']],
        ['agent' => 'ventas', 'conditions' => ['source' => 'ad']],
        ['agent' => 'soporte', 'conditions' => ['customer' => 'returning', 'channels' => ['whatsapp']]],
        ['agent' => 'ventas', 'conditions' => ['accounts' => [$this->wa->publicId()]]],
    ]);
    $router = app(AgentRouter::class);
    $decide = fn (array $situation, ?string $account = null) => ($this->in)(fn () => $router->decide($this->ws->id, AgentConfig::published($this->ws->id),
        $situation + ['hours' => 'open', 'channel' => 'whatsapp', 'customer' => 'new', 'source' => 'other'], $account, 'Hola'));

    expect($decide(['hours' => 'closed', 'source' => 'ad'])->agent)->toBe('noche')
        ->and($decide(['source' => 'ad'])->agent)->toBe('ventas')
        ->and($decide(['customer' => 'returning'])->agent)->toBe('soporte')
        ->and($decide(['customer' => 'returning', 'channel' => 'messenger'])->agent)->toBe('main')
        ->and($decide([], $this->wa->publicId())->agent)->toBe('ventas')
        ->and($decide([])->agent)->toBe('main');
    $d = $decide(['source' => 'ad']);
    expect($d->rule)->toBe(1)->and($d->topic)->toBeNull()->and($d->why)->toContain('regla 2');
    // Sin temas en las reglas, ninguna pregunta a la IA.
    expect($ai->requests)->toBe([]);

    // Un agente en pausa se salta: lo atiende el principal y lo dice.
    ($this->in)(fn () => AgentProfile::query()->where('key', 'ventas')->update(['status' => 'paused']));
    $d = $decide(['source' => 'ad']);
    expect($d->agent)->toBe('main')->and($d->why)->toContain('Ventas no está atendiendo');
});

it('el tema: una sola pregunta con IA; sin IA, las frases claras y el clasificador de siempre', function () {
    maAgent($this, 'ventas', 'Ventas');
    maAgent($this, 'cobranza', 'Cobranza');
    maRules($this, [
        ['agent' => 'cobranza', 'conditions' => ['topic' => 'payment']],
        ['agent' => 'ventas', 'conditions' => ['topic' => 'purchase']],
    ]);
    $ai = FakeAiGateway::install()->replyJson(['topic' => 'payment', 'confidence' => 0.9]);
    $decide = fn (string $text) => ($this->in)(fn () => app(AgentRouter::class)->decide($this->ws->id, AgentConfig::published($this->ws->id),
        ['hours' => 'open', 'channel' => 'whatsapp', 'customer' => 'new', 'source' => 'other'], null, $text));

    $d = $decide('Quiero ponerme al día con lo que debo');
    expect($d->agent)->toBe('cobranza')->and($d->topic)->toBe('payment')->and($d->confidence)->toBe(0.9)
        ->and($ai->requests)->toHaveCount(1)->and($ai->requests[0]['request']->feature)->toBe('agent_routing');
    // El mismo texto otra vez: de la caché, sin otra llamada.
    expect($decide('Quiero ponerme al día con lo que debo')->agent)->toBe('cobranza')->and($ai->requests)->toHaveCount(1);
    // Poca confianza: nadie; lo atiende el principal.
    $ai->replyJson(['topic' => 'purchase', 'confidence' => 0.4]);
    expect($decide('Mmm no sé')->agent)->toBe('main');

    // Sin IA: «link de pago» es pagos; «quiero comprar» lo dice el clasificador.
    $ai->enabled = false;
    $d = $decide('Me mandas el link de pago?');
    expect($d->agent)->toBe('cobranza')->and($d->confidence)->toBe(0.7);
    expect($decide('Hola, quiero comprar dos galones, cuánto cuestan')->agent)->toBe('ventas')
        ->and($decide('Hola')->agent)->toBe('main');
});

it('elige el agente al llegar el mensaje, lo guarda en el chat y lo mantiene en el ciclo; al cerrar y reabrir decide otra vez', function () {
    $ventas = maAgent($this, 'ventas', 'Ventas', ['description' => 'Atiende a quien quiere comprar', 'persona_name' => 'Sofía']);
    maRules($this, [['agent' => 'ventas', 'conditions' => ['topic' => 'purchase']]]);
    $ai = FakeAiGateway::install()->replyJson(['topic' => 'purchase', 'confidence' => 0.95])->reply('¡Hola! Soy Sofía. ¿Qué producto buscas?');
    maSays($this, 'Hola, quiero comprar pintura');

    expect(maSent($this))->toBe(['¡Hola! Soy Sofía. ¿Qué producto buscas?']);
    $c = maConversation($this);
    expect($c->ai_agent_id)->toBe($ventas->id)->and($c->ai_routed_at)->not->toBeNull();
    expect(maEvents($this, 'agent_routed'))->toBe([['to' => 'ventas', 'rule' => 0, 'topic' => 'purchase']]);
    $turn = ($this->in)(fn () => AgentTurn::query()->sole());
    expect($turn->ai_agent_id)->toBe($ventas->id)->and($turn->status)->toBe('replied');
    $out = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect(((array) $out->payload)['ai_agent'])->toBe('ventas');
    // El agente lee su función y a quién puede pasar (nadie más: solo el principal).
    expect($ai->requests[1]['request']->system)->toContain('Tu función en el equipo (Ventas): Atiende a quien quiere comprar.')
        ->and($ai->requests[1]['tools'])->toContain('transfer_to_agent');

    // El mismo ciclo: no vuelve a preguntar el tema.
    $ai->reply('Tenemos vinilo y esmalte.');
    maSays($this, '¿Qué tipos tienen?');
    expect($ai->requests)->toHaveCount(3)->and($ai->requests[2]['request']->feature)->toBe('sales_agent')
        ->and(maEvents($this, 'agent_routed'))->toHaveCount(1);

    // La bandeja muestra el agente y filtra por él.
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?ai_agent=ventas")->assertOk();
    expect($list->json('data'))->toHaveCount(1)->and($list->json('data.0.ai_agent.key'))->toBe('ventas')
        ->and(collect($list->json('ai_agents'))->pluck('key')->all())->toBe(['main', 'ventas']);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?ai_agent=main")->json('data'))->toBe([]);

    // Cerrar y reabrir (un mensaje nuevo después de cerrar): decide otra vez.
    $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$c->publicId()}", ['status' => 'closed'])->assertOk();
    expect(maConversation($this)->ai_routed_at)->toBeNull();
    $ai->replyJson(['topic' => 'none', 'confidence' => 0.9])->reply('Hola de nuevo, ¿en qué te ayudo?');
    maSays($this, 'Buenas tardes');
    $c = maConversation($this);
    expect($c->ai_agent_id)->toBeNull()->and($c->ai_routed_at)->not->toBeNull()
        ->and(collect(maEvents($this, 'agent_routed'))->last())->toBe(['to' => 'main', 'rule' => null, 'topic' => null]);
});

it('un agente pasa el chat a otro: solo responde el nuevo, se presenta y el traspaso queda en el chat', function () {
    $ventas = maAgent($this, 'ventas', 'Ventas', ['description' => 'Quien quiere comprar', 'persona_name' => 'Sofía']);
    $soporte = maAgent($this, 'soporte', 'Soporte', ['description' => 'Pedidos, envíos y reclamos', 'persona_name' => 'Mateo']);
    maRules($this, [['agent' => 'ventas', 'conditions' => []]]);
    $ai = FakeAiGateway::install()
        ->callTool('transfer_to_agent', ['agent' => 'soporte', 'reason' => 'Pregunta por un pedido', 'summary' => 'Ana espera su pedido de pintura.'])
        ->reply('Te paso con soporte.')
        ->reply('Hola, soy Mateo, de soporte. ¿Me das el número de tu pedido?');
    maSays($this, '¿Dónde está mi pedido?');

    expect(maSent($this))->toBe(['Hola, soy Mateo, de soporte. ¿Me das el número de tu pedido?']);
    $turns = ($this->in)(fn () => AgentTurn::query()->orderBy('id')->get());
    expect($turns)->toHaveCount(2)
        ->and($turns[0]->ai_agent_id)->toBe($ventas->id)->and($turns[0]->status)->toBe('transferred')->and($turns[0]->handoff_reason)->toBe('agent:soporte')
        ->and($turns[0]->reply_message_id)->toBeNull()
        ->and($turns[1]->ai_agent_id)->toBe($soporte->id)->and($turns[1]->status)->toBe('replied');
    $c = maConversation($this);
    expect($c->ai_agent_id)->toBe($soporte->id)->and($c->ai_transfer['from'])->toBe('ventas')->and($c->ai_transfer['to'])->toBe('soporte')
        ->and($c->ai_transfer['summary'])->toBe('Ana espera su pedido de pintura.');
    expect(maEvents($this, 'agent_transferred'))->toBe([['from' => 'ventas', 'to' => 'soporte', 'reason' => 'Pregunta por un pedido']]);
    // Ventas veía a quién podía pasar; Soporte lee el traspaso en el contexto (no en el system) y se presenta.
    expect($ai->requests[0]['request']->system)->toContain('Otros agentes del equipo')->toContain('soporte · Soporte: Pedidos, envíos y reclamos');
    $second = $ai->requests[1]['request'];
    expect($second->system)->not->toContain('Te pasó este chat')
        ->and(json_encode($second->messages, JSON_UNESCAPED_UNICODE))->toContain('Te pasó este chat Ventas, otro agente del equipo: Pregunta por un pedido.')
        ->toContain('Lo que ya se sabe: Ana espera su pedido de pintura.')->toContain('Empieza tu respuesta presentándote en una línea («Hola, soy Mateo, de soporte»)');
    $out = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect(((array) $out->payload)['ai_agent'])->toBe('soporte');

    // Los resultados por agente: Ventas lo pasó; Soporte lo atendió y lo resolvió sin una persona.
    $by = collect($this->actingAs($this->owner)->getJson("{$this->api}/agent/performance")->assertOk()->json('by_agent'))->keyBy('key');
    expect($by->keys()->all())->toBe(['main', 'ventas', 'soporte'])
        ->and($by['ventas']['transfers_out'])->toBe(1)->and($by['ventas']['chats'])->toBe(0)
        ->and($by['soporte']['chats'])->toBe(1)->and($by['soporte']['resolved'])->toBe(1)->and($by['soporte']['transfers_in'])->toBe(1)
        ->and($by['main']['chats'])->toBe(0);
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/agent/agents")->assertOk();
    $row = collect($list->json('agents'))->firstWhere('key', 'soporte');
    expect($row['stats_30d']['chats'])->toBe(1);
    // El principal trae sus propias cifras para su tarjeta (no viene en la lista de agentes).
    expect($list->json('main_stats_30d'))->toMatchArray(['chats' => 0, 'transfers_in' => 0])->not->toHaveKey('key');
});

it('el ping-pong entre agentes termina con una persona', function () {
    maAgent($this, 'ventas', 'Ventas', ['description' => 'Ventas']);
    maAgent($this, 'soporte', 'Soporte', ['description' => 'Soporte']);
    maRules($this, [['agent' => 'ventas', 'conditions' => []]]);
    FakeAiGateway::install()
        ->callTool('transfer_to_agent', ['agent' => 'soporte', 'reason' => 'Es un pedido', 'summary' => 'Pedido.'])->reply('')
        ->callTool('transfer_to_agent', ['agent' => 'ventas', 'reason' => 'Quiere comprar', 'summary' => 'Compra.'])->reply('')
        ->reply('No debería salir.');
    maSays($this, 'Tengo una duda con mi compra');

    $turns = ($this->in)(fn () => AgentTurn::query()->orderBy('id')->get());
    expect($turns->pluck('status')->all())->toBe(['transferred', 'handoff'])
        ->and($turns[1]->handoff_reason)->toBe('agent_loop');
    expect(maSent($this))->not->toContain('No debería salir.');
    expect(maEvents($this, 'agent_transferred'))->toHaveCount(1);
    expect(maConversation($this)->ai_mode)->toBe('off');
});

it('al pasar a una persona, un agente con equipo asignado reparte entre los conectados', function () {
    $ana = $this->addMember($this->ws, WorkspaceRole::Agent);
    $luis = $this->addMember($this->ws, WorkspaceRole::Agent);
    $off = $this->addMember($this->ws, WorkspaceRole::Agent);
    // Sin el grupo del agente le tocaría al primero de los conectados; el grupo tiene al segundo y a uno desconectado.
    [, $second] = collect([$ana->id, $luis->id])->sort()->values()->all();
    maAgent($this, 'soporte', 'Soporte', ['handoff_assignees' => [$second, $off->id]]);
    maRules($this, [['agent' => 'soporte', 'conditions' => []]]);
    // Nadie conectado al llegar el mensaje (no se asigna); se conectan antes de que la IA pase el chat.
    FakeAiGateway::install()
        ->during(function () use ($ana, $luis) {
            foreach ([$ana, $luis] as $u) {
                app(InboxPresence::class)->heartbeat($this->ws->id, $u->id, true);
            }
        })
        ->callTool('handoff_to_human', ['reason' => 'needs_person', 'summary' => 'Necesita un caso especial.'])->reply('Ya te comunico con el equipo.');
    maSays($this, 'Tengo un caso especial con una garantía');

    expect(maConversation($this)->assignee_id)->toBe($second);
    expect(collect(maEvents($this, 'handoff'))->last())->toBe(['reason' => 'needs_person', 'agent' => 'soporte']);
});

it('cambiar a mano el agente del chat; uno en pausa no se puede elegir', function () {
    $ventas = maAgent($this, 'ventas', 'Ventas');
    maAgent($this, 'pausado', 'Pausado', ['status' => 'paused']);
    FakeAiGateway::install()->reply('Hola Ana.');
    maSays($this, 'Hola');
    $c = maConversation($this);
    $url = "{$this->api}/inbox/conversations/{$c->publicId()}/ai-agent";

    $this->actingAs($this->owner)->putJson($url, ['agent' => 'ventas'])->assertOk()->assertJsonPath('ai_agent.key', 'ventas');
    expect(maConversation($this)->ai_agent_id)->toBe($ventas->id);
    expect(collect(maEvents($this, 'agent_changed'))->last())->toMatchArray(['from' => 'main', 'to' => 'ventas']);
    $this->actingAs($this->owner)->putJson($url, ['agent' => 'pausado'])->assertStatus(422);
    $this->actingAs($this->owner)->putJson($url, ['agent' => null])->assertOk()->assertJsonPath('ai_agent.key', 'main');
    expect(maConversation($this)->ai_agent_id)->toBeNull();

    // Otro espacio de trabajo no ve ni cambia este chat.
    $other = $this->userWith2fa();
    $ws2 = $this->workspaceFor($other, 'Otra tienda');
    $this->actingAs($other)->putJson("/api/w/{$ws2->publicId()}/inbox/conversations/{$c->publicId()}/ai-agent", ['agent' => null])->assertNotFound();
});

it('«Pruébalo» con las reglas: responde el agente que eligen y dice por qué y los traspasos', function () {
    maAgent($this, 'ventas', 'Ventas', ['persona_name' => 'Sofía']);
    maAgent($this, 'soporte', 'Soporte', ['persona_name' => 'Mateo']);
    maRules($this, [['agent' => 'ventas', 'conditions' => ['source' => 'ad']], ['agent' => 'soporte', 'conditions' => []]]);
    FakeAiGateway::install()
        ->callTool('transfer_to_agent', ['agent' => 'ventas', 'reason' => 'Quiere comprar', 'summary' => 'Busca pintura.'])->reply('')
        ->reply('Hola, soy Sofía, de ventas. ¿Qué color buscas?');

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", [
        'messages' => [['role' => 'user', 'content' => 'Hola, quiero comprar pintura']], 'agent' => 'route',
    ])->assertOk();
    expect($res->json('reply'))->toBe('Hola, soy Sofía, de ventas. ¿Qué color buscas?')
        ->and($res->json('agent.key'))->toBe('ventas')
        ->and($res->json('routed'))->toBe(['rule' => 1, 'topic' => null])
        ->and($res->json('transfers'))->toBe([['from' => 'soporte', 'to' => 'ventas', 'reason' => 'Quiere comprar']]);
    // La prueba no deja eventos ni cambia chats.
    expect(maEvents($this, 'agent_transferred'))->toBe([]);
});
