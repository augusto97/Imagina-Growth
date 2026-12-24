<?php

use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Models\Lead;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * De dónde salen los renglones (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): se buscan en el catálogo y en los servicios de la agenda, o los
 * propone la IA con lo que la persona pidió en el chat. El precio nunca lo pone la IA: es el de hoy del catálogo o de la agenda, o queda en
 * blanco para que lo escriba una persona.
 */

beforeEach(fn () => sqtSetup($this));

it('busca en el catálogo y en los servicios sin importar tildes ni el orden, con el precio de hoy', function () {
    sqpProduct($this, 'Pintura blanca 1 galón', '72000', ['regular_price' => '85000', 'sale_price' => '72000', 'sku' => 'PB-1', 'purchases_30d' => 9]);
    sqpProduct($this, 'Pintura azul 1 galón', '90000', ['stock_status' => 'outofstock']);
    sqpProduct($this, 'Rodillo profesional', '30000');
    sqpProduct($this, 'Pintura vieja', '10000', ['status' => 'draft']);
    bookingService($this->ws, ['name' => 'Asesoría de pintura', 'price' => '120000']);

    $found = sqpCall($this, 'GET', 'items?q='.urlencode('galon pintura'))->assertOk()->json('data');
    expect(array_column($found, 'name'))->toBe(['Pintura blanca 1 galón', 'Pintura azul 1 galón'])
        ->and($found[0])->toMatchArray(['kind' => 'product', 'price' => '72000.00', 'was' => '85000.00', 'in_stock' => true, 'options' => false])->and($found[1]['in_stock'])->toBeFalse();
    $found = sqpCall($this, 'GET', 'items?q=PINTURA')->assertOk()->json('data');
    expect(array_column($found, 'kind'))->toBe(['service', 'product', 'product'])->and($found[0])->toMatchArray(['name' => 'Asesoría de pintura', 'price' => '120000.00']);
    // Por la referencia, y sin escribir nada: los servicios y lo que más se vende.
    expect(sqpCall($this, 'GET', 'items?q=pb-1')->json('data.*.name'))->toBe(['Pintura blanca 1 galón'])
        ->and(sqpCall($this, 'GET', 'items?q=')->json('data.*.name'))->toBe(['Asesoría de pintura', 'Soporte por horas', 'Pintura blanca 1 galón', 'Pintura azul 1 galón', 'Rodillo profesional'])
        ->and(sqpCall($this, 'GET', 'items?q=lavadora')->json('data'))->toBe([]);
});

it('de un producto con variaciones se elige cuál, cada una con su precio', function () {
    $shirt = sqpProduct($this, 'Camiseta deportiva', '40000', ['type' => 'variable', 'external_id' => '500']);
    sqpProduct($this, 'Camiseta deportiva - Roja, M', '42000', ['type' => 'variation', 'parent_external_id' => '500']);
    sqpProduct($this, 'Camiseta deportiva - Azul, L', '45000', ['type' => 'variation', 'parent_external_id' => '500', 'stock_status' => 'outofstock']);

    $found = sqpCall($this, 'GET', 'items?q=camiseta')->assertOk()->json('data');
    // Una variación no sale suelta en la búsqueda; el precio del padre es «desde» y no sirve para cobrar.
    expect($found)->toHaveCount(1)->and($found[0])->toMatchArray(['id' => $shirt->publicId(), 'options' => true, 'price' => null, 'from' => '40000.00']);
    $options = sqpCall($this, 'GET', 'items/'.$shirt->publicId().'/options')->assertOk()->json('data');
    expect(array_column($options, 'name'))->toBe(['Camiseta deportiva - Roja, M', 'Camiseta deportiva - Azul, L'])->and(array_column($options, 'option'))->toBe(['Roja, M', 'Azul, L'])
        ->and(array_column($options, 'price'))->toBe(['42000.00', '45000.00'])->and(array_column($options, 'in_stock'))->toBe([true, false]);
});

it('en una cotización en otra moneda no propone el precio de hoy: ese lo escribe una persona', function () {
    $paint = sqpProduct($this, 'Pintura blanca', '85000');
    $service = bookingService($this->ws, ['name' => 'Asesoría de pintura', 'price' => '120000']);
    $made = sqpMade($this, ['lines' => [['name' => 'Pintura blanca', 'quantity' => '1', 'price' => '85000', 'product_id' => $paint->publicId()], ['name' => 'Asesoría de pintura', 'quantity' => '1', 'price' => '120000', 'service_id' => $service->publicId()]]]);
    sqpIn($this, fn () => SalesQuote::query()->update(['currency' => 'USD']));

    expect(array_column(sqpCall($this, 'GET', 'items?q=pintura&currency=USD')->assertOk()->json('data'), 'price'))->toBe([null, null]);
    sqpCall($this, 'GET', $made['id'])->assertOk()->assertJsonPath('quote.currency', 'USD')
        ->assertJsonPath('quote.lines', [['now' => null, 'moved' => false, 'gone' => false], ['now' => null, 'moved' => false, 'gone' => false]]);
});

it('propone lo que la persona pidió en el chat: la IA dice qué y cuánto, y el precio sale del catálogo o de la agenda', function () {
    $paint = sqpProduct($this, 'Pintura blanca 1 galón', '85000');
    $service = bookingService($this->ws, ['name' => 'Asesoría de color', 'price' => '120000']);
    $chat = paidChat($this, $this->ana);
    sqpSays($this, $chat, 'in', 'Hola, soy Ana. Necesito 3 galones de pintura blanca y una asesoría de color. Mi correo es ana@example.com');
    sqpSays($this, $chat, 'out', 'Claro que sí. ¿También la mano de obra?');
    sqpSays($this, $chat, 'in', 'Sí, para dos paredes, son 24,5 m²');
    $ai = FakeAiGateway::install()->replyJson(sqpAsked('Pintura de la sala',
        ['nombre' => 'Pintura blanca', 'buscar' => 'pinturas blancas', 'cantidad' => 3, 'unidad' => 'galones'],
        ['nombre' => 'Asesoría de color', 'cantidad' => 1],
        ['nombre' => 'Mano de obra', 'cantidad' => 24.5, 'unidad' => 'm²', 'detalle' => 'Dos paredes'],
        ['nombre' => 'Instalación de cortinas', 'buscar' => 'cortina', 'cantidad' => 7],    // no lo pidió nadie
        ['nombre' => 'Asesoría de color', 'cantidad' => 9, 'detalle' => 'Por 90 minutos'], // repetida, con cifras que nadie dijo
    ));

    $answer = sqpCall($this, 'POST', 'propose', ['chat' => $chat->publicId()])->assertOk()->json();
    expect($answer['title'])->toBe('Pintura de la sala')->and($answer['from'])->toBe('chat')->and($answer['lines'])->toHaveCount(3)
        ->and($answer['lines'][0])->toMatchArray(['name' => 'Pintura blanca 1 galón', 'quantity' => '3.000', 'price' => '85000.00', 'source' => 'catalog', 'product_id' => $paint->publicId(), 'hint' => null])
        ->and($answer['lines'][1])->toMatchArray(['name' => 'Asesoría de color', 'quantity' => '1.000', 'price' => '120000.00', 'source' => 'service', 'service_id' => $service->publicId()])
        ->and($answer['lines'][2])->toMatchArray(['name' => 'Mano de obra', 'quantity' => '24.500', 'unit' => 'm²', 'detail' => 'Dos paredes', 'price' => null, 'source' => 'ai', 'hint' => 'missing']);
    // La IA no ve datos personales, y nada en lo que se le pide habla de precios.
    $prompt = json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($prompt)->not->toContain('ana@example.com')->not->toContain('soy Ana')->toContain('24,5')->and(json_encode($ai->requests[0]['request']->outputSchema))->not->toContain('precio');

    // Abrir otra vez el mismo chat no la vuelve a pagar, pero el precio es el de hoy. Con un mensaje nuevo sí se vuelve a leer.
    sqpIn($this, fn () => $paint->forceFill(['price' => '88000'])->save());
    sqpCall($this, 'POST', 'propose', ['chat' => $chat->publicId()])->assertOk()->assertJsonPath('lines.0.price', '88000.00');
    expect($ai->requests)->toHaveCount(1);
    sqpSays($this, $chat, 'in', 'Que sean 4 galones mejor');
    $ai->replyJson(sqpAsked('Pintura', ['nombre' => 'Pintura blanca', 'cantidad' => 4]));
    sqpCall($this, 'POST', 'propose', ['chat' => $chat->publicId()])->assertOk()->assertJsonPath('lines.0.quantity', '4.000');
});

it('una cantidad que nadie dijo queda en 1, y las palabras y las docenas también cuentan', function (string $said, float $ai, string $quantity) {
    $chat = paidChat($this, $this->ana);
    sqpSays($this, $chat, 'in', $said);
    FakeAiGateway::install()->replyJson(sqpAsked('', ['nombre' => 'Sillas', 'cantidad' => $ai]));
    sqpCall($this, 'POST', 'propose', ['chat' => $chat->publicId()])->assertOk()->assertJsonPath('lines.0.quantity', $quantity)->assertJsonPath('lines.0.name', 'Sillas');
})->with([
    'nadie la dijo' => ['Quiero unas sillas', 40, '1.000'],
    'en letras' => ['Quiero cuatro sillas', 4, '4.000'],
    'docenas' => ['Quiero dos docenas de sillas', 24, '24.000'],
    'miles' => ['Necesito 1.200 sillas', 1200, '1200.000'],
    'cero' => ['Quiero sillas', 0, '1.000'],
]);

it('si hay varios parecidos o hay que elegir una opción, lo dice en vez de poner un precio que no es', function () {
    sqpProduct($this, 'Silla de madera clásica', '180000', ['purchases_30d' => 5]);
    sqpProduct($this, 'Silla de madera para niños', '95000');
    sqpProduct($this, 'Camiseta deportiva', '40000', ['type' => 'variable', 'external_id' => '500']);
    sqpProduct($this, 'Camiseta deportiva - Roja, M', '42000', ['type' => 'variation', 'parent_external_id' => '500']);
    sqpProduct($this, 'Camiseta deportiva - Roja, L', '45000', ['type' => 'variation', 'parent_external_id' => '500']);
    sqpProduct($this, 'Mesa de centro', '300000');
    $chat = paidChat($this, $this->ana);
    sqpSays($this, $chat, 'in', 'Quiero 2 sillas de madera, una camiseta deportiva roja talla M, otra camiseta deportiva y una mesa de centro de vidrio templado');
    FakeAiGateway::install()->replyJson(sqpAsked('', ['nombre' => 'Silla de madera', 'cantidad' => 2], ['nombre' => 'Camiseta deportiva', 'detalle' => 'Roja, talla M'],
        ['nombre' => 'Camiseta deportiva', 'detalle' => 'Otra'], ['nombre' => 'Mesa de centro de vidrio templado']));

    $lines = sqpCall($this, 'POST', 'propose', ['chat' => $chat->publicId()])->assertOk()->json('lines');
    // La que más se vende, con aviso de que hay otra parecida.
    expect($lines[0])->toMatchArray(['name' => 'Silla de madera clásica', 'price' => '180000.00', 'hint' => 'similar', 'similar' => 1])
        ->and($lines[1])->toMatchArray(['name' => 'Camiseta deportiva - Roja, M', 'price' => '42000.00', 'hint' => null])
        ->and($lines[2])->toMatchArray(['name' => 'Camiseta deportiva', 'price' => null, 'hint' => 'options'])
        // No dice que la mesa que hay sea la que pidió: la deja en blanco y ofrece buscarla.
        ->and($lines[3])->toMatchArray(['name' => 'Mesa de centro de vidrio templado', 'price' => null, 'product_id' => null, 'hint' => 'missing', 'search' => 'Mesa de centro de vidrio templado']);
});

it('un pedido hecho desde el catálogo de WhatsApp entra tal cual, sin IA', function () {
    $paint = sqpProduct($this, 'Pintura blanca 1 galón', '85000', ['sku' => 'PB-1']);
    $chat = paidChat($this, $this->ana);
    sqpSays($this, $chat, 'in', '', ['type' => 'order', 'order' => ['items' => [['id' => 'PB-1', 'qty' => 3, 'price' => '79000.00', 'currency' => 'COP', 'name' => 'Pintura blanca 1 galón'], ['id' => 'NO-ESTA', 'qty' => 2]], 'total' => '237000.00', 'currency' => 'COP']]);
    $ai = FakeAiGateway::install();

    sqpCall($this, 'POST', 'propose', ['chat' => $chat->publicId()])->assertOk()->assertJsonPath('from', 'order')
        ->assertJsonPath('lines.0.product_id', $paint->publicId())->assertJsonPath('lines.0.price', '85000.00')->assertJsonPath('lines.0.quantity', '3.000')
        ->assertJsonPath('lines.1.name', 'NO-ESTA')->assertJsonPath('lines.1.price', null)->assertJsonPath('lines.1.hint', 'missing');
    expect($ai->requests)->toBe([]);
});

it('sin IA, sin cupo o sin chat, empieza con lo que dice el lead o en blanco, y nunca da error', function () {
    bookingService($this->ws, ['name' => 'Valoración inicial', 'price' => '90000']);
    $chat = paidChat($this, $this->ana);
    sqpSays($this, $chat, 'in', 'Quiero una valoración');
    $ai = FakeAiGateway::install()->failWith('budget');
    sqpCall($this, 'POST', 'propose', ['chat' => $chat->publicId()])->assertOk()->assertExactJson(['title' => null, 'from' => null, 'lines' => []]);
    $ai->enabled = false;
    sqpCall($this, 'POST', 'propose', ['chat' => $chat->publicId()])->assertOk()->assertExactJson(['title' => null, 'from' => null, 'lines' => []]);

    $luis = bookingContact($this->ws, ['first_name' => 'Luis']);
    sqpCall($this, 'POST', 'propose', ['contact' => $luis->publicId()])->assertOk()->assertExactJson(['title' => null, 'from' => null, 'lines' => []]);
    $lead = sqpCall($this, 'POST', '/leads', ['contact_id' => $luis->publicId(), 'service' => 'Valoración inicial'])->assertCreated()->json('id');
    expect(sqpIn($this, fn () => Lead::query()->count()))->toBe(1);
    sqpCall($this, 'POST', 'propose', ['lead' => $lead])->assertOk()->assertJsonPath('from', 'lead')->assertJsonPath('title', 'Valoración inicial')
        ->assertJsonPath('lines.0.name', 'Valoración inicial')->assertJsonPath('lines.0.price', '90000.00')->assertJsonPath('lines.0.source', 'service');
});
