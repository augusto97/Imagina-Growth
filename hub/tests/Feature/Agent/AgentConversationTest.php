<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\PromptBuilder;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyStyle;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
 * Lote 0.6.0: el agente conversa como una persona y gasta menos. Instrucciones con la guía de cómo escribir y el
 * nombre del asesor; contexto del turno (hora, nombre de pila, si ya es cliente) fuera del system; el catálogo
 * sincronizado trae precio y disponibilidad (una consulta en lugar de dos); una respuesta que cuenta cómo funciona por
 * dentro o es muy larga se reescribe una vez; el formato es el del canal; «escribiendo…» en WhatsApp oficial; caché de
 * una hora para lo fijo y automática dentro del turno, y el costo de cada respuesta.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'ana maría', 'last_name' => 'Ruiz', 'phone' => '+573001234567',
        'orders_count' => 3, 'last_order_at' => now()->subDays(20)]));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $this->account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'persona_name' => 'Sofía', 'profile' => ['shipping' => 'Envío gratis desde $150.000.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    foreach ([['88', 'Elementor Pro (licencia anual)', 17000, null, 'instock'], ['89', 'Pintura Azul Galón', 141000, 150000, 'instock'], ['90', 'Rodillo Pro', 25000, null, 'outofstock']] as [$id, $name, $price, $regular, $stock]) {
        DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => $id,
            'type' => 'simple', 'name' => $name, 'price' => $price, 'regular_price' => $regular ?? $price, 'stock_status' => $stock, 'status' => 'publish', 'content_hash' => 'x',
            'permalink' => "https://tienda.co/p/{$id}"]);
    }
    $this->metaCalls = [];
    Http::fake([
        'graph.facebook.com/*' => function (HttpRequest $request) {
            $this->metaCalls[] = $request->data();

            return Http::response(['success' => true]);
        },
        'tienda.co/*' => Http::response(['ok' => false], 400),
    ]);
});

function conversationTurn($test, string $text, ?string $wamid = null): AgentTurn
{
    $inbound = ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => $wamid ?? 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
        'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $test->conversation->id,
    ]));
    ($test->in)(fn () => app(ConversationAgent::class)->onInbound($test->conversation->fresh(), $inbound));

    return ($test->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
}

it('las instrucciones dicen cómo escribir como una persona, con el nombre del asesor y sin datos del turno', function () {
    $settings = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    // Dentro del negocio, como en producción: el horario de las citas sale de sus tablas (0.84.0).
    $prompt = fn (Channel $channel, array $tools): string => ($this->in)(fn () => app(PromptBuilder::class)->system($this->ws, $settings, $channel, $tools));
    $system = $prompt(Channel::WhatsApp, ['search_products', 'get_product', 'handoff_to_human']);

    expect($system)->toContain('Te llamas Sofía')->toContain('Escribes como una persona del equipo')->toContain('catálogo en vivo')
        ->toContain('asistente virtual')->toContain('search_products trae nombre, precio y si hay disponibilidad')
        ->toContain('*un asterisco*')->toContain('Envío gratis desde $150.000')
        // Lo del turno (hora, nombre del cliente) no va aquí: el system queda igual y se cachea.
        ->not->toContain('Ana')->not->toContain('Ahora en el negocio')
        ->and($prompt(Channel::WhatsApp, ['search_products', 'get_product', 'handoff_to_human']))->toBe($system);

    $settings->persona_name = null;
    expect($prompt(Channel::Messenger, []))->toContain('del equipo de')->toContain('texto plano')->not->toContain('WhatsApp');
});

it('le da al modelo el contexto del turno junto al mensaje: hora del negocio, nombre de pila y si ya es cliente', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 21:30:00', 'UTC')); // 4:30 p. m. en Bogotá
    $this->conversation->forceFill(['window_expires_at' => now()->addHours(20)])->save();
    // La última compra, contada desde la hora simulada (con la hora real, después de las 21:30 UTC daba 19 días).
    ($this->in)(fn () => $this->contact->forceFill(['last_order_at' => now()->subDays(20)])->save());
    $ai = FakeAiGateway::install()->reply('¡Buenas tardes, Ana María! Claro, ¿en qué te ayudo?');
    $turn = conversationTurn($this, 'hola');

    $messages = $ai->requests[0]['request']->messages;
    $last = $messages[count($messages) - 1];
    expect($turn->status)->toBe('replied')->and($last['content'][1]['text'])->toBe('hola')
        ->and($last['content'][0]['text'])->toContain('martes 1 de diciembre, 4:30 pm (tarde)')->toContain('La persona se llama Ana.')
        ->toContain('Ya es cliente: 3 compras, la última hace 20 días')->toContain('Es el inicio de la conversación')
        // Solo el nombre de pila: ni el apellido ni el teléfono.
        ->not->toContain('Ruiz')->not->toContain('300');
});

it('el precio sale del catálogo sincronizado con una sola consulta y sin ir al sitio', function () {
    $ai = FakeAiGateway::install()->callTool('search_products', ['query' => 'licencia elementor anual', 'limit' => null])
        ->reply('Sí, Elementor Pro (licencia anual) está disponible y vale $17.000. ¿Te lo dejo listo?');
    $turn = conversationTurn($this, 'quiero elementor');

    $output = $turn->tool_calls[0]['output'];
    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        // Ninguna tenía las tres palabras: entra la que tiene alguna.
        ->and($output)->toContain('Elementor Pro')->toContain('"price":"17000"')->toContain('"availability":"disponible"')
        ->and($this->dispatcher->dispatched[0]->context['text'])->toContain('$17.000')
        ->and(collect(Http::recorded())->filter(fn ($pair) => str_contains((string) $pair[0]->url(), 'tienda.co'))->count())->toBe(0);
});

it('una respuesta que cuenta cómo funciona por dentro se reescribe una vez y sale la natural', function () {
    $ai = FakeAiGateway::install()->callTool('search_products', ['query' => 'elementor', 'limit' => null])
        ->reply('Revisé nuestro catálogo en vivo y la base de conocimiento: la licencia de **Elementor Pro (licencia anual)** cuesta $17.000.')
        ->reply('La licencia de **Elementor Pro** está en $17.000 por un año. ¿Te la dejo lista?');
    $turn = conversationTurn($this, '¿cuánto vale elementor?');

    expect($turn->status)->toBe('replied')->and($turn->validation['attempts'][0]['style'])->toContain('leak:catalogo en vivo', 'leak:base de conocimiento')
        ->and($turn->validation['style'])->toBe([])
        ->and(end($ai->requests)['request']->messages)->toHaveCount(3)
        ->and(end($ai->requests)['request']->messages[2]['content'])->toContain('sin mencionar cómo obtienes la información')
        // Formato de WhatsApp: un asterisco a cada lado.
        ->and($this->dispatcher->dispatched[0]->context['text'])->toBe('La licencia de *Elementor Pro* está en $17.000 por un año. ¿Te la dejo lista?');
});

it('si la reescritura inventa una cifra, se queda la primera respuesta, que estaba bien de cifras', function () {
    FakeAiGateway::install()->callTool('search_products', ['query' => 'elementor', 'limit' => null])
        ->reply('Según mi información, Elementor Pro está en $17.000.')
        ->reply('Elementor Pro está en $15.000.');
    $turn = conversationTurn($this, '¿precio de elementor?');

    expect($turn->status)->toBe('replied')->and($this->dispatcher->dispatched[0]->context['text'])->toBe('Según mi información, Elementor Pro está en $17.000.')
        ->and($turn->validation['style'])->toContain('leak:segun mi informacion');
});

it('da formato de cada canal y marca lo que suena a bot', function () {
    expect(ReplyStyle::format("## Precio\n**Elementor Pro**: [ver](https://tienda.co/p/88)\n\n\n* Un año", Channel::WhatsApp))
        ->toBe("Precio\n*Elementor Pro*: ver: https://tienda.co/p/88\n\n- Un año")
        ->and(ReplyStyle::format('El *Elementor Pro* y **la pintura**', Channel::Instagram))->toBe('El Elementor Pro y la pintura')
        ->and(ReplyStyle::issues('Tenemos herramientas y la ficha técnica del taladro.'))->toBe([])
        ->and(ReplyStyle::issues(str_repeat('Texto largo. ', 60)))->toBe(['long']);
});

it('muestra «escribiendo…» en WhatsApp oficial mientras prepara la respuesta automática', function () {
    FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');
    conversationTurn($this, 'hola', 'wamid.HBgM123');

    expect($this->metaCalls)->toHaveCount(1)
        ->and($this->metaCalls[0])->toBe(['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => 'wamid.HBgM123', 'typing_indicator' => ['type' => 'text']]);

    // En «asistir» la persona del equipo responde: no se marca leído ni se muestra nada.
    $this->conversation->forceFill(['ai_mode' => 'assist'])->save();
    FakeAiGateway::install()->reply('¡Hola!');
    conversationTurn($this, 'hola otra vez');
    expect($this->metaCalls)->toHaveCount(1);
});

it('guarda el nombre del asesor y la prueba dice cuánto tardó y, al administrador, cuánto costó', function () {
    $api = "/api/w/{$this->ws->publicId()}/agent";
    $this->actingAs($this->owner)->putJson("{$api}/settings", ['enabled' => true, 'default_mode' => 'assist', 'persona_name' => ' Camila ', 'max_steps' => 5])
        ->assertOk()->assertJsonPath('settings.persona_name', 'Camila');
    $this->actingAs($this->owner)->putJson("{$api}/settings", ['enabled' => true, 'default_mode' => 'assist', 'persona_name' => 'https://spam.co', 'max_steps' => 5])
        ->assertUnprocessable()->assertJsonValidationErrors(['persona_name']);

    FakeAiGateway::install()->reply('¡Hola! Soy Camila, ¿en qué te ayudo?');
    $res = $this->actingAs($this->owner)->postJson("{$api}/sandbox", ['messages' => [['role' => 'user', 'content' => 'hola']]])->assertOk();
    expect($res->json('status'))->toBe('suggested')->and($res->json('latency_ms'))->toBeInt()->and($res->json('usage'))->toBeNull();

    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->ws->users()->attach($admin->id, ['role' => WorkspaceRole::Admin->value]);
    FakeAiGateway::install()->reply('¡Hola!');
    $res = $this->actingAs($admin)->postJson("{$api}/sandbox", ['messages' => [['role' => 'user', 'content' => 'hola']]])->assertOk();
    expect($res->json('usage.tokens_in'))->toBe(100)->and($res->json('usage.cost_usd'))->toBeFloat();
});

it('lo fijo va en la caché una hora y la conversación del turno en la caché automática, con el costo de cada TTL', function () {
    config(['igr-ai.api_key' => 'sk-ant-prueba-larga-123', 'igr-ai.enabled' => true]);
    app()->forgetInstance(AiGateway::class);
    $http = new class implements ClientInterface
    {
        /** @var list<array<string, mixed>> */
        public array $bodies = [];

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->bodies[] = json_decode((string) $request->getBody(), true);

            return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_sequence' => null, 'stop_reason' => 'end_turn',
                'content' => [['type' => 'text', 'text' => '¡Hola!']],
                'usage' => ['input_tokens' => 50, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 8000,
                    'cache_creation' => ['ephemeral_1h_input_tokens' => 8000, 'ephemeral_5m_input_tokens' => 0]],
            ]));
        }
    };
    app()->instance('igr.ai.transporter', $http);
    $tool = new AiTool('get_product', 'Precio', ['type' => 'object', 'properties' => ['product_id' => ['type' => 'string']], 'required' => ['product_id'], 'additionalProperties' => false], fn () => []);

    $r = app(AiGateway::class)->withTools(AiRequest::ask($this->ws->id, 'sales_agent', 'Eres el asesor.', 'hola'), [$tool]);
    expect($http->bodies[0]['system'][0]['cache_control'])->toBe(['type' => 'ephemeral', 'ttl' => '1h'])
        ->and($http->bodies[0]['cache_control'])->toBe(['type' => 'ephemeral'])
        // 8.000 tokens escritos por una hora cuestan el doble de la entrada (US$4 por millón en Sonnet 5.5), no 1,25×.
        ->and($r->usage->costUsd)->toBe(AiMeter::cost('claude-sonnet-5-5', 50, 20, 0, 8000, 8000))
        ->and(AiMeter::cost('claude-sonnet-5-5', 0, 0, 0, 8000, 8000))->toBe(0.032)
        ->and(AiMeter::cost('claude-sonnet-5-5', 0, 0, 0, 8000))->toBe(0.02);

    // Sin herramientas (una pregunta suelta) no hay caché automática de la conversación: no hay vueltas que la lean.
    app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'weekly_analyst', 'Eres el analista.', 'Hola'));
    expect($http->bodies[1])->not->toHaveKey('cache_control')->and($http->bodies[1]['system'][0]['cache_control'])->toBe(['type' => 'ephemeral']);
});
