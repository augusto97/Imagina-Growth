<?php

use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Commerce\Models\Product;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * «En qué se basó» (0.87.0, docs/diseno/agente-pregunta-equipo.md §6): en cada mensaje de la IA, qué leyó, qué consultó, qué procedimiento
 * siguió, qué recordaba de la persona y qué le pidió el equipo, con nombres que se entienden. Nunca lo que contestó una herramienta ni una
 * clave interna; los enlaces, solo para quien administra el agente.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(function () {
        $this->account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']);
        $this->contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567']);
        $this->conversation = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]);
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 9,
            'profile' => ['shipping' => 'Envío gratis desde $150.000.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);
    });
    // Lo que manda la IA queda en el chat, como con el despachador real.
    FakeMessageDispatcher::install()->respondWith(fn (OutboundMessage $m) => DispatchResult::queued(Message::query()->forceCreate(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $this->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'agent', 'status' => 'sent',
        'payload' => ['type' => 'text', 'text' => (string) ($m->context['text'] ?? '')], 'conversation_id' => $this->conversation->id, 'created_at' => now()])->id));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->answer = fn (string $text): AgentTurn => ($this->in)(function () use ($text) {
        $inbound = Message::query()->forceCreate(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->conversation->id, 'created_at' => now()]);
        app(ConversationAgent::class)->onInbound($this->conversation->fresh(), $inbound);

        return AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail();
    });
    $this->basis = fn (AgentTurn $turn, $who = null) => $this->actingAs($who ?? $this->owner)->getJson("{$this->api}/agent/turns/{$turn->publicId()}/basis");
});

/** Una fuente lista de la biblioteca. */
function basisSource($test, string $title, string $text): KnowledgeSource
{
    return ($test->in)(function () use ($test, $title, $text) {
        $source = KnowledgeSource::query()->create(['workspace_id' => $test->ws->id, 'kind' => 'faq', 'title' => $title, 'question' => $title, 'body' => $text, 'status' => 'ready', 'chunks_count' => 1, 'words' => 20]);
        KnowledgeChunk::query()->create(['workspace_id' => $test->ws->id, 'source_id' => $source->id, 'position' => 0, 'heading' => $title, 'text' => $text, 'search_text' => KnowledgeText::normalize($title.' '.$text), 'tokens' => 20]);

        return $source;
    });
}

it('dice con nombres qué leyó, qué buscó, qué consultó, qué procedimiento siguió, qué recordaba y qué le pidió el equipo', function () {
    Http::fake([
        'tienda.co/*' => fn (HttpRequest $request) => json_decode($request->body(), true)['command'] === 'order.status'
            ? Http::response(['ok' => true, 'data' => ['status' => 'processing', 'status_label' => 'En preparación', 'total' => '282000.00', 'currency' => 'COP']]) : Http::response(['ok' => false], 400),
        'erp.test/*' => Http::response(['estado' => 'GUIA-SECRETA-77']),
    ]);
    $source = basisSource($this, 'Envíos a otras ciudades', 'Llega a Cali en 3 días hábiles.');
    ($this->in)(function () {
        foreach (['Tenis rojos clásicos', 'Tenis rojos de tela'] as $i => $name) {
            Product::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => (string) (80 + $i), 'type' => 'simple', 'name' => $name, 'status' => 'publish', 'price' => '141000.00',
                'stock_status' => 'instock', 'permalink' => 'https://tienda.co/p/'.$i, 'content_hash' => bin2hex(random_bytes(16))]);
        }
        AgentAction::query()->create(['workspace_id' => $this->ws->id, 'key' => 'consultar_guia', 'name' => 'Estado del envío', 'kind' => 'read', 'when' => 'Cuando pregunte por su envío.', 'fields' => [],
            'request' => ['method' => 'GET', 'url' => 'https://erp.test/envios', 'headers' => []], 'auth_type' => 'none', 'response_fields' => [['path' => 'estado', 'label' => 'estado']], 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0]);
        $this->procedure = AgentProcedure::query()->create(['workspace_id' => $this->ws->id, 'key' => 'cambios', 'name' => 'Cambios', 'trigger' => 'Si pide un cambio', 'steps' => 'Pide la foto del producto.',
            'status' => 'active', 'origin' => 'own', 'reviewed' => true, 'position' => 1]);
        app(AgentConfig::class)->publish($this->ws, $this->owner->id);
        ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'facts' => [['text' => 'Calza 38', 'quote' => 'soy talla 38', 'at' => now()->toIso8601String()]]]);
        ConversationNote::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->conversation->id, 'user_id' => $this->owner->id, 'body' => 'Ofrécele el envío gratis', 'for_ai' => true]);
        FormSubmission::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'event_id' => (string) Str::uuid(), 'form_plugin' => 'wpforms', 'form_id' => '7', 'form_name' => 'Cotiza',
            'data' => [['key' => 'que', 'question' => '¿Qué necesitas?', 'answer' => 'RESPUESTA-DEL-FORMULARIO']]]);
    });
    FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'envío a Cali'])->callTool('search_knowledge', ['query' => 'parqueadero'])
        ->callTool('search_products', ['query' => 'tenis rojos', 'limit' => null])->callTool('search_products', ['query' => 'tenis rojos', 'limit' => null])
        ->callTool('get_order_status', ['order_number' => '#10683'])->callTool('action_consultar_guia', [])->callTool('open_procedure', ['key' => 'cambios'])
        ->reply('¡Claro! Llega en 3 días hábiles.');
    $turn = ($this->answer)('¿Hacen envíos a Cali? Quiero cambiar unos tenis rojos del pedido 10683');

    $seen = ($this->basis)($turn)->assertOk()->assertJsonPath('customer', '¿Hacen envíos a Cali? Quiero cambiar unos tenis rojos del pedido 10683')
        ->assertJsonPath('reply', '¡Claro! Llega en 3 días hábiles.')->assertJsonPath('fixed', false)->assertJsonPath('handoff_reason', null)->assertJsonPath('can_manage', true);
    expect($seen->json('items'))->toBe([
        ['kind' => 'source', 'name' => 'Envíos a otras ciudades', 'id' => $source->publicId()],
        ['kind' => 'not_found', 'name' => 'parqueadero'],
        ['kind' => 'search', 'name' => 'tenis rojos', 'count' => 2],
        ['kind' => 'order', 'name' => '10683'],
        ['kind' => 'system', 'name' => 'Estado del envío', 'state' => 'ok'],
        ['kind' => 'procedure', 'name' => 'Cambios', 'id' => $this->procedure->publicId()],
        ['kind' => 'team', 'name' => 'Ofrécele el envío gratis'],
        ['kind' => 'forms'],
    ])->and($seen->json('memory'))->toBe(['facts' => ['Calza 38'], 'forgotten' => 0])
        ->and($seen->json('base'))->toBe(['profile' => true, 'instructions' => false, 'rules' => 0]);

    // Nada de lo que contestaron las herramientas ni de cómo se llaman por dentro.
    expect($seen->getContent())->not->toContain('GUIA-SECRETA-77')->not->toContain('141000')->not->toContain('282000')->not->toContain('RESPUESTA-DEL-FORMULARIO')->not->toContain('search_products')
        ->not->toContain('consultar_guia')->not->toContain('tool_calls')->not->toContain('Pide la foto');
    // Va cifrado y lo que recordaba, como huella.
    $raw = (string) DB::table('ai_agent_turns')->where('id', $turn->id)->value('basis');
    expect($raw)->not->toContain('Envíos')->and(json_encode($turn->basis))->not->toContain('Calza 38');
});

it('quien atiende el chat pero no administra el agente ve lo mismo, sin enlaces', function () {
    basisSource($this, 'Envíos a otras ciudades', 'Llega a Cali en 3 días hábiles.');
    FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'envío a Cali'])->reply('Llega en 3 días hábiles.');
    $turn = ($this->answer)('¿Hacen envíos a Cali?');
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    ($this->in)(fn () => $this->conversation->forceFill(['assignee_id' => $agent->id])->save());

    ($this->basis)($turn, $agent)->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('items', [['kind' => 'source', 'name' => 'Envíos a otras ciudades']]);
});

it('una fuente que ya no existe lo dice, y lo que la IA olvidó de la persona no vuelve a aparecer', function () {
    $source = basisSource($this, 'Envíos a otras ciudades', 'Llega a Cali en 3 días hábiles.');
    ($this->in)(fn () => ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'facts' => [
        ['text' => 'Calza 38', 'quote' => 'soy talla 38', 'at' => now()->toIso8601String()], ['text' => 'Vive en Cali', 'quote' => 'es para Cali', 'at' => now()->toIso8601String()]]]));
    FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'envío a Cali'])->reply('Llega en 3 días hábiles.');
    $turn = ($this->answer)('¿Hacen envíos a Cali?');
    ($this->basis)($turn)->assertJsonPath('memory', ['facts' => ['Calza 38', 'Vive en Cali'], 'forgotten' => 0]);

    // La IA vuelve a ordenar lo que sabe y cambia las palabras: el dato es el mismo (lo respalda la misma frase).
    ($this->in)(fn () => ContactMemory::query()->firstOrFail()->forceFill(['facts' => [['text' => 'Es talla 38', 'quote' => 'Soy talla 38 ', 'at' => now()->toIso8601String()], ['text' => 'Vive en Cali', 'quote' => 'es para Cali', 'at' => now()->toIso8601String()]]])->save());
    $this->actingAs($this->owner)->deleteJson("{$this->api}/inbox/conversations/{$this->conversation->publicId()}/ai-memory", ['index' => 1])->assertOk();
    ($this->in)(fn () => $source->delete());

    $seen = ($this->basis)($turn)->assertOk()->assertJsonPath('memory', ['facts' => ['Es talla 38'], 'forgotten' => 1])->assertJsonPath('items', [['kind' => 'source', 'name' => 'Envíos a otras ciudades', 'gone' => true]]);
    expect($seen->getContent())->not->toContain('Vive en Cali');
});

it('una respuesta de antes de esta versión se arma con lo que ya guardaba', function () {
    $source = basisSource($this, 'Envíos a otras ciudades', 'Llega a Cali en 3 días hábiles.');
    $turn = ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->conversation->id, 'mode' => 'auto', 'status' => 'replied', 'tokens_in' => 900,
        'validation' => ['ok' => true, 'sources' => [['id' => $source->publicId(), 'title' => 'Envíos a otras ciudades']], 'procedures' => [['id' => 'apr_01JZZZZZZZZZZZZZZZZZZZZZZZ', 'key' => 'cambios', 'name' => 'Cambios']]],
        'tool_calls' => [
            ['name' => 'search_products', 'input' => ['query' => 'tenis rojos'], 'output' => json_encode(['found' => true, 'products' => [['name' => 'A'], ['name' => 'B'], ['name' => 'C']]]), 'error' => null],
            // Una lista larga se guardó cortada: se dice qué buscó, sin cuántos.
            ['name' => 'search_products', 'input' => ['query' => 'botas'], 'output' => '{"found":true,"products":[{"name":"Bota lar', 'error' => null],
            ['name' => 'get_order_status', 'input' => ['order_number' => '10683'], 'output' => null, 'error' => 'La tienda no respondió'],
            ['name' => 'algo_que_ya_no_existe', 'input' => [], 'output' => '{}', 'error' => null],
        ]]));

    ($this->basis)($turn)->assertOk()->assertJsonPath('base', null)->assertJsonPath('fixed', false)->assertJsonPath('items', [
        ['kind' => 'source', 'name' => 'Envíos a otras ciudades', 'id' => $source->publicId()],
        ['kind' => 'search', 'name' => 'tenis rojos', 'count' => 3],
        ['kind' => 'search', 'name' => 'botas'],
        ['kind' => 'order', 'name' => '10683', 'state' => 'failed'],
        ['kind' => 'procedure', 'name' => 'Cambios', 'gone' => true],
    ]);
});

it('si pasó el chat sin usar la IA, dice que es un mensaje fijo y por qué lo pasó', function () {
    ($this->in)(fn () => AgentSettings::current($this->ws->id)->forceFill(['handoff_rules' => ['keywords' => ['asesor']] + AgentSettings::defaultHandoff()])->save());
    $ai = FakeAiGateway::install()->reply('no se usa');
    $turn = ($this->answer)('Quiero hablar con un asesor');

    expect($turn->status)->toBe('handoff')->and($ai->requests)->toBe([]);
    ($this->basis)($turn)->assertOk()->assertJsonPath('fixed', true)->assertJsonPath('items', [])->assertJsonPath('base', null)->assertJsonPath('handoff_reason', 'keyword');
});
