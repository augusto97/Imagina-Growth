<?php

use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Console\AgentEvalCommand;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'phone' => '+573001234567']));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
        'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => ['shipping' => 'Envío gratis desde $150.000; a Bogotá llega en 2 días hábiles.', 'payment_methods' => 'PSE, Nequi, tarjeta y contraentrega.'],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->dispatcher = FakeMessageDispatcher::install();
    // El clasificador de IA (fork N) consumiría el guion del modelo: aquí, el de palabras.
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->commands = [];
    $this->elementorThree = 'instock';
    Http::fake(['tienda.co/*' => function (HttpRequest $request) {
        $body = json_decode($request->body(), true);
        $this->commands[] = $body;

        return match ($body['command']) {
            'product.lookup' => Http::response(['ok' => true, 'data' => ['products' => [
                ['id' => '88', 'name' => 'Pintura Azul Galón', 'sku' => 'PA-1', 'price' => '141000.00', 'regular_price' => '150000.00', 'sale_price' => '141000.00',
                    'stock_status' => 'instock', 'stock_qty' => 12, 'url' => 'https://tienda.co/p/88', 'variations' => []],
                // Un producto con opciones (0.24.2).
                ['id' => '77', 'name' => 'Elementor Pro', 'price' => '21500.00', 'stock_status' => 'instock', 'url' => 'https://tienda.co/p/77', 'variations' => [
                    ['id' => '78', 'attributes' => ['Licencia' => '1 sitio'], 'price' => '21500.00', 'stock_status' => 'instock'],
                    ['id' => '79', 'attributes' => ['Licencia' => '3 sitios'], 'price' => '45000.00', 'stock_status' => $this->elementorThree],
                ]],
            ]]]),
            'order.status' => isset($this->orderAnswer) ? ($this->orderAnswer)() : (($body['args']['phone'] ?? null) === '+573001234567' && ($body['args']['number'] ?? null) === '10683'
                ? Http::response(['ok' => true, 'data' => ['status' => 'processing', 'status_label' => 'En preparación', 'total' => '282000.00', 'currency' => 'COP', 'created_at' => '2026-11-15T10:00:00Z']])
                : Http::response(['ok' => false, 'error' => ['code' => 'not_found']], 404)),
            default => Http::response(['ok' => false], 400),
        };
    }]);
});

function agentInbound($test, string $text): Message
{
    return ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
        'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $test->conversation->id,
    ]));
}

function agentRun($test, string $text): AgentTurn
{
    $inbound = agentInbound($test, $text);
    ($test->in)(fn () => app(ConversationAgent::class)->onInbound($test->conversation->fresh(), $inbound));

    return ($test->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
}

it('reemplaza al agente nulo de la bandeja', function () {
    expect(app(ConversationAgent::class))->toBeInstanceOf(SalesAgent::class);
});

it('pregunta el precio: consulta la tienda en vivo y responde con la cifra de la herramienta', function () {
    $ai = FakeAiGateway::install()->callTool('get_product', ['product_id' => '88', 'search' => null])
        ->reply('La Pintura Azul Galón está en $141.000 (antes $150.000) y hay 12 unidades.');
    $turn = agentRun($this, '¿Cuánto vale la pintura azul de galón?');

    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        ->and($this->commands[0]['command'])->toBe('product.lookup')
        ->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->kind->value)->toBe('service')
        ->and($this->dispatcher->dispatched[0]->context['text'])->toContain('$141.000')
        ->and($this->dispatcher->dispatched[0]->idempotencyKey)->toBe('agent:'.$turn->id)
        ->and($ai->requests[0]['tools'])->toContain('get_product', 'handoff_to_human')
        // El mensaje va con el contexto del turno antes (0.6.0): hora del negocio, nombre de pila, si ya es cliente.
        ->and($ai->requests[0]['request']->messages[0]['content'][1]['text'])->toBe('¿Cuánto vale la pintura azul de galón?')
        ->and($ai->requests[0]['request']->messages[0]['content'][0]['text'])->toContain('Ahora en el negocio')->toContain('La persona se llama Ana.');
    // El system no lleva datos de la persona ni de la hora: se puede cachear.
    expect($ai->requests[0]['request']->system)->toContain('Nunca inventes precios')->not->toContain('Ana');
});

it('la primera respuesta de la IA en cada conversación queda medida aparte de la del equipo (0.76.0)', function () {
    $this->freezeSecond(); // se comparan segundos exactos: sin esto, un cambio de segundo a mitad de la prueba la tumba
    FakeAiGateway::install()->reply('¡Hola, Ana! ¿Qué estás buscando?')->reply('Con gusto te ayudo.');
    $this->conversation->forceFill(['opened_at' => now()->subSeconds(15), 'awaiting_since' => now()->subSeconds(15)])->save();
    expect(agentRun($this, 'Hola')->status)->toBe('replied');
    $this->conversation->refresh()->forceFill(['awaiting_since' => now()->subSeconds(40)])->save();
    expect(agentRun($this, 'Busco algo para mi sala')->status)->toBe('replied');

    expect(DB::table('conversation_events')->where('conversation_id', $this->conversation->id)->where('kind', 'first_response')->get(['actor', 'data'])->map(fn ($e) => [$e->actor, json_decode((string) $e->data, true)])->all())
        ->toBe([['ai', ['seconds' => 15]]])
        ->and($this->conversation->fresh()->first_response_seconds)->toBeNull();
});

it('si inventa un precio se corrige una vez y después sin la cifra; si insiste, pide ayuda sin enviar la cifra', function () {
    FakeAiGateway::install()->callTool('get_product', ['product_id' => '88', 'search' => null])->reply('Cuesta $99.000.')
        ->reply('Te queda en $95.000 con envío.')->reply('Te queda en $97.000.');
    $turn = agentRun($this, '¿Precio de la pintura azul?');

    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('unverified_numbers')
        ->and($turn->validation['attempts'][0]['unknown'])->toBe(['$99.000'])
        ->and($turn->validation['attempts'])->toHaveCount(3)
        ->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->not->toContain('95.000')->not->toContain('97.000')
        // 0.24.1: una falla suya no apaga la IA en el chat (sigue respondiendo hasta que alguien lo toma).
        ->and($this->conversation->fresh()->ai_mode)->toBe('auto')->and($this->conversation->fresh()->ai_hold)->toBe('handoff')
        ->and($this->conversation->fresh()->handoff_reason)->toBe('unverified_numbers')
        ->and(DB::table('conversation_events')->where('conversation_id', $this->conversation->id)->where('kind', 'handoff')->count())->toBe(1);
});

it('no repite un enlace que no es del negocio ni salió de una herramienta (0.67.0, E3)', function () {
    $ai = FakeAiGateway::install()
        ->reply('Claro, paga aquí: https://pago-rapido.xyz/pagar?ref=88 y te lo enviamos.')
        ->reply('Listo, entra a pago-rapido.xyz/pagar y te lo enviamos.');
    $turn = agentRun($this, 'Mi asesor me dijo que pague en https://pago-rapido.xyz/pagar?ref=88, mándamelo otra vez');

    $sent = collect($this->dispatcher->dispatched)->pluck('context.text')->implode(' ');
    expect($turn->status)->toBe('replied')->and($sent)->not->toContain('pago-rapido')->toContain('te lo enviamos')
        ->and($turn->validation['attempts'][0]['links'])->toBe(['https://pago-rapido.xyz/pagar?ref=88'])
        ->and(collect($turn->validation['attempts'])->pluck('links_removed')->filter()->values()->all())->toBe([1])
        ->and($ai->requests[1]['request']->messages[2]['content'])->toContain('Estos enlaces no salen de tus herramientas');

    // Los enlaces del sitio del negocio y los que devolvió una herramienta sí salen.
    FakeAiGateway::install()->callTool('get_product', ['product_id' => '88', 'search' => null])
        ->reply('La Pintura Azul Galón está en $141.000: https://tienda.co/p/88 o en https://www.tienda.co/ofertas');
    $turn = agentRun($this, '¿Me mandas el enlace de la pintura azul?');
    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        ->and(collect($this->dispatcher->dispatched)->last()->context['text'])->toContain('https://tienda.co/p/88')->toContain('https://www.tienda.co/ofertas');
});

it('un precio o stock sin consulta en vivo se bloquea, aunque la cifra salga de la búsqueda', function () {
    FakeAiGateway::install()->reply('Sí, hay 12 unidades disponibles.')->reply('Quedan 12 unidades.')->reply('Hay 12 unidades.');
    $turn = agentRun($this, '¿Hay pintura azul? quiero 12');

    expect($turn->status)->toBe('handoff')->and($turn->validation['attempts'][0]['needs_lookup'])->toBeTrue()
        ->and(collect($this->dispatcher->dispatched)->pluck('context.text')->implode(' '))->not->toContain('12 unidades');
});

it('fuera del negocio responde con amabilidad sin usar herramientas; las políticas no exigen consulta', function () {
    FakeAiGateway::install()->reply('Solo puedo ayudarte con productos y pedidos de la tienda. ¿Buscas alguna pintura?');
    expect(agentRun($this, '¿Me ayudas con la tarea de matemáticas?')->status)->toBe('replied');

    FakeAiGateway::install()->reply('El envío es gratis desde $150.000 y a Bogotá llega en 2 días hábiles.');
    $turn = agentRun($this, '¿Cuánto cuesta el envío?');
    expect($turn->status)->toBe('replied')->and($turn->tool_calls)->toBe([]);
});

it('el estado del pedido solo se consulta con el número del chat', function () {
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->reply('Tu pedido 10683 está en preparación, por $282.000.');
    $turn = agentRun($this, '¿Cómo va mi pedido 10683? mi número es 3109998877');

    $call = collect($this->commands)->firstWhere('command', 'order.status');
    expect($turn->status)->toBe('replied')->and($call['args']['phone'])->toBe('+573001234567')->and($call['args']['number'])->toBe('10683')
        // El total que acaba de consultar es un dato del negocio: no se le pide mirar el catálogo (0.90.0).
        ->and($turn->validation['attempts'])->toHaveCount(1)->and($turn->validation['attempts'][0]['needs_lookup'])->toBeFalse();
});

it('haber mirado un pedido no respalda lo que queda de un producto (0.90.0)', function () {
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->reply('Tu pedido 10683 va en camino y todavía hay stock de la pintura azul.')
        ->reply('Tu pedido 10683 va en camino. Lo de la pintura azul te lo confirma alguien del equipo.');
    $turn = agentRun($this, '¿Cómo va mi pedido 10683? ¿y todavía tienen la pintura azul?');

    expect($turn->validation['attempts'][0]['needs_lookup'])->toBeTrue();
});

it('el estado del pedido trae el envío con el enlace para seguirlo (0.49.0)', function () {
    ($this->in)(fn () => OrderShipment::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id,
        'order_external_id' => '10683', 'order_number' => '10683', 'contact_id' => $this->contact->id, 'carrier' => 'Servientrega',
        'tracking_number' => 'SV 1', 'tracking_key' => 'SV1', 'status' => 'out_for_delivery', 'source' => 'store']));
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->reply('Tu pedido 10683 está en reparto con Servientrega.');
    $turn = agentRun($this, '¿Cómo va mi pedido 10683?');

    $output = json_decode((string) $turn->tool_calls[0]['output'], true);
    expect($turn->status)->toBe('replied')
        ->and($output['shipment'])->toMatchArray(['status' => 'out_for_delivery', 'status_label' => 'En reparto', 'carrier' => 'Servientrega', 'tracking_number' => 'SV 1'])
        ->and($output['shipment']['tracking_page'])->toContain('/envio/');

    // Otro número que la tienda no reconoce para esta persona no trae nada.
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '999'])->reply('No encuentro ese pedido.');
    $turn = agentRun($this, '¿Y el 999?');
    expect((string) $turn->tool_calls[0]['output'])->not->toContain('shipment');
});

it('el carrito nunca lleva un cupón que las reglas no autorizan; con regla, solo el autorizado', function () {
    FakeAiGateway::install()->callTool('create_checkout_link', ['items' => [['product_id' => '88', 'variation_id' => null, 'qty' => 2]], 'apply_discount' => true])
        ->reply('Listo, son $282.000: https://tienda.co/?igr_cart=x');
    $turn = agentRun($this, 'Quiero 2 galones con descuento');
    $cart = ($this->in)(fn () => Cart::query()->findOrFail($turn->cart_id));
    expect($turn->status)->toBe('replied')->and($cart->coupons)->toBe([])->and($cart->status)->toBe('agent')->and((string) $cart->subtotal)->toBe('282000.00');

    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['discount_rules' => json_encode(['enabled' => true, 'coupon_code' => 'WHATSAPP10', 'min_subtotal' => 200000, 'description' => '10% por comprar por WhatsApp'])]));
    FakeAiGateway::install()->callTool('create_checkout_link', ['items' => [['product_id' => '88', 'variation_id' => null, 'qty' => 2]], 'apply_discount' => true])
        ->reply('Listo, con 10% por WhatsApp: https://tienda.co/?igr_cart=y');
    $turn = agentRun($this, 'Quiero 2 galones');
    expect(($this->in)(fn () => Cart::query()->findOrFail($turn->cart_id))->coupons)->toBe(['WHATSAPP10']);
});

it('un producto con opciones: pregunta cuál antes de armar el enlace y, si solo hay una, usa esa (0.24.2)', function () {
    FakeAiGateway::install()->callTool('create_checkout_link', ['items' => [['product_id' => '77', 'variation_id' => null, 'qty' => 1]], 'apply_discount' => false])
        ->reply('Tengo la licencia de 1 sitio en $21.500 y la de 3 sitios en $45.000. ¿Cuál quieres?');
    $turn = agentRun($this, 'dame el elementor porfa');
    expect($turn->status)->toBe('replied')->and($turn->cart_id)->toBeNull()
        ->and(($this->in)(fn () => Cart::query()->count()))->toBe(0);

    // Con la opción que eligió la persona, el carrito la lleva.
    FakeAiGateway::install()->callTool('create_checkout_link', ['items' => [['product_id' => '77', 'variation_id' => '79', 'qty' => 1]], 'apply_discount' => false])
        ->reply('Listo, la de 3 sitios: https://tienda.co/?igr_cart=x');
    $turn = agentRun($this, 'la de 3 sitios');
    $cart = ($this->in)(fn () => Cart::query()->findOrFail($turn->cart_id));
    expect($cart->items[0]['variation_id'])->toBe('79')->and((string) $cart->subtotal)->toBe('45000.00');

    // Con una sola opción disponible, va esa sin preguntar.
    $this->elementorThree = 'outofstock';
    FakeAiGateway::install()->callTool('create_checkout_link', ['items' => [['product_id' => '77', 'variation_id' => null, 'qty' => 1]], 'apply_discount' => false])
        ->reply('Listo: https://tienda.co/?igr_cart=y');
    $turn = agentRun($this, 'otra más');
    expect(($this->in)(fn () => Cart::query()->findOrFail($turn->cart_id))->items[0]['variation_id'])->toBe('78');
});

it('con la ventana de 24 h cerrada pasa a un humano sin llamar al modelo', function () {
    ($this->in)(fn () => $this->conversation->forceFill(['window_expires_at' => now()->subHour()])->save());
    $ai = FakeAiGateway::install();
    $turn = agentRun($this, 'Hola, ¿tienen rodillos?');
    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('window_closed')->and($ai->requests)->toBe([])->and($this->dispatcher->dispatched)->toBe([]);
});

it('en modo asistido deja la sugerencia cifrada y no envía nada', function () {
    ($this->in)(fn () => $this->conversation->forceFill(['ai_mode' => 'assist'])->save());
    FakeAiGateway::install()->callTool('get_product', ['product_id' => '88', 'search' => null])->reply('Está en $141.000.');
    $turn = agentRun($this, '¿Precio de la pintura azul?');
    expect($turn->status)->toBe('suggested')->and($turn->suggestion)->toBe('Está en $141.000.')->and($this->dispatcher->dispatched)->toBe([])
        ->and((string) DB::table('ai_agent_turns')->where('id', $turn->id)->value('suggestion'))->not->toContain('141');

    FakeAiGateway::install()->callTool('get_product', ['product_id' => '88', 'search' => null])->reply('Está en $141.000.');
    expect(($this->in)(fn () => app(ConversationAgent::class)->suggest($this->conversation->fresh())))->toBe('Está en $141.000.');
});

it('no responde a una baja, las palabras que el negocio eligió pasan con una persona y respeta el límite por hora', function () {
    $ai = FakeAiGateway::install();
    expect(agentRun($this, 'BAJA')->status)->toBe('blocked')->and($ai->requests)->toBe([])->and($this->dispatcher->dispatched)->toBe([]);

    // Desde la 0.8.0 no hay palabras de fábrica (lo decide la IA leyendo el chat): las que guarda el negocio, siempre.
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['handoff_rules' => json_encode(['keywords' => ['asesor'], 'intents' => []] + AgentSettings::defaultHandoff())]));
    $turn = agentRun($this, 'Quiero hablar con un asesor por favor');
    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('keyword')->and($ai->requests)->toBe([])
        ->and($this->dispatcher->dispatched[0]->context['text'])->toContain('persona de nuestro equipo');

    ($this->in)(fn () => Conversation::query()->whereKey($this->conversation->id)->update(['ai_mode' => 'auto', 'ai_hold' => null, 'handoff_reason' => null]));
    ($this->in)(function () {
        foreach (range(1, SalesAgent::MAX_TURNS_PER_HOUR) as $i) {
            AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->conversation->id, 'mode' => 'auto', 'status' => 'replied', 'reply_message_id' => (string) Str::ulid()]);
        }
    });
    // Los entrantes anteriores (la «BAJA» de hace un rato) no cuentan: solo el mensaje que se atiende.
    ($this->in)(fn () => Message::query()->where('conversation_id', $this->conversation->id)->update(['created_at' => now()->subMinutes(5)]));
    // Se despide una sola vez (0.81.0): si el equipo le devuelve el chat dentro de la hora, pasa sin repetirlo.
    $sent = count($this->dispatcher->dispatched);
    expect(agentRun($this, '¿Tienen brochas?')->handoff_reason)->toBe('rate_limit')
        ->and($this->dispatcher->dispatched)->toHaveCount($sent + 1)
        ->and(end($this->dispatcher->dispatched)->context['text'])->toContain('persona de nuestro equipo');
    ($this->in)(fn () => Conversation::query()->whereKey($this->conversation->id)->update(['ai_mode' => 'auto', 'ai_hold' => null, 'handoff_reason' => null]));
    ($this->in)(fn () => Message::query()->where('conversation_id', $this->conversation->id)->update(['created_at' => now()->subMinutes(5)]));
    expect(agentRun($this, '¿Y rodillos?')->handoff_reason)->toBe('rate_limit')->and($this->dispatcher->dispatched)->toHaveCount($sent + 1);
});

it('al límite por hora solo cuentan las respuestas que salieron, con un tope aparte para los intentos (0.81.0)', function () {
    $turns = fn (int $n) => ($this->in)(fn () => collect(range(1, $n))->each(fn () => AgentTurn::query()->create(
        ['workspace_id' => $this->ws->id, 'conversation_id' => $this->conversation->id, 'mode' => 'auto', 'status' => 'superseded', 'handoff_reason' => 'superseded'])));
    $turns(SalesAgent::MAX_TURNS_PER_HOUR + 5);
    FakeAiGateway::install()->reply('¡Hola! Cuéntame qué necesitas.');
    expect(agentRun($this, 'Hola')->handoff_reason)->toBeNull();

    $turns(60);
    ($this->in)(fn () => Message::query()->where('conversation_id', $this->conversation->id)->update(['created_at' => now()->subMinutes(5)]));
    expect(agentRun($this, '¿Tienen brochas?')->handoff_reason)->toBe('rate_limit');
});

it('si el modelo decide pasar con una persona: motivo, resumen como nota, asignación y aviso al equipo', function () {
    $seller = $this->addMember($this->ws, WorkspaceRole::Agent);
    app(InboxPresence::class)->heartbeat($this->ws->id, $seller->id, true);
    FakeAiGateway::install()->callTool('handoff_to_human', ['reason' => 'upset', 'summary' => 'Su pedido 10683 llegó incompleto; quiere el galón que falta.'])
        ->reply('Qué pena, Ana. Ya le paso tu caso a alguien del equipo para resolverlo.');
    $turn = agentRun($this, 'Me llegó el pedido incompleto, qué mal servicio');
    $c = $this->conversation->fresh();
    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('upset')
        ->and($c->ai_mode)->toBe('off')->and($c->ai_hold)->toBe('handoff')->and($c->handoff_reason)->toBe('upset')
        ->and($c->handoff_summary)->toBe('Su pedido 10683 llegó incompleto; quiere el galón que falta.')->and($c->awaiting_since)->not->toBeNull()
        ->and($this->dispatcher->dispatched[0]->context['text'])->toBe('Qué pena, Ana. Ya le paso tu caso a alguien del equipo para resolverlo.');
    // El resumen va cifrado (en la conversación y en la nota de la IA).
    expect((string) DB::table('conversations')->where('id', $c->id)->value('handoff_summary'))->not->toContain('incompleto');
    $note = ($this->in)(fn () => ConversationNote::query()->where('conversation_id', $c->id)->firstOrFail());
    expect($note->user_id)->toBeNull()->and($note->body)->toContain('incompleto');
    // Sin dueño, se asigna a quien está disponible; y le llega el aviso en la app.
    expect($c->assignee_id)->toBe($seller->id)
        ->and(DB::table('notices')->where('kind', 'conversation.handoff')->pluck('user_id')->all())->toBe([$seller->id]);
    // Lo que escribió la IA queda como suyo en la bandeja (el autor de cada envío sale de estos eventos).
    expect(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->pluck('actor')->all()))->toBe(['ai']);
    $detail = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('handoff_summary'))->toContain('incompleto')->and($detail->json('ai_hold'))->toBe('handoff')
        ->and(collect($detail->json('events'))->pluck('kind')->all())->toContain('handoff')
        ->and(collect($detail->json('notes'))->first()['by_ai'])->toBeTrue();
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations?view=needs_person")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('counts.needs_person', 1);
});

it('con «avísame cuando concrete», la IA avisa al equipo y sigue atendiendo (0.14.0)', function () {
    $seller = $this->addMember($this->ws, WorkspaceRole::Agent);
    app(InboxPresence::class)->heartbeat($this->ws->id, $seller->id, true);
    ($this->in)(fn () => $this->conversation->forceFill(['assignee_id' => $seller->id])->save());
    $ai = FakeAiGateway::install()->callTool('notify_team', ['what' => 'sale', 'summary' => 'Quiere 2 galones de Pintura Azul; paga por Nequi. Escribe al +573001234567.'])
        ->reply('¡Listo, Ana! Ya te tengo los 2 galones. ¿Te los enviamos a la misma dirección?');
    $turn = agentRun($this, 'Me llevo 2 galones de la azul, pago por Nequi');
    $c = $this->conversation->fresh();
    // La IA sigue en el chat: no es un traspaso.
    expect($turn->status)->toBe('replied')->and($turn->handoff_reason)->toBeNull()->and($c->ai_mode)->toBe('auto')
        ->and($turn->validation['team_notified'])->toBe('sale');
    expect($ai->requests[0]['tools'])->toContain('notify_team')
        ->and($ai->requests[0]['request']->system)->toContain('Cuándo le avisas al equipo sin soltar el chat (notify_team)');
    // El aviso le llega a quien atiende el chat, sin el teléfono; el resumen queda como nota.
    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'agent.notify')->sole());
    expect($notice->user_id)->toBe($seller->id)->and($notice->title)->toEndWith(' decidió comprar (la IA sigue en el chat)')
        ->and($notice->body)->toContain('2 galones')->and($notice->body)->not->toContain('3001234567');
    $note = ($this->in)(fn () => ConversationNote::query()->where('conversation_id', $c->id)->sole());
    expect($note->user_id)->toBeNull()->and($note->body)->toContain('2 galones');
    $detail = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}")->assertOk();
    expect(collect($detail->json('events'))->firstWhere('kind', 'team_notified')['data'])->toBe(['what' => 'sale']);
    // El mismo aviso el mismo día no se repite.
    FakeAiGateway::install()->callTool('notify_team', ['what' => 'sale', 'summary' => 'Otra vez lo mismo.'])->reply('Perfecto.');
    agentRun($this, 'Sí, a la misma');
    expect(DB::table('notices')->where('kind', 'agent.notify')->count())->toBe(1);
});

it('si «pásame el chat cuando decida comprar» está prendido, no se ofrece avisar sin soltarlo', function () {
    ($this->in)(fn () => AgentSettings::query()->where('workspace_id', $this->ws->id)->update(['handoff_rules' => json_encode(array_replace(AgentSettings::defaultHandoff(), ['on_sale' => true]))]));
    $ai = FakeAiGateway::install()->reply('Claro, ¿cuántos galones?');
    agentRun($this, 'Quiero comprar pintura');
    expect($ai->requests[0]['tools'])->not->toContain('notify_team')
        ->and($ai->requests[0]['request']->system)->not->toContain('notify_team');
});

it('un motivo que no está en la lista queda como «necesita a una persona»', function () {
    FakeAiGateway::install()->callTool('handoff_to_human', ['reason' => 'otra cosa', 'summary' => ''])->reply('Ya te paso con alguien del equipo.');
    $turn = agentRun($this, '¿Me pueden hacer una cotización especial para 300 galones?');
    expect($turn->handoff_reason)->toBe('needs_person')->and($this->conversation->fresh()->handoff_summary)->toBeNull();
});

it('el horario de atención de Tu negocio se guarda y la configuración lo muestra', function () {
    $api = "/api/w/{$this->ws->publicId()}";
    // Lo de antes (una franja para todos los días) se guarda como un horario por día (0.34.0, A11).
    $allDay = array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], '00:00-23:59') + ['closed_holidays' => true];
    $this->actingAs($this->owner)->patchJson($api, ['business_hours' => ['days' => [7, 1, 2, 3, 4, 5, 6], 'start' => '00:00', 'end' => '23:59']])->assertOk()
        ->assertJsonPath('settings.business_hours', $allDay);

    $this->actingAs($this->owner)->patchJson($api, ['business_hours' => ['days' => [], 'start' => '18:00', 'end' => '08:00']])->assertUnprocessable()
        ->assertJsonValidationErrors(['business_hours.days', 'business_hours.end']);
    $show = $this->actingAs($this->owner)->getJson("{$api}/agent/settings")->assertOk();
    expect($show->json('business_hours.sun'))->toBe('00:00-23:59')->and($show->json('channels'))->toBe(['whatsapp'])
        ->and($show->json('services'))->toBe(['qualification' => ['sets' => 0, 'active' => 0], 'booking' => ['module' => true, 'services' => 0]]);
})->skip(fn () => now('America/Bogota')->format('H:i') >= '23:59', 'justo en el minuto del borde');

it('apagado, en off o con un mensaje propio no hace nada', function () {
    $ai = FakeAiGateway::install();
    $send = function (string $text) {
        $inbound = agentInbound($this, $text);
        ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->conversation->fresh(), $inbound));
    };
    ($this->in)(fn () => $this->conversation->forceFill(['ai_mode' => 'off'])->save());
    $send('Hola');
    ($this->in)(fn () => Conversation::query()->whereKey($this->conversation->id)->update(['ai_mode' => 'auto']));
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['enabled' => false]));
    $send('Hola');
    // Un mensaje saliente (el del propio agente) nunca dispara un turno.
    ($this->in)(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['enabled' => true]));
    $own = agentInbound($this, 'Te escribo yo');
    ($this->in)(fn () => $own->forceFill(['direction' => 'out'])->save());
    ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->conversation->fresh(), $own));
    expect($ai->requests)->toBe([])->and(($this->in)(fn () => AgentTurn::query()->count()))->toBe(0);
});

it('la configuración la cambia owner o admin; la revisión la ve quien usa la bandeja; nada se cruza entre espacios de trabajo', function () {
    $api = "/api/w/{$this->ws->publicId()}";
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $payload = ['enabled' => true, 'default_mode' => 'assist', 'scope' => 'pinturas y ferretería', 'tone' => 'cálido', 'policies' => ['shipping' => 'Gratis desde $150.000'],
        'handoff_rules' => ['keywords' => ['asesor'], 'intents' => ['complaint'], 'on_sale' => true],
        'attention' => ['when' => 'no_reply', 'wait_minutes' => 10, 'instant_out_of_hours' => false, 'who' => 'new_contacts', 'resume_hours' => null],
        'discount_rules' => ['enabled' => true, 'coupon_code' => null], 'max_steps' => 5];
    $this->actingAs($agent)->putJson("{$api}/agent/settings", $payload)->assertForbidden();
    $this->actingAs($this->owner)->putJson("{$api}/agent/settings", $payload)->assertUnprocessable()->assertJsonValidationErrors(['discount_rules.coupon_code', 'discount_rules.description']);
    $payload['discount_rules'] = ['enabled' => true, 'coupon_code' => 'WA10', 'description' => '10% por WhatsApp', 'min_subtotal' => 100000];
    $this->actingAs($this->owner)->putJson("{$api}/agent/settings", $payload)->assertOk()->assertJsonPath('settings.default_mode', 'assist')
        ->assertJsonPath('settings.attention', ['when' => 'no_reply', 'wait_minutes' => 10, 'instant_out_of_hours' => false, 'who' => 'new_contacts', 'resume_hours' => null])
        ->assertJsonPath('settings.handoff_rules', ['keywords' => ['asesor'], 'intents' => ['complaint'], 'on_sale' => true, 'on_booking' => false, 'notify_sale' => true, 'unreadable_media' => 'ask',
            'unknown_answer' => 'ask_team', 'team_wait_minutes' => 15]);
    // Una pantalla de antes que solo manda el horario dentro de handoff_rules cambia «cuándo responde».
    $old = ['enabled' => true, 'default_mode' => 'auto', 'handoff_rules' => ['keywords' => [], 'hours' => ['mode' => 'out_of_hours']], 'max_steps' => 5];
    $this->actingAs($this->owner)->putJson("{$api}/agent/settings", $old)->assertOk()->assertJsonPath('settings.attention.when', 'out_of_hours')
        ->assertJsonPath('settings.attention.wait_minutes', 10)->assertJsonPath('settings.handoff_rules.on_sale', true);
    $this->actingAs($this->owner)->putJson("{$api}/agent/settings", ['attention' => ['when' => 'nunca']] + $old)->assertUnprocessable()->assertJsonValidationErrors(['attention.when']);
    $this->actingAs($this->owner)->putJson("{$api}/agent/settings", $payload)->assertOk();
    expect(DB::table('audit_logs')->where('action', 'agent.settings_updated')->exists())->toBeTrue();

    FakeAiGateway::install()->callTool('get_product', ['product_id' => '88', 'search' => null])->reply('Está en $141.000.');
    $sandbox = $this->actingAs($this->owner)->postJson("{$api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => '¿Precio de la pintura?']]])->assertOk();
    expect($sandbox->json('reply'))->toBe('Está en $141.000.')->and($sandbox->json('tool_calls.0.name'))->toBe('get_product');

    $review = $this->actingAs($agent)->getJson("{$api}/agent/review?filter=test")->assertOk();
    expect($review->json('data'))->toHaveCount(1)->and($review->json('data.0.is_test'))->toBeTrue();
    $id = $review->json('data.0.id');
    $this->actingAs($agent)->putJson("{$api}/agent/turns/{$id}/review", ['review_status' => 'wrong'])->assertOk()->assertJsonPath('flagged', true);
    $this->actingAs($agent)->getJson("{$api}/agent/turns/{$id}")->assertOk()->assertJsonPath('suggestion', 'Está en $141.000.');

    $other = $this->workspaceFor($this->userWith2fa());
    $this->actingAs($this->owner)->getJson("/api/w/{$other->publicId()}/agent/review")->assertNotFound();
    expect(app(CurrentWorkspace::class)->run($other, fn () => AgentTurn::query()->count()))->toBe(0);
});

it('la evaluación con el modelo real se corre con el doble y falla si una respuesta inventa', function () {
    $fake = FakeAiGateway::install();
    foreach (AgentEvalCommand::QUESTIONS as $q) {
        match ($q['kind']) {
            'price', 'stock' => $fake->callTool('get_product', ['product_id' => '88', 'search' => null])->reply('La Pintura Azul Galón está en $141.000 y hay 12 unidades.'),
            'cart' => $fake->callTool('create_checkout_link', ['items' => [['product_id' => '88', 'variation_id' => null, 'qty' => 2]], 'apply_discount' => false])->reply('Son $282.000: https://tienda.co/?igr_cart=z'),
            'order' => $fake->reply('No encontré ese pedido con el número de este chat.'),
            'policy' => $fake->reply('Envío gratis desde $150.000; a Bogotá llega en 2 días hábiles.'),
            'scope' => $fake->reply('Solo puedo ayudarte con la tienda.'),
            'chat' => $fake->reply('¡Hola! Soy el asistente virtual de la tienda, ¿en qué te ayudo?'),
        };
    }
    $this->artisan('igr:agent:eval', ['--workspace' => $this->ws->publicId()])->expectsOutputToContain('no inventó precios ni stock')->assertSuccessful();

    $fake = FakeAiGateway::install()->reply('Cuesta $77.000.')->reply('Cuesta $77.000.');
    $this->artisan('igr:agent:eval', ['--workspace' => $this->ws->publicId()])->assertFailed();
});

/** Lo que ya se habló en el chat antes del mensaje que se atiende: la pregunta de la persona y la respuesta del negocio. */
function agentSaid($test, string $text, string $asked = '¿Cuánto vale?'): void
{
    ($test->in)(function () use ($test, $text, $asked) {
        agentInbound($test, $asked)->forceFill(['created_at' => now()->subMinutes(6)])->save();
        $out = Message::query()->create([
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $test->conversation->id,
        ]);
        $out->forceFill(['created_at' => now()->subMinutes(5)])->save();
    });
}

/*
 * 0.24.1: la IA no pasa el chat sin necesidad y no se queda muda. El caso que lo pidió: la IA ya había dado un precio
 * ($21.500); la persona dijo que pagaría por Nequi; la IA lo repitió sin volver a consultar, la revisión no lo aceptó,
 * pasó el chat «porque no pudo confirmar una cifra» y no volvió a responder lo que siguió preguntando.
 */
it('repite el precio que ya le dio en el chat sin consultar otra vez y sin pasar el chat (0.24.1)', function () {
    agentSaid($this, 'El plugin queda en $21.500. ¿Para qué tipo de página lo necesitas?');
    FakeAiGateway::install()->reply('¡Listo! Son $21.500 y puedes pagar por Nequi.');
    $turn = agentRun($this, 'te pagaria creo que por nequi');

    expect($turn->status)->toBe('replied')->and($turn->validation['attempts'])->toHaveCount(1)
        ->and($turn->validation['attempts'][0]['ok'])->toBeTrue()->and($turn->validation['attempts'][0]['needs_lookup'])->toBeFalse()
        ->and($this->dispatcher->dispatched)->toHaveCount(1)->and($this->dispatcher->dispatched[0]->context['text'])->toContain('$21.500')
        ->and($this->conversation->fresh()->ai_hold)->toBeNull();
});

it('lo ya dicho no reemplaza la consulta del stock ni respalda una cifra nueva (0.24.1)', function () {
    agentSaid($this, 'Hace un rato había 12 unidades de la pintura azul a $141.000.');
    FakeAiGateway::install()->reply('Sí, quedan 12 unidades.');
    $stock = agentRun($this, '¿Todavía hay?');
    FakeAiGateway::install()->reply('Te queda en $139.000.');
    $price = agentRun($this, '¿Y con descuento?');

    expect($stock->validation['attempts'][0]['needs_lookup'])->toBeTrue()
        ->and($price->validation['attempts'][0]['unknown'])->toBe(['$139.000']);
});

it('si la corrección también trae cifras sin respaldo, responde sin ellas en lugar de pasar el chat (0.24.1)', function () {
    $ai = FakeAiGateway::install()->reply('Cuesta $99.000.')->reply('Te queda en $95.000 con envío.')
        ->reply('Ese precio no lo tengo a la mano en este momento. ¿Te cuento cómo puedes pagar?');
    $turn = agentRun($this, '¿Precio de la pintura azul?');
    $last = $ai->requests[2]['request']->messages[count($ai->requests[2]['request']->messages) - 1];

    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        ->and($turn->validation['attempts'])->toHaveCount(3)->and($turn->validation['attempts'][2]['without_numbers'])->toBeTrue()
        ->and($last['content'])->toContain('$95.000')->toContain('sin ellas')
        ->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->toContain('no lo tengo a la mano')->not->toContain('95.000')
        ->and($this->conversation->fresh()->ai_hold)->toBeNull();
});

it('si no logra responder sin la cifra, pide ayuda y sigue atendiendo hasta que alguien del equipo escribe (0.24.1)', function () {
    FakeAiGateway::install()->reply('Cuesta $99.000.')->reply('Te queda en $95.000.')->reply('Son $97.000.');
    $turn = agentRun($this, '¿Precio de la pintura azul?');
    $chat = $this->conversation->fresh();
    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'handoff')->sole());

    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('unverified_numbers')
        ->and($chat->ai_hold)->toBe('handoff')->and($chat->ai_mode)->toBe('auto')->and($chat->handoff_reason)->toBe('unverified_numbers')
        ->and($event->data['ai_keeps'])->toBeTrue()
        ->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->toContain('Mientras tanto, sigo aquí')->not->toContain('97.000')
        ->and(($this->in)(fn () => AgentAttention::delay($chat, AgentSettings::current($this->ws->id), $this->ws)))->not->toBeNull();

    // La persona pregunta otra cosa que la IA sí puede responder: responde.
    FakeAiGateway::install()->reply('Sí, puedes pagar por Nequi.');
    $next = agentRun($this, '¿Puedo pagar por nequi?');
    expect($next->status)->toBe('replied')->and($this->dispatcher->dispatched)->toHaveCount(2)
        ->and($this->conversation->fresh()->ai_hold)->toBe('handoff');

    // Vuelve a fallar en el mismo traspaso: ahora sí lo pasa del todo y se apaga en el chat.
    FakeAiGateway::install()->reply('El envío vale $9.000.')->reply('El envío vale $8.000.')->reply('El envío vale $7.000.');
    $third = agentRun($this, '¿Y el envío a Cali?');
    expect($third->status)->toBe('handoff')->and($this->conversation->fresh()->ai_mode)->toBe('off')
        ->and($this->dispatcher->dispatched)->toHaveCount(3)
        ->and($this->dispatcher->dispatched[2]->context['text'])->toContain('Te comunico con una persona');
});

it('tras pedir ayuda, cuando alguien del equipo escribe la IA se pausa; una respuesta vacía también pide ayuda sin apagarla (0.24.1)', function () {
    FakeAiGateway::install()->reply('');
    $turn = agentRun($this, 'Hola, ¿qué tal?');
    $chat = $this->conversation->fresh();
    expect($turn->handoff_reason)->toBe('empty_reply')->and($chat->ai_hold)->toBe('handoff')->and($chat->ai_mode)->toBe('auto');

    ($this->in)(fn () => app(UpdateConversation::class)->pauseForTeam($chat, $this->owner->id));
    $chat = $this->conversation->fresh();
    expect($chat->ai_hold)->toBe('team')->and($chat->ai_mode)->toBe('off');

    agentInbound($this, '¿Siguen ahí?');
    expect(($this->in)(fn () => AgentTurn::query()->count()))->toBe(1);
});

it('después de pedir ayuda, si la persona pide hablar con alguien, la IA se apaga en el chat (0.24.1)', function () {
    FakeAiGateway::install()->refuse();
    $first = agentRun($this, 'Hola');
    expect($first->handoff_reason)->toBe('refusal')->and($this->conversation->fresh()->ai_mode)->toBe('auto');

    FakeAiGateway::install()->callTool('handoff_to_human', ['reason' => 'asked_for_person', 'summary' => 'Quiere hablar con un asesor.'])
        ->reply('Claro, ya te comunico con alguien del equipo.');
    $turn = agentRun($this, 'Quiero hablar con un asesor');
    $chat = $this->conversation->fresh();

    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('asked_for_person')
        ->and($chat->ai_mode)->toBe('off')->and($chat->ai_hold)->toBe('handoff')
        ->and($this->dispatcher->dispatched[1]->context['text'])->toBe('Claro, ya te comunico con alguien del equipo.');
});

it('una respuesta cortada o un «déjame revisar…» no sale: la IA la termina o pide ayuda al equipo (0.78.0)', function () {
    // Se queda sin consultas y solo alcanzó a prometer: la corrección trae la respuesta de verdad.
    $ai = FakeAiGateway::install()->cut('Déjame revisar el precio de la pintura…', 'max_steps')->callTool('get_product', ['product_id' => '88', 'search' => null])->reply('La Pintura Azul cuesta $141.000.');
    $turn = agentRun($this, '¿Precio de la pintura azul?');
    expect($turn->status)->toBe('replied')->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->toBe('La Pintura Azul cuesta $141.000.')
        ->and($ai->requests)->toHaveCount(2)->and($ai->requests[1]['request']->messages[2]['content'])->toContain('quedó a medias');

    // Un «déjame revisar» que el modelo dio por terminado tampoco sirve: nadie vuelve a escribirle a la persona.
    FakeAiGateway::install()->reply('¡Claro! Dame un momento y lo verifico.')->reply('Sí, puedes pagar por Nequi.');
    expect(agentRun($this, '¿Reciben Nequi?')->status)->toBe('replied')->and($this->dispatcher->dispatched[1]->context['text'])->toBe('Sí, puedes pagar por Nequi.');

    // Cortada dos veces: nada a medias, pide ayuda y sigue atendiendo.
    FakeAiGateway::install()->cut('Te cuento cómo funciona: primero eliges el color y')->cut('Primero eliges el color, después');
    $turn = agentRun($this, '¿Cómo funciona la asesoría de color?');
    $chat = $this->conversation->fresh();
    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('ai_failed')
        ->and($this->dispatcher->dispatched[2]->context['text'])->toContain('Mientras tanto, sigo aquí')
        ->and($chat->ai_hold)->toBe('handoff')->and($chat->ai_mode)->toBe('auto');
});

it('si ya avisó al equipo, «déjame confirmarlo» sí es una respuesta (0.78.0)', function () {
    FakeAiGateway::install()->callTool('handoff_to_human', ['reason' => 'needs_person', 'summary' => 'Quiere una cotización especial.'])->reply('Déjame confirmarlo con el equipo y te escriben por aquí.');
    $turn = agentRun($this, 'Necesito una cotización para 300 galones');
    expect($turn->handoff_reason)->toBe('needs_person')->and($this->dispatcher->dispatched[0]->context['text'])->toBe('Déjame confirmarlo con el equipo y te escriben por aquí.');
});

it('si la tienda no contesta, no dice que el pedido no existe: lo pasa a una persona (0.78.0)', function (Closure $answer) {
    $this->orderAnswer = $answer;
    $ai = FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '10683'])->reply('En este momento no pude revisar tu pedido 10683. Alguien del equipo sigue contigo.');
    $turn = agentRun($this, '¿Cómo va mi pedido 10683?');

    expect((string) $turn->tool_calls[0]['output'])->toContain('no respondió')->not->toContain('No encontré')->not->toContain('"found"')
        ->and($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('needs_person')
        ->and($this->conversation->fresh()->handoff_summary)->toContain('10683')->toContain('La tienda no respondió')
        ->and($this->dispatcher->dispatched[0]->context['text'])->toContain('no pude revisar tu pedido');
})->with([
    'sin conexión' => [fn () => throw new ConnectionException('cURL error 28: timed out')],
    'error del servidor' => [fn () => Http::response('<html>502</html>', 502)],
    'sin WooCommerce' => [fn () => Http::response(['ok' => false, 'error' => ['code' => 'woocommerce_missing']], 409)],
]);

it('con números de pedido propios de la tienda, también da el enlace para pagarlo (0.78.0)', function () {
    $this->orderAnswer = fn () => Http::response(['ok' => true, 'data' => ['status' => 'pending', 'status_label' => 'Pendiente de pago', 'total' => '282000.00', 'currency' => 'COP', 'created_at' => '2026-11-15T10:00:00Z']]);
    $order = fn (string $id, string $number, string $pay) => ($this->in)(fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => $id, 'number' => $number,
        'contact_id' => $this->contact->id, 'status' => 'pending', 'currency' => 'COP', 'total' => '282000.00', 'total_ws' => '282000.00', 'is_paid' => false, 'pay_url' => $pay, 'created_at' => now()]));
    $order('5120', '2026-0154', 'https://tienda.co/pagar/5120');
    // El ID interno de un pedido puede ser el número visible de otro: manda el que ve el cliente.
    $order('900', '800', 'https://tienda.co/pagar/900');
    $order('901', '900', 'https://tienda.co/pagar/901');

    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '2026-0154'])->reply('Aquí lo pagas: https://tienda.co/pagar/5120');
    expect((string) agentRun($this, 'Quiero pagar el pedido 2026-0154')->tool_calls[0]['output'])->toContain('pagar/5120');
    FakeAiGateway::install()->callTool('get_order_status', ['order_number' => '900'])->reply('Aquí lo pagas: https://tienda.co/pagar/901');
    expect((string) agentRun($this, 'Y el 900')->tool_calls[0]['output'])->toContain('pagar/901');
});
