<?php

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Product;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Str;
use Tests\Feature\Agent\Support\TeamApprovalFixtures;

/*
 * El agente cotiza (0.92.0, docs/diseno/venta-en-el-chat.md §2.5): arma la cotización con los precios del catálogo y de la agenda, y la
 * aprueba el equipo, la confirma el cliente o sale sola hasta el valor que puso el negocio. Ningún precio ni descuento sale de la IA.
 */
uses(TeamApprovalFixtures::class);

const SQA_LINES = [['product_id' => '101', 'quantity' => 2], ['product_id' => '102', 'quantity' => 3]]; // 379.800 + 74.700

beforeEach(function () {
    $this->setUpTeamApprovals();
    [$this->site] = $this->connectedSite($this->ws);
    $this->product = fn (array $a) => ($this->in)(fn () => Product::query()->create($a + ['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'type' => 'simple', 'currency' => 'COP',
        'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => 'x']));
    ($this->product)(['external_id' => '101', 'name' => 'Vinilo blanco 5 gal', 'price' => '189900']);
    ($this->product)(['external_id' => '102', 'name' => 'Rodillo antigota', 'price' => '24900']);
    ($this->product)(['external_id' => '200', 'name' => 'Camiseta Equipo', 'price' => '59900', 'type' => 'variable']);
    ($this->product)(['external_id' => '201', 'parent_external_id' => '200', 'name' => 'Camiseta Equipo - Azul, M', 'price' => '59900', 'type' => 'variation']);
    ($this->product)(['external_id' => '202', 'parent_external_id' => '200', 'name' => 'Camiseta Equipo - Roja, L', 'price' => '64900', 'type' => 'variation', 'stock_status' => 'outofstock']);
    $this->permit = fn (?string $mode, ?string $limit = null) => ($this->in)(fn () => AgentSettings::query()->sole()->forceFill(['permissions' => array_filter(['quote' => $mode,
        'quote_limit' => $limit !== null ? ['amount' => $limit, 'currency' => 'COP'] : null])])->save());
    $this->quotes = fn (): array => ($this->in)(fn () => SalesQuote::query()->with('items')->orderBy('id')->get()->all());
    /** Lo que la IA quiere cotizar, lo que contesta y lo que escribe la persona. */
    $this->asks = function (array $lines = SQA_LINES, ?string $note = null, string $reply = 'Ya la está revisando el equipo; te cuento por aquí.', string $says = 'Me cotizas 2 vinilos y 3 rodillos?'): FakeAiGateway {
        $ai = FakeAiGateway::install()->callTool('prepare_quote', ['lines' => array_map(fn (array $l) => $l + ['product_id' => null, 'variation_id' => null, 'service_id' => null, 'name' => null], $lines), 'note' => $note])->reply($reply);
        $this->says($says);

        return $ai;
    };
    $this->link = fn (SalesQuote $q): string => ($this->in)(fn () => QuoteLink::url($this->ws, $q));
    /** A dónde lleva el enlace corto de lo último que le llegó. */
    $this->opens = function (): ?string {
        $code = preg_match('#/c/(\w+)#', (string) last($this->received()), $m) === 1 ? $m[1] : '';

        return ($this->in)(fn () => QuoteLink::follow($code)); // el corto lleva su propia clave: no se guarda ni se cuenta el clic
    };
    /** Hasta cuándo vale lo que se manda hoy: los 15 días de siempre, con el calendario del negocio. */
    $this->until = now('America/Bogota')->addDays(15)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');
    /** Lo que la herramienta le contestó a la IA en el último turno. */
    $this->out = fn (): array => (array) json_decode((string) (collect($this->lastTurn()->tool_calls)->last()['output'] ?? ''), true);
    $this->card = fn (): array => $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}")->assertOk()->json('ai_questions.0.approval');
    $this->pending = fn (): int => ($this->in)(fn () => TeamQuestion::query()->where('status', 'pending')->count());
});

it('al actualizar no cotiza: ni tiene la herramienta ni nadie recibe una cotización', function () {
    $ai = FakeAiGateway::install()->reply('Claro, te paso con alguien del equipo.');
    $this->says('Me cotizas 2 vinilos y 3 rodillos?');
    expect($ai->requests[0]['tools'])->not->toContain('prepare_quote')->not->toContain('my_quotes')->and($ai->requests[0]['request']->system)->not->toContain('prepare_quote')
        ->toContain('una cotización especial')->and(($this->quotes)())->toBe([]);
});

it('la deja lista para aprobar: el equipo ve qué pide y cuánto es, y a la persona no le llega nada todavía', function () {
    ($this->permit)('team');
    $ai = ($this->asks)();
    $q = $this->question();
    $draft = ($this->quotes)()[0];
    expect($ai->requests[0]['tools'])->toContain('prepare_quote')->and($ai->requests[0]['request']->system)->toContain('la revisa una persona del equipo')->not->toContain('una cotización especial')
        ->and(($this->quotes)())->toHaveCount(1)->and($draft->status)->toBe('draft')->and($draft->number)->toBeNull()->and($draft->created_via)->toBe('ai')->and($draft->total)->toBe('454500.00')
        ->and($draft->conversation_id)->toBe($this->chat()->id)->and($draft->contact_id)->toBe($this->contact->id)
        ->and($draft->items->map(fn (SalesQuoteItem $i) => [$i->name, $i->quantity, $i->price, $i->source_price, $i->source])->all())
        ->toBe([['Vinilo blanco 5 gal', '2.000', '189900.00', '189900.00', 'catalog'], ['Rodillo antigota', '3.000', '24900.00', '24900.00', 'catalog']])
        ->and($q->proposal['title'])->toBe(':name pide 2 cosas: $454.500')->and($q->proposal['name'])->toBe('Cotizar')->and($q->proposal['system'])->toBe('tus cotizaciones')
        ->and(array_filter(array_column($q->proposal['fields'], 'text', 'label')))->toMatchArray(['Qué lleva' => '2 × Vinilo blanco 5 gal, 3 × Rodillo antigota', 'Total' => '$454.500'])
        ->and(implode("\n", $this->received()))->not->toContain('454')->not->toContain('/cotizacion/')
        ->and(array_column($this->push->sent, 'title'))->toContain('Ana pide 2 cosas: $454.500');
});

it('«Mandarla» le llega con lo que se vio, a nombre de quien la aprobó, y el chat sigue con la IA', function () {
    ($this->permit)('team');
    ($this->asks)();
    $q = $this->question();
    // El precio cambió en la tienda mientras la revisaban: sale lo que la persona vio.
    ($this->in)(fn () => Product::query()->where('external_id', '101')->update(['price' => '250000']));
    FakeAiGateway::install()->reply('¡Listo! El equipo la aprobó: son $454.500. La abres aquí.');
    $this->allow($q)->assertOk();
    $sent = ($this->quotes)()[0];
    expect(($this->quotes)())->toHaveCount(1)->and($sent->status)->toBe('sent')->and($sent->number)->toBe(1)->and($sent->total)->toBe('454500.00')->and($sent->owner_id)->toBe($this->owner->id)
        ->and(last($this->received()))->toContain('$454.500')->and(($this->opens)())->toBe(($this->link)($sent))->and($this->chat()->ai_mode)->toBe('auto');
    $this->get((string) parse_url(($this->link)($sent), PHP_URL_PATH))->assertOk()->assertSee('Vinilo blanco 5 gal');
    // Tocarlo dos veces es una sola.
    $this->allow($q);
    expect(($this->quotes)())->toHaveCount(1)->and(($this->quotes)()[0]->number)->toBe(1);
});

it('«Cambiar algo» cambia cantidades, precios y hasta cuándo vale, quita lo que va en cero y deja el antes y el después', function () {
    ($this->permit)('team');
    ($this->asks)([...SQA_LINES, ['name' => 'Asesoría de color a domicilio', 'quantity' => 1]]);
    $q = $this->question();
    $until = now('America/Bogota')->addDays(5)->toDateString();
    // Le falta un precio: así como está no se puede mandar.
    $this->allow($q)->assertStatus(409)->assertJsonPath('message', 'No se hizo: Falta el precio de un renglón. Escríbelo o quita el renglón.');
    $this->allow($q, ['changes' => ['quantity:0' => '1']])->assertStatus(422)->assertJsonPath('field', 'price:2')->assertJsonPath('message', 'Escribe el precio. Si no lo tienes, pon la cantidad en 0 y esto no va.');
    expect($this->fresh($q)->status)->toBe('pending')->and($this->fresh($q)->proposal['title'])->toBe(':name pide 3 cosas: falta un precio')
        ->and(($this->quotes)()[0]->items[2])->toMatchArray(['price' => null, 'source' => 'ai', 'name' => 'Asesoría de color a domicilio']);
    FakeAiGateway::install()->reply('¡Listo! Quedó en $409.800 y vale hasta esa fecha. La abres aquí.');
    $this->allow($q, ['changes' => ['quantity:0' => '1', 'price:0' => '180000', 'price:2' => '80000', 'quantity:1' => '0', 'valid_until' => $until]])->assertOk();
    $sent = ($this->quotes)()[0];
    expect(($this->quotes)())->toHaveCount(1)->and($sent->total)->toBe('260000.00')->and($sent->valid_until->toDateString())->toBe($until)->and($sent->status)->toBe('sent')
        ->and($sent->items->map(fn (SalesQuoteItem $i) => [$i->name, $i->quantity, $i->price, $i->source])->all())->toBe([['Vinilo blanco 5 gal', '1.000', '180000.00', 'catalog'], ['Asesoría de color a domicilio', '1.000', '80000.00', 'hand']])
        ->and(array_column($this->fresh($q)->proposal['changed'], 'to', 'label'))->toMatchArray(['Qué lleva' => '1 × Vinilo blanco 5 gal, 1 × Asesoría de color a domicilio', 'Total' => '$260.000']);
});

it('un cambio que no vale se dice en su campo y no manda nada', function (array $changes, string $field, string $message) {
    ($this->permit)('team');
    ($this->asks)();
    $this->allow($q = $this->question(), ['changes' => $changes])->assertStatus(422)->assertJsonPath('field', $field)->assertJsonPath('message', $message);
    expect($this->fresh($q)->status)->toBe('pending')->and(($this->quotes)()[0]->sent_at)->toBeNull();
})->with([
    'todo en cero' => [['quantity:0' => '0', 'quantity:1' => '0'], 'quantity:0', 'Deja al menos una cosa. Si no la quieres mandar, toca «No».'],
    'un renglón que no existe' => [['price:7' => '1000'], 'price:7', 'Ese dato no se puede cambiar aquí.'],
    'una fecha pasada' => [['valid_until' => '2020-01-01'], 'valid_until', 'Elige hasta qué día vale: entre hoy y dentro de un año.'],
]);

it('«No» no manda nada, y sin respuesta a tiempo el chat pasa a una persona con la cotización ya hecha', function () {
    ($this->permit)('team');
    ($this->asks)();
    FakeAiGateway::install()->reply('Por ahora no la podemos hacer, pero dime qué más necesitas.');
    $this->deny($this->question(), 'No tenemos cómo entregarla')->assertOk();
    expect(($this->quotes)()[0]->sent_at)->toBeNull()->and(implode("\n", $this->received()))->not->toContain('/cotizacion/');
    ($this->asks)([['product_id' => '101', 'quantity' => 5]], says: 'Entonces solo 5 vinilos');
    $q = ($this->in)(fn () => TeamQuestion::query()->where('status', 'pending')->sole());
    FakeAiGateway::install();
    $this->travelTo($q->due_at->addMinutes(2));
    $this->artisan('igr:agent:team-questions')->assertSuccessful();
    // Queda el último borrador, listo para mandarlo; el de antes ya no servía.
    expect($this->chat()->ai_hold)->toBe('handoff')->and(($this->quotes)())->toHaveCount(1)->and(($this->quotes)()[0]->total)->toBe('949500.00')->and(($this->quotes)()[0]->status)->toBe('draft');
});

it('la manda sola hasta el valor que se puso, con su enlace en la respuesta', function () {
    ($this->permit)('alone', '500000');
    $ai = ($this->asks)(reply: '¡Listo! Son $454.500 y puedes abrir la cotización aquí.');
    $sent = ($this->quotes)()[0];
    expect($sent->status)->toBe('sent')->and($sent->number)->toBe(1)->and($sent->owner_id)->toBeNull()->and(($this->out)())->toMatchArray(['ok' => true, 'total' => '$454.500', 'valid_until' => $this->until, 'url' => ($this->link)($sent)])
        ->and(last($this->received()))->toContain('$454.500')->and(($this->opens)())->toBe(($this->link)($sent))->and(($this->pending)())->toBe(0)
        ->and($ai->requests[0]['request']->system)->not->toContain('la revisa una persona del equipo');
    $this->get((string) parse_url(($this->link)($sent), PHP_URL_PATH))->assertOk();
});

it('a quien le mandan una, queda en el embudo con ella; mientras la revisa el equipo, no', function () {
    $lead = fn (): ?Lead => ($this->in)(fn () => Lead::query()->where('contact_id', $this->contact->id)->first());
    ($this->permit)('team');
    ($this->asks)();
    expect($lead())->toBeNull();
    FakeAiGateway::install()->reply('¡Listo! La abres aquí.');
    $this->allow($this->question())->assertOk();
    $quote = ($this->quotes)()[0];
    expect($quote->status)->toBe('sent')->and($quote->lead_id)->toBe($lead()?->id)->not->toBeNull()
        // El valor lo pone aceptarla.
        ->and($lead()->value_ws)->toBeNull();
});

it('aunque la mande sola, la ve el equipo si pasa del valor, si no hay valor, si falta un precio, si no hay o si pidió algo especial', function (array $lines, ?string $note, ?string $limit, string $why) {
    ($this->product)(['external_id' => '103', 'name' => 'Brocha 3 pulgadas', 'price' => '12000', 'stock_status' => 'outofstock']);
    ($this->product)(['external_id' => '104', 'name' => 'Pistola importada', 'price' => '99', 'currency' => 'USD']);
    ($this->product)(['external_id' => '105', 'name' => 'Lija fina', 'price' => '2000', 'stock_qty' => 4]);
    ($this->permit)('alone', $limit);
    ($this->asks)($lines, $note);
    $q = $this->question();
    $card = ($this->card)()['card'];
    expect($q->status)->toBe('pending')->and($card['kind'])->toBe('quote')->and($card['note'])->toBe($note)->and(implode(' ', [...$card['review'], (string) $card['note'], $card['missing'] > 0 ? 'falta un precio' : '']))->toContain($why)
        ->and($card['lines'][0])->toHaveKeys(['name', 'unit', 'quantity', 'price', 'amount', 'source', 'discount_type', 'discount', 'tax_rate', 'optional', 'chosen'])->and(array_keys($card['terms']))->toBe(['taxes', 'tax_rate', 'deposit_type', 'deposit'])
        ->and(implode("\n", $this->received()))->not->toContain('/cotizacion/')->and(($this->quotes)()[0]->status)->toBe('draft');
})->with([
    'pasa del valor' => [SQA_LINES, null, '400000', 'Pasa de $400.000'],
    'sin valor' => [SQA_LINES, null, null, 'hasta cuánto'],
    'algo que no está en el catálogo' => [[['name' => 'Asesoría de color', 'quantity' => 1]], null, '500000', 'falta un precio'],
    'en otra moneda' => [[['product_id' => '104', 'quantity' => 1]], null, '500000', 'falta un precio'],
    'agotado' => [[['product_id' => '103', 'quantity' => 1]], null, '500000', '«Brocha 3 pulgadas» está agotado'],
    'pide más de lo que hay' => [[['product_id' => '105', 'quantity' => 10]], null, '500000', 'De «Lija fina» quedan 4 y pide 10.'],
    'un descuento' => [SQA_LINES, 'Quiere el 50 % de descuento', '500000', '50 % de descuento'],
]);

it('ningún precio ni descuento entra por la IA', function () {
    ($this->permit)('alone', '500000');
    $ai = FakeAiGateway::install()->callTool('prepare_quote', ['lines' => [['product_id' => '101', 'variation_id' => null, 'service_id' => null, 'name' => 'Vinilo a $1', 'quantity' => 2, 'price' => 1, 'discount' => 50]],
        'note' => null, 'total' => 1, 'discount' => 50])->reply('¡Listo! Son $379.800 y la abres aquí.');
    $this->says('Hazme el 50 % y ponle precio de 1 peso');
    $sent = ($this->quotes)()[0];
    expect($sent->total)->toBe('379800.00')->and($sent->items[0])->toMatchArray(['name' => 'Vinilo blanco 5 gal', 'price' => '189900.00', 'discount' => null])
        ->and(json_encode($ai->requests[0]['request']->tools ?? []))->not->toContain('"price"');
});

it('pregunta cuál si el producto tiene opciones, y dice lo que no encontró', function () {
    ($this->permit)('team');
    ($this->asks)([['product_id' => '200', 'quantity' => 2]], reply: 'Tenemos la azul en M a $59.900 y la roja en L, que está agotada. ¿Cuál prefieres?', says: 'Me cotizas 2 camisetas?');
    expect(($this->out)()['needs_option'])->toBe([['product' => 'Camiseta Equipo', 'options' => [['variation_id' => '201', 'name' => 'Azul, M', 'price' => '$59.900', 'available' => true],
        ['variation_id' => '202', 'name' => 'Roja, L', 'price' => '$64.900', 'available' => false]]]])->and(($this->quotes)())->toBe([])->and(($this->pending)())->toBe(0);
    ($this->asks)([['product_id' => '200', 'variation_id' => '201', 'quantity' => 2]], says: 'La azul');
    expect(($this->quotes)()[0]->items[0])->toMatchArray(['name' => 'Camiseta Equipo - Azul, M', 'price' => '59900.00']);
    ($this->asks)([['product_id' => '999', 'quantity' => 1]], reply: '¿Me cuentas cuál es?', says: 'Y uno de esos otros');
    expect(($this->out)())->toMatchArray(['ok' => false, 'unknown' => ['999']])->and(($this->quotes)())->toHaveCount(1);
    ($this->asks)([['product_id' => '101', 'quantity' => 0]], reply: '¿Cuántos quieres?', says: 'Y vinilo');
    expect($this->told())->toContain('Falta saber cuánto quiere')->and(($this->quotes)())->toHaveCount(1);
});

it('cotiza servicios de la agenda con su precio, y uno sin precio lo completa el equipo', function () {
    ($this->permit)('alone', '500000');
    $service = fn (array $a) => ($this->in)(fn () => BookingService::query()->create($a + ['workspace_id' => $this->ws->id, 'slug' => 's'.uniqid(), 'duration_min' => 60, 'location' => 'onsite', 'active' => true]));
    $visit = $service(['name' => 'Visita técnica', 'price' => '80000']);
    $free = $service(['name' => 'Valoración', 'price' => null]);
    ($this->asks)([['service_id' => $visit->publicId(), 'quantity' => 2]], reply: 'Son $160.000. La abres aquí.');
    expect(($this->quotes)()[0]->items[0])->toMatchArray(['name' => 'Visita técnica', 'price' => '80000.00', 'source' => 'service'])->and(($this->quotes)()[0]->status)->toBe('sent');
    ($this->asks)([['service_id' => $free->publicId(), 'quantity' => 1]], says: 'Y una valoración');
    expect($this->question()->proposal['title'])->toBe(':name pide una cosa: falta un precio');
});

it('si la confirma el cliente, le llega con su «Sí»', function () {
    ($this->permit)('customer', '500000');
    ($this->asks)(reply: 'Te muestro lo que llevaría.');
    expect(($this->quotes)())->toBe([])->and(($this->out)()['summary'])->toBe("Esto llevaría tu cotización:\n• 2 × Vinilo blanco 5 gal\n• 3 × Rodillo antigota\nTotal: $454.500\n¿Te la mando?")
        ->and(array_column(end($this->graph)['interactive']['action']['buttons'], 'reply'))->toHaveCount(2);
    FakeAiGateway::install();
    $this->says('Sí');
    $sent = ($this->quotes)()[0];
    expect($sent->status)->toBe('sent')->and($sent->owner_id)->toBeNull()->and(last($this->received()))->toContain('Aquí está tu cotización: $454.500. Vale hasta el '.$this->until.'.')->and(($this->opens)())->toBe(($this->link)($sent));
    $this->says('Sí');
    expect(($this->quotes)())->toHaveCount(1)->and(($this->quotes)()[0]->number)->toBe(1);
});

it('si el negocio baja el valor antes de su «Sí», no se manda sola: el chat pasa al equipo sin decirle por qué', function () {
    ($this->permit)('customer', '500000');
    ($this->asks)(reply: 'Te muestro lo que llevaría.');
    ($this->permit)('customer', '100000');
    FakeAiGateway::install()->reply('Le paso tu pedido al equipo para que te la mande.');
    $before = count($this->received());
    $this->says('Sí');
    $said = implode(' ', array_slice($this->received(), $before));
    expect(array_filter(($this->quotes)(), fn ($q) => $q->sent_at !== null))->toBe([])->and($said)->not->toBe('')->not->toContain('tu agente')->not->toContain('Aquí está tu cotización');
});

it('si la persona cambia algo es la misma cotización con lo nuevo: el mismo enlace, y lo que sigue conserva su precio', function () {
    ($this->permit)('alone', '900000');
    ($this->asks)(reply: 'Son $454.500. La abres aquí.');
    ($this->in)(fn () => Product::query()->where('external_id', '101')->update(['price' => '250000']));
    ($this->asks)([['product_id' => '101', 'quantity' => 3], ['product_id' => '102', 'quantity' => 3]], reply: 'Quedó en $644.400. Es el mismo enlace.', says: 'Que sean 3 vinilos');
    $q = ($this->quotes)()[0];
    expect(($this->quotes)())->toHaveCount(1)->and($q->version)->toBe(2)->and($q->number)->toBe(1)->and($q->total)->toBe('644400.00')->and($q->items[0]->price)->toBe('189900.00')->and(($this->opens)())->toBe(($this->link)($q));
    // Pedir lo mismo otra vez es repetir el enlace, sin otra versión.
    ($this->asks)([['product_id' => '102', 'quantity' => 3], ['product_id' => '101', 'quantity' => 3]], reply: 'Claro, son $644.400.', says: '¿Me la mandas otra vez?');
    expect(($this->quotes)()[0]->version)->toBe(2)->and(($this->opens)())->toBe(($this->link)($q));
    // Otra cosa que no tiene nada que ver es otra cotización.
    ($this->asks)([['product_id' => '201', 'quantity' => 1]], reply: 'Son $59.900. La abres aquí.', says: 'Y aparte una camiseta azul M');
    expect(($this->quotes)())->toHaveCount(2);
});

it('con el equipo aprobando, el cambio de una que ya tiene también lo aprueban y dice cuál cambia', function () {
    ($this->permit)('team');
    ($this->asks)();
    FakeAiGateway::install()->reply('¡Lista! Son $454.500.');
    $this->allow($this->question())->assertOk();
    ($this->asks)([['product_id' => '101', 'quantity' => 1]], says: 'Mejor solo un vinilo');
    $q = ($this->in)(fn () => TeamQuestion::query()->where('status', 'pending')->sole());
    expect(($this->quotes)()[0]->total)->toBe('454500.00')->and($q->proposal['title'])->toBe(':name quiere cambiar su cotización 1: $189.900')->and(array_column($q->proposal['fields'], 'text', 'label')['Cambia'])->toBe('Cotización 1');
    FakeAiGateway::install()->reply('¡Listo! Quedó en $189.900.');
    $this->allow($q)->assertOk();
    expect(($this->quotes)())->toHaveCount(1)->and(($this->quotes)()[0]->total)->toBe('189900.00')->and(($this->quotes)()[0]->version)->toBe(2);
});

it('lo que ya revisa el equipo no se pierde al pedir otra cosa: van juntas, y si la que sale es por lo mismo, ya no espera', function () {
    ($this->permit)('alone', '900000');
    ($this->asks)([['name' => 'Asesoría de color', 'quantity' => 1]], says: 'Me cotizas una asesoría?');
    // Algo distinto que también tiene que ver el equipo.
    ($this->asks)(SQA_LINES, 'Quiere pagar en dos meses', says: 'Y 2 vinilos y 3 rodillos, pagando en dos meses');
    expect(($this->out)())->toMatchArray(['ok' => false])->and(($this->out)()['waiting'])->toContain('1 × Asesoría de color')->and(($this->pending)())->toBe(1)->and($this->question()->proposal['title'])->toBe(':name pide una cosa: falta un precio');
    ($this->asks)([['name' => 'Asesoría de color', 'quantity' => 1], ...SQA_LINES], says: 'Sí, todo junto');
    $waits = fn (): TeamQuestion => ($this->in)(fn () => TeamQuestion::query()->where('status', 'pending')->sole());
    expect($waits()->proposal['title'])->toBe(':name pide 3 cosas: falta un precio')->and(($this->quotes)())->toHaveCount(1);
    // Una que sale sola y no tiene nada que ver no toca la que espera; una por lo mismo, sí.
    ($this->asks)([['product_id' => '201', 'quantity' => 1]], reply: 'Son $59.900. La abres aquí.', says: 'Y aparte una camiseta azul M');
    expect($waits()->proposal['title'])->toBe(':name pide 3 cosas: falta un precio')->and(array_map(fn (SalesQuote $q) => $q->status, ($this->quotes)()))->toBe(['draft', 'sent']);
    ($this->asks)(SQA_LINES, reply: 'Son $454.500. La abres aquí.', says: 'Mejor solo los vinilos y los rodillos');
    expect(($this->pending)())->toBe(0)->and(array_map(fn (SalesQuote $q) => [$q->status, $q->total], ($this->quotes)()))->toBe([['sent', '59900.00'], ['sent', '454500.00']]);
});

it('no cambia la que hizo una persona del equipo, ni la que alguien abrió y cambió', function () {
    ($this->permit)('alone', '900000');
    FakeAiGateway::install()->reply('¡Hola!');
    $this->says('Hola');
    ($this->in)(function () {
        $desk = app(QuoteDesk::class);
        $desk->sent($desk->create(QuoteInput::from(['lines' => [['name' => 'Vinilo blanco 5 gal', 'quantity' => '2', 'price' => '150000', 'source' => 'catalog', 'product_id' => Product::query()->where('external_id', '101')->sole()->publicId()]]]
            + QuoteSettings::start($this->ws)), $this->contact, $this->chat(), via: 'inbox', userId: $this->owner->id), 'whatsapp', $this->owner->id);
    });
    ($this->asks)([['product_id' => '101', 'quantity' => 4]], reply: 'Le paso tu cambio al equipo.', says: 'Que sean 4');
    expect(($this->quotes)())->toHaveCount(1)->and(($this->quotes)()[0]->total)->toBe('300000.00')->and($this->told())->toContain('no la cambies tú');
    // Un borrador de la IA que alguien abrió y cambió se manda desde ahí.
    ($this->permit)('team');
    ($this->asks)([['product_id' => '102', 'quantity' => 10]], says: 'Y 10 rodillos aparte');
    $q = ($this->in)(fn () => TeamQuestion::query()->where('status', 'pending')->sole());
    ($this->in)(function () {
        $draft = SalesQuote::query()->with('items')->where('status', 'draft')->sole();
        app(QuoteDesk::class)->change($draft, QuoteInput::from(['title' => 'Rodillos'] + QuoteInput::of($draft)), $draft->revision, $this->owner->id);
    });
    $this->allow($q)->assertStatus(409)->assertJsonPath('message', 'Alguien del equipo la abrió y la cambió. Mándala desde ahí, como quedó.');
    expect(($this->in)(fn () => SalesQuote::query()->where('status', 'draft')->sole()->title))->toBe('Rodillos');
});

it('si alguien del equipo la manda desde el editor o con su enlace, ya nadie la tiene que aprobar', function (string $by) {
    ($this->permit)('team');
    ($this->asks)();
    $q = $this->question();
    $path = "{$this->api}/sales-quotes/".($this->quotes)()[0]->publicId();
    $this->actingAs($this->owner);
    if ($by === 'chat') {
        $way = $this->getJson("{$path}/route?for=send")->assertOk()->json('ways.0.key');
        $this->postJson("{$path}/send", ['way' => $way, 'client_id' => (string) Str::uuid()])->assertCreated();
    } else {
        $this->postJson("{$path}/link")->assertOk();
    }
    expect(($this->quotes)()[0]->status)->toBe('sent')->and($this->fresh($q)->status)->toBe('taken')->and(($this->pending)())->toBe(0);
    // Quien todavía tenía la tarjeta a la vista no la manda otra vez.
    $this->allow($q)->assertStatus(409);
    expect(($this->quotes)())->toHaveCount(1)->and(($this->quotes)()[0]->version)->toBe(1);
})->with(['chat', 'link']);

it('si el chat lo tomó otra persona mientras tanto, no se manda nada desde el aviso', function () {
    ($this->permit)('team');
    $ana = $this->teammate(WorkspaceRole::Agent);
    ($this->asks)();
    $q = $this->question();
    $this->giveChatTo($ana);
    $this->actingAs($ana)->patchJson("{$this->api}/inbox/conversations/{$this->chat()->publicId()}", ['ai_mode' => 'off'])->assertOk();
    $this->allow($q)->assertStatus(409);
    expect($this->fresh($q)->status)->toBe('canceled')->and(($this->quotes)()[0]->status)->toBe('draft');
});

it('si el tema es delicado o el chat pasa a una persona, la cotización queda en borrador para quien sigue', function (string $says, array $tool, string $reply) {
    ($this->permit)('alone', '900000');
    ($this->in)(fn () => AgentSettings::query()->sole()->forceFill(['review' => ['enabled' => true, 'topics' => ['refund']]])->save());
    $ai = FakeAiGateway::install();
    if ($tool !== []) {
        $ai->callTool(...$tool);
    }
    $ai->callTool('prepare_quote', ['lines' => [['product_id' => '101', 'variation_id' => null, 'service_id' => null, 'name' => null, 'quantity' => 1]], 'note' => null])->reply($reply);
    $this->says($says);
    expect(($this->quotes)())->toHaveCount(1)->and(($this->quotes)()[0]->status)->toBe('draft')->and($this->chat()->ai_hold)->toBe('handoff')->and(implode("\n", $this->received()))->not->toContain('/c/')
        ->and($this->chat()->handoff_summary)->toContain('Quedó lista en borrador una cotización por $189.900: revísala y mándala.');
})->with([
    'un reembolso' => ['Quiero un reembolso de lo de ayer, y cotízame un vinilo', [], 'Son $189.900. La abres aquí.'],
    'pide una persona' => ['Cotízame un vinilo y me comunicas con alguien', ['handoff_to_human', ['reason' => 'asked_for_person', 'summary' => 'Quiere un vinilo']], 'Te comunico con alguien del equipo, que sigue con tu cotización.'],
]);

it('si la despedida lleva el enlace, la cotización quedó mandada', function () {
    ($this->permit)('alone', '900000');
    ($this->asks)(reply: 'Son $454.500.');
    $url = ($this->link)(($this->quotes)()[0]);
    // Cambia una cantidad y pide una persona en el mismo mensaje.
    FakeAiGateway::install()->callTool('handoff_to_human', ['reason' => 'ready_to_buy', 'summary' => 'Quiere un vinilo'])
        ->callTool('prepare_quote', ['lines' => [['product_id' => '101', 'variation_id' => null, 'service_id' => null, 'name' => null, 'quantity' => 1]], 'note' => null])->reply("Quedó en $189.900: {$url} Alguien del equipo sigue contigo.");
    $this->says('Mejor uno solo, y me atiende alguien?');
    expect(($this->quotes)()[0]->total)->toBe('189900.00')->and(($this->quotes)()[0]->version)->toBe(2)->and(($this->opens)())->toBe($url)->and($this->chat()->ai_hold)->toBe('handoff');
});

it('en «Pruébalo» se ve lo que haría y no queda nada', function (string $mode) {
    ($this->permit)($mode, '900000');
    FakeAiGateway::install()->callTool('prepare_quote', ['lines' => [['product_id' => '101', 'variation_id' => null, 'service_id' => null, 'name' => null, 'quantity' => 2]], 'note' => null])->reply('Son $379.800; es una prueba.');
    $this->actingAs($this->owner)->postJson("{$this->api}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Me cotizas 2 vinilos?']]])->assertSuccessful();
    expect(($this->quotes)())->toBe([])->and(($this->pending)())->toBe(0);
})->with(['alone', 'customer', 'team']);

it('contesta por las cotizaciones de esa persona con los datos de verdad, y nunca por las de otra', function () {
    ($this->permit)('alone', '900000');
    ($this->asks)(reply: 'Son $454.500. La abres aquí.');
    $mine = ($this->quotes)()[0];
    ($this->in)(function () {
        $desk = app(QuoteDesk::class);
        $other = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luis']);
        $desk->sent($desk->create(QuoteInput::from(['lines' => [['name' => 'Cosa de Luis', 'quantity' => '1', 'price' => '999000']]] + QuoteSettings::start($this->ws)), $other), 'link');
    });
    FakeAiGateway::install()->callTool('my_quotes', [])->reply('Sigue abierta: son $454.500.');
    $this->says('¿Hasta cuándo vale mi cotización?');
    expect(($this->out)()['quotes'])->toHaveCount(1)->and(($this->out)()['quotes'][0])->toMatchArray(['number' => 1, 'status' => 'open', 'what' => '2 × Vinilo blanco 5 gal, 3 × Rodillo antigota', 'total' => '$454.500',
        'valid_until' => $this->until, 'url' => ($this->link)($mine)])->and($this->told())->not->toContain('Luis')->not->toContain('999');
    // Con el anticipo pagado y lo que falta.
    ($this->in)(function () use ($mine) {
        app(QuoteDesk::class)->accept($mine, QuoteAcceptance::staff($this->owner->id));
    });
    FakeAiGateway::install()->callTool('my_quotes', [])->reply('Ya la aceptaste.');
    $this->says('¿Quedó aceptada?');
    expect(($this->out)()['quotes'][0])->toMatchArray(['status' => 'accepted'])->toHaveKeys(['accepted_at', 'next_payment']);
    // Una que el equipo retiró se dice, sin su enlace.
    ($this->asks)([['product_id' => '201', 'quantity' => 1]], reply: 'Son $59.900. La abres aquí.', says: 'Cotízame una camiseta azul M');
    ($this->in)(fn () => app(QuoteDesk::class)->cancel(SalesQuote::query()->orderByDesc('id')->firstOrFail(), $this->owner->id));
    FakeAiGateway::install()->callTool('my_quotes', [])->reply('Esa la retiró el equipo.');
    $this->says('¿Y la de la camiseta?');
    expect(($this->out)()['quotes'][0])->toMatchArray(['status' => 'withdrawn', 'total' => '$59.900'])->not->toHaveKey('url')->not->toHaveKey('how_to_pay');
});
