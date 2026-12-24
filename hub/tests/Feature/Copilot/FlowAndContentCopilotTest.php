<?php

use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Copilot\ContentWriter;
use App\Domain\Intelligence\Ai\Copilot\Models\AiDraft;
use App\Domain\Intelligence\Ai\Copilot\Support\WhatsAppTemplateRules;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Templates\Models\Template;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Campaigns\CampaignFixtures;

uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
});

/** Flujo de recuperación como lo devuelve el modelo. */
function copilotFlowProposal(array $graph = [], array $overrides = []): array
{
    $graph = $graph ?: [
        'nodes' => [
            ['id' => 'trigger', 'type' => 'trigger', 'config' => []],
            ['id' => 'w1', 'type' => 'wait', 'config' => ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'days']]],
            ['id' => 'split', 'type' => 'channel_split', 'config' => ['channels' => ['whatsapp', 'email']]],
            ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_winback_coupon', 'kind' => 'marketing']],
            ['id' => 'em', 'type' => 'send_email', 'config' => ['template_key' => 'winback_1', 'kind' => 'marketing']],
        ],
        'edges' => [['from' => 'trigger', 'to' => 'w1'], ['from' => 'w1', 'to' => 'split'], ['from' => 'split', 'to' => 'wa', 'branch' => 'whatsapp'], ['from' => 'split', 'to' => 'em', 'branch' => 'email']],
    ];

    return $overrides + [
        'name' => 'Recuperar a quienes no compran',
        'description' => 'Clientes en riesgo: WhatsApp o correo un día después.',
        'trigger_json' => json_encode(['type' => 'segment', 'system_key' => 'rfm_at_risk', 'on' => 'entered']),
        'goal_event' => 'order.paid', 'reentry_mode' => 'every_days', 'reentry_days' => 90,
        'graph_json' => json_encode($graph),
    ];
}

it('propone un flujo válido y aplicarlo crea un borrador (nunca activo) con las plantillas de correo instaladas', function () {
    FakeAiGateway::install()->replyJson(copilotFlowProposal());
    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/flows", ['prompt' => 'Un flujo para recuperar clientes que no compran hace 60 días con WhatsApp y correo'])->assertCreated();
    $p = $res->json('proposal');
    expect($p['trigger'])->toMatchArray(['type' => 'segment', 'on' => 'entered'])->and($p['goal']['event'])->toBe('order.paid')
        ->and($p['pending_whatsapp'])->toBe(['wa'])->and(implode(' ', $p['warnings']))->toContain('plantilla aprobada de WhatsApp')
        ->and(array_column($p['steps'], 'label'))->toContain('Espera 1 día')
        ->and($p['graph']['nodes'][1]['position'])->toHaveKeys(['x', 'y']);

    $applied = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/drafts/{$res->json('id')}/apply")->assertOk();
    $this->inWs(function () use ($applied) {
        $flow = Flow::findByPublicId($applied->json('applied.0.id'));
        expect($flow->status)->toBe(Flow::DRAFT)->and($flow->name)->toBe('Recuperar a quienes no compran')
            ->and(Template::query()->where('library_key', 'winback_1')->exists())->toBeTrue();
    });
    expect($applied->json('applied.0.issues'))->toHaveKey('wa');
});

it('un grafo inválido se corrige una vez; si sigue inválido, error claro', function () {
    $loop = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'a', 'type' => 'tag', 'config' => ['add' => ['x']]], ['id' => 'b', 'type' => 'tag', 'config' => ['add' => ['y']]]],
        'edges' => [['from' => 'trigger', 'to' => 'a'], ['from' => 'a', 'to' => 'b'], ['from' => 'b', 'to' => 'a']]];
    $ai = FakeAiGateway::install()->replyJson(copilotFlowProposal($loop))->replyJson(copilotFlowProposal());
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/flows", ['prompt' => 'Un flujo para clientes en riesgo con WhatsApp y correo'])->assertCreated();
    expect($ai->requests[1]['request']->messages[2]['content'])->toContain('se repite sin ninguna espera');

    FakeAiGateway::install()->replyJson(copilotFlowProposal($loop, ['trigger_json' => '{"type":"telepatia"}']))->replyJson(copilotFlowProposal($loop));
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/flows", ['prompt' => 'Un flujo para clientes en riesgo con WhatsApp y correo'])
        ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'armar una automatización'));
    expect($this->inWs(fn () => Flow::query()->count()))->toBe(0);
});

it('«cuando pidan que les devuelvan el dinero…» empieza con lo que dice el cliente, y también puede preguntarlo en una condición (0.93.0)', function () {
    $graph = ['nodes' => [
        ['id' => 'trigger', 'type' => 'trigger', 'config' => []],
        ['id' => 'c', 'type' => 'condition', 'config' => ['mode' => 'says', 'phrase' => 'dice que el producto llegó roto']],
        ['id' => 'a', 'type' => 'tag', 'config' => ['add' => ['roto']]], ['id' => 'b', 'type' => 'tag', 'config' => ['add' => ['devolución']]],
    ], 'edges' => [['from' => 'trigger', 'to' => 'c'], ['from' => 'c', 'to' => 'a', 'branch' => 'yes'], ['from' => 'c', 'to' => 'b', 'branch' => 'no']]];
    $ai = FakeAiGateway::install()->replyJson(copilotFlowProposal($graph, ['trigger_json' => json_encode(['type' => 'says', 'phrase' => 'pide que le devuelvan el dinero']), 'goal_event' => null]));
    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/flows", ['prompt' => 'Cuando un cliente pida que le devuelvan el dinero, etiquétalo'])->assertCreated();

    expect($res->json('proposal.trigger'))->toMatchArray(['type' => 'says', 'phrase' => 'pide que le devuelvan el dinero'])
        ->and(array_column($res->json('proposal.steps'), 'label'))->toContain('Mira lo que dice el cliente: «dice que el producto llegó roto»')
        ->and($ai->requests[0]['request']->system)->toContain('{"type":"says","phrase":');
});

it('asuntos y variantes con el tono de marca, sin cifras inventadas', function () {
    $this->ws->forceFill(['settings' => ['brand_tone' => ['summary' => 'Cercano y práctico, de ferretería de barrio', 'traits' => ['cercano'], 'do' => [], 'dont' => [], 'updated_at' => now()->toIso8601String()]]])->save();
    $ai = FakeAiGateway::install()
        ->replyJson(['variants' => [['subject' => 'Tu 20% te espera', 'preheader' => 'Solo hasta el domingo'], ['subject' => '¿Pintamos juntos?', 'preheader' => '20% en pinturas']]]);
    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/subjects", ['goal' => 'Black Friday', 'offer' => '20% en pinturas', 'count' => 2])->assertOk();
    expect($res->json('variants'))->toHaveCount(2)->and($ai->requests[0]['request']->messages[0]['content'])->toContain('ferretería de barrio')
        ->and($this->inWs(fn () => AiDraft::query()->where('kind', 'content')->count()))->toBe(1);

    FakeAiGateway::install()->replyJson(['variants' => [['subject' => 'Ahorra 40%', 'preheader' => '']]])->replyJson(['variants' => [['subject' => 'Ahorra 45%', 'preheader' => '']]]);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/subjects", ['goal' => 'Black Friday', 'offer' => '20% en pinturas'])->assertUnprocessable();

    FakeAiGateway::install()->replyJson(['variants' => ['Te guardamos el 20%', 'Hoy pintas con 20% menos']]);
    expect($this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/variants", ['text' => 'Tu 20% te espera', 'count' => 2])->assertOk()->json('variants'))
        ->toBe(['Te guardamos el 20%', 'Hoy pintas con 20% menos']);
});

it('variantes de SMS: cada una cabe en un mensaje; se pide corregir una vez y lo que sigue largo no se entrega', function () {
    $long = 'Hola {{ contacto.nombre }}, '.str_repeat('vuelve pronto ', 12).'Responde BAJA';
    $ai = FakeAiGateway::install()
        ->replyJson(['variants' => ['Hola {{ contacto.nombre }}, vuelve y pinta tu casa. Responde BAJA', 'Te extrañamos: ¿pintamos? Responde BAJA', $long]])
        ->replyJson(['variants' => ['Hola {{ contacto.nombre }}, vuelve y pinta tu casa. Responde BAJA', 'Te extranamos, ¿pintamos? Responde BAJA', $long]]);
    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/variants", ['text' => 'Vuelve, te extrañamos', 'kind' => 'sms', 'count' => 3])->assertOk();
    expect($res->json('variants'))->toBe(['Hola {{ contacto.nombre }}, vuelve y pinta tu casa. Responde BAJA', 'Te extranamos, ¿pintamos? Responde BAJA'])
        ->and($ai->requests[0]['request']->system)->toContain('UN solo SMS')
        // La corrección dice qué variante no cabe y por qué letra.
        ->and(json_encode($ai->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('La variante 3 ocupa');
});

it('cuerpo de WhatsApp que cumple las reglas de Meta: se corrige si no las cumple', function () {
    expect(WhatsAppTemplateRules::check('Hola {{1}}, tu pedido está listo'))->toBe([])
        ->and(WhatsAppTemplateRules::check('{{1}} {{2}}'))->not->toBeEmpty()
        ->and(implode(' ', WhatsAppTemplateRules::check('Hola, tu código es {{2}}')))->toContain('seguidas')
        ->and(implode(' ', WhatsAppTemplateRules::check('Mira la oferta en bit.ly/abc, {{1}} y tu pedido')))->toContain('acortadores');

    FakeAiGateway::install()
        ->replyJson(['body' => 'Tenemos 20% en pinturas para ti {{1}}', 'variables' => [['index' => 1, 'meaning' => 'nombre', 'example' => 'Laura']]])
        ->replyJson(['body' => 'Hola {{1}}, tenemos 20% en pinturas para ti esta semana.', 'variables' => [['index' => 1, 'meaning' => 'nombre', 'example' => 'Laura']]]);
    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/whatsapp", ['goal' => 'Promoción de pinturas', 'offer' => '20% en pinturas'])->assertOk();
    expect($res->json('body'))->toStartWith('Hola {{1}}')->and($res->json('problems'))->toBe([])->and($res->json('category'))->toBe('marketing');
});

it('aprende el tono de la portada y de «Nosotros» del sitio y lo guarda 7 días', function () {
    $this->connectedSite($this->ws);
    Http::fake([
        'https://tienda.co/' => Http::response('<html><head><style>x{}</style></head><body><h1>Pinturas La 14</h1><p>Desde 1985 pintamos Manizales. Escríbenos a hola@tienda.co</p><script>var a=1</script></body></html>', 200, ['Content-Type' => 'text/html']),
        'https://tienda.co/nosotros/' => Http::response('<p>Somos una familia de pintores.</p>', 200, ['Content-Type' => 'text/html; charset=UTF-8']),
        '*' => Http::response('', 404),
    ]);
    $ai = FakeAiGateway::install()->replyJson(['summary' => 'Cercano, familiar y con orgullo local.', 'traits' => ['cercano', 'familiar'], 'do' => ['Hablar de tú'], 'dont' => ['Tecnicismos'], 'examples' => ['Te ayudamos a escoger el color.']]);

    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/tone")->assertOk();
    expect($res->json('tone.summary'))->toBe('Cercano, familiar y con orgullo local.')->and($res->json('tone.sources'))->toBe(['https://tienda.co/', 'https://tienda.co/nosotros/'])
        ->and($ai->requests[0]['request']->messages[0]['content'])->toContain('Somos una familia de pintores')->not->toContain('hola@tienda.co')->not->toContain('var a=1');
    expect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/copilot/status")->json('tone.traits'))->toBe(['cercano', 'familiar']);
    $this->travel(8)->days();
    expect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/copilot/status")->json('tone'))->toBeNull();
});

/** Un correo por secciones como lo devuelve el modelo. */
function copilotEmail(array $sections, array $overrides = []): array
{
    return $overrides + ['subject' => 'Tu pintura te espera', 'preheader' => 'Colores para tu casa', 'sections' => $sections, 'left_out' => null];
}

/** Los tipos de sección que el esquema le deja usar al modelo. */
function copilotEmailTypes(FakeAiGateway $ai, int $i = 0): array
{
    return array_map(fn (array $shape) => $shape['properties']['type']['enum'][0], $ai->requests[$i]['request']->outputSchema['properties']['sections']['items']['anyOf']);
}

it('correo por secciones de una tienda: solo las secciones que le sirven, sin HTML, direcciones web ni más Liquid que el nombre', function () {
    $this->inWs(fn () => WorkspaceOnboarding::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['business_type' => 'store']));
    $messy = copilotEmail([
        ['type' => 'hero', 'title' => '<b>Pinta tu casa</b> con 20% menos', 'text' => 'Hola {{contacto.nombre}}, {% if x %}hoy{% endif %} tu color te espera {{ cupon.codigo }} en https://tienda.co/pinturas .',
            'button' => ['label' => 'Quiero mi pintura ya mismo, por favor', 'link' => 'https://tienda.co']],
        ['type' => 'testimonial', 'text' => '«La mejor pintura» — Ana'],
        ['type' => 'book', 'title' => 'Agenda una visita', 'text' => 'Vamos a tu casa.', 'button' => ['label' => 'Agendar', 'link' => 'book']],
        ['type' => 'products', 'title' => 'Lo más vendido', 'source' => 'mas_vendidos'],
        ['type' => 'coupon', 'title' => 'Tu descuento', 'text' => 'Úsalo al pagar.'],
        ['type' => 'text', 'title' => null, 'text' => "Primer   párrafo.\n\n\n\nSegundo párrafo,\ncon dos líneas.\n\nTercero.\n\nCuarto."],
        ['type' => 'text', 'title' => 'Vacía', 'text' => '  <br>  '],
        ['type' => 'features', 'title' => '', 'items' => [['title' => 'Secado rápido', 'text' => 'Pintas y sigues.'], ['title' => 'Sin olor', 'text' => '']]],
        ['type' => 'faq', 'title' => null, 'items' => [['q' => '¿Cómo uso el descuento?', 'a' => 'Al pagar.'], ['q' => '', 'a' => 'Sin pregunta.']]],
        ['type' => 'whatsapp', 'text' => '¿Dudas con el color? Escríbenos.', 'label' => ''],
        ['type' => 'button', 'button' => ['label' => 'Ver la tienda', 'link' => 'store']],
        ['type' => 'signature', 'text' => 'El equipo de Pinturas La 14'],
    ], ['subject' => 'Tu 20% en pinturas, {{contacto.nombre}}', 'left_out' => 'No escribí el testimonio que pediste: no venía en el pedido.']);
    $ai = FakeAiGateway::install()->replyJson($messy)->replyJson($messy);

    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/email", ['goal' => 'Promoción de pinturas con un testimonio', 'offer' => '20% en pinturas', 'kind' => 'promo'])->assertOk();

    // El modelo solo puede usar las secciones de una tienda con descuento (sin agendar) y botones sin URL.
    $schema = $ai->requests[0]['request']->outputSchema;
    expect(copilotEmailTypes($ai))->toBe(['hero', 'text', 'features', 'image_text', 'button', 'faq', 'products', 'coupon', 'whatsapp', 'signature'])
        ->and($schema['properties']['sections']['items']['anyOf'][0]['properties']['button']['properties']['link']['enum'])->toBe(['store', 'whatsapp'])
        ->and(json_decode($ai->requests[0]['request']->messages[0]['content'], true)['pedido'])
        ->toMatchArray(['business' => 'Pinturas La 14', 'categoria' => 'marketing', 'tipo_de_correo' => 'promoción', 'vende_productos' => true, 'vende_servicios' => false])
        ->and($ai->requests[0]['request']->system)->toContain('`hero` o `text`')->toContain('testimonios')->toContain('pie legal');
    // Una corrección por la forma: sobran secciones, hay direcciones web y otra variable.
    $fix = (string) json_encode($ai->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($fix)->toContain('Usa de 2 a 8 secciones')->toContain('direcciones web')->toContain('{{ contacto.nombre }}');

    $sections = $res->json('sections');
    expect(array_column($sections, 'type'))->toBe(['hero', 'products', 'coupon', 'text', 'features', 'faq', 'whatsapp', 'button'])
        ->and($sections[0])->toBe(['type' => 'hero', 'title' => 'Pinta tu casa con 20% menos', 'text' => 'Hola {{ contacto.nombre }}, hoy tu color te espera en.',
            'button' => ['label' => 'Quiero mi pintura ya mismo, po', 'link' => 'store']])
        ->and($sections[1])->toBe(['type' => 'products', 'title' => 'Lo más vendido', 'source' => 'mas_vendidos'])
        ->and($sections[3])->toBe(['type' => 'text', 'title' => null, 'text' => "Primer párrafo.\n\nSegundo párrafo, con dos líneas.\n\nTercero."])
        ->and($sections[4])->toBe(['type' => 'features', 'title' => null, 'items' => [['title' => 'Secado rápido', 'text' => 'Pintas y sigues.']]])
        ->and($sections[5]['items'])->toBe([['q' => '¿Cómo uso el descuento?', 'a' => 'Al pagar.']])
        ->and($sections[6])->toBe(['type' => 'whatsapp', 'text' => '¿Dudas con el color? Escríbenos.', 'label' => 'Escribir por WhatsApp'])
        ->and($res->json('subject'))->toBe('Tu 20% en pinturas, {{ contacto.nombre }}')
        ->and($res->json('left_out'))->toBe('No escribí el testimonio que pediste: no venía en el pedido.')
        ->and($res->json('id'))->toStartWith('aid_');

    $draft = $this->inWs(fn () => AiDraft::query()->where('kind', 'content')->sole());
    expect($draft->proposal['type'])->toBe('email')->and($draft->proposal['input'])->toMatchArray(['kind' => 'promo', 'category' => 'marketing', 'store' => true, 'services' => false])
        ->and($draft->proposal['output']['sections'])->toBe($sections);
});

it('correo de servicios y de utilidad: agendar sí, productos y cupón no, y la primera sección se corrige una vez', function () {
    $this->inWs(fn () => WorkspaceOnboarding::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['business_type' => 'services']));
    $book = ['type' => 'book', 'title' => 'Tu revisión anual', 'text' => 'Elige el día que te quede mejor.', 'button' => ['label' => 'Agendar mi cita', 'link' => 'book']];
    $ai = FakeAiGateway::install()
        ->replyJson(copilotEmail([$book, ['type' => 'signature', 'text' => 'Clínica Sonrisa']]))
        ->replyJson(copilotEmail([
            ['type' => 'text', 'title' => null, 'text' => 'Ya es hora de tu revisión anual.'],
            $book,
            ['type' => 'products', 'title' => 'Lo nuevo', 'source' => 'novedades'],
            ['type' => 'coupon', 'title' => 'Descuento', 'text' => 'Para tu cita.'],
        ]));

    $res = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/email",
        ['goal' => 'Recordar la revisión anual', 'offer' => '10% de descuento', 'category' => 'utility', 'kind' => 'reminder'])->assertOk();

    expect(copilotEmailTypes($ai))->toBe(['hero', 'text', 'features', 'image_text', 'button', 'faq', 'book', 'whatsapp', 'signature'])
        ->and($ai->requests[0]['request']->outputSchema['properties']['sections']['items']['anyOf'][0]['properties']['button']['properties']['link']['enum'])->toBe(['store', 'whatsapp', 'book'])
        ->and(json_decode($ai->requests[0]['request']->messages[0]['content'], true)['pedido'])
        ->toMatchArray(['categoria' => 'utilidad', 'tipo_de_correo' => 'recordatorio', 'vende_productos' => false, 'vende_servicios' => true])
        ->and(json_encode($ai->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('primera sección');
    expect($res->json('sections'))->toBe([['type' => 'text', 'title' => null, 'text' => 'Ya es hora de tu revisión anual.'], $book]);

    // El cupón solo cuando el pedido habla de un descuento, un cupón o el envío gratis, y solo en una tienda.
    expect(ContentWriter::emailSectionsFor(true, false, 'marketing', 'Lanzamiento de la colección de verano'))->not->toContain('coupon')->toContain('products')
        ->and(ContentWriter::emailSectionsFor(true, false, 'marketing', 'Envío gratis este fin de semana'))->toContain('coupon')
        ->and(ContentWriter::emailSectionsFor(true, true, 'marketing', 'Usa el CUPÓN de bienvenida'))->toContain('coupon')->toContain('book')
        ->and(ContentWriter::emailSectionsFor(false, true, 'marketing', '15% en limpiezas'))->not->toContain('coupon')->not->toContain('products');
});

it('correo: cifras inventadas o ninguna sección que sirva no se entregan', function () {
    $sections = [['type' => 'hero', 'title' => 'Pinta tu casa', 'text' => 'Colores para todos.', 'button' => ['label' => 'Ver colores', 'link' => 'store']], ['type' => 'signature', 'text' => 'Gracias']];
    FakeAiGateway::install()->replyJson(copilotEmail($sections, ['subject' => 'Ahorra 40% hoy']))->replyJson(copilotEmail($sections, ['subject' => 'Ahorra 45% hoy']));
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/email", ['goal' => 'Promoción de pinturas', 'offer' => '20% en pinturas'])
        ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'cifras'));

    $useless = copilotEmail([['type' => 'testimonial', 'text' => 'Excelente'], ['type' => 'text', 'title' => 'Hola', 'text' => '<p> </p>']]);
    FakeAiGateway::install()->replyJson($useless)->replyJson($useless);
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/email", ['goal' => 'Novedades del mes'])
        ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'ninguna sección'))->assertJsonValidationErrors('sections');

    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/copilot/content/email", ['goal' => 'Novedades', 'kind' => 'boletin'])->assertJsonValidationErrors('kind');
    expect($this->inWs(fn () => AiDraft::query()->count()))->toBe(0);
});

it('sin IA dice por qué, para mostrar dónde se arregla', function () {
    $status = fn (): array => (array) $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/copilot/status")->assertOk()->json();
    FakeAiGateway::install();
    expect($status())->toMatchArray(['available' => true, 'reason' => null]);

    FakeAiGateway::install()->enabled = false;
    $off = $status();
    expect($off['available'])->toBeFalse()->and(AiAvailability::REASONS)->toContain($off['reason']);
});

it('un mensaje que muestra un pedido en una automatización que no lo tiene: se pide corregir y, si sigue, queda como aviso (0.84.0)', function () {
    $template = $this->inWs(fn () => Template::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'email', 'category' => 'marketing', 'status' => 'ready', 'name' => 'Tu pedido va en camino',
        'subject' => 'Tu pedido {{ pedido.numero }}', 'body_mjml' => '<mjml><mj-body><mj-section><mj-column><mj-text>Pedido {{ pedido.numero }}</mj-text></mj-column></mj-section></mj-body></mjml>',
    ]));
    $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'em', 'type' => 'send_email', 'config' => ['template_id' => $template->publicId(), 'kind' => 'marketing']]],
        'edges' => [['from' => 'trigger', 'to' => 'em']]];
    $url = "/api/w/{$this->ws->publicId()}/copilot/flows";

    $ai = FakeAiGateway::install()->replyJson(copilotFlowProposal($graph))->replyJson(copilotFlowProposal());
    $this->actingAs($this->owner)->postJson($url, ['prompt' => 'Un flujo para clientes en riesgo con un correo'])->assertCreated();
    expect($ai->requests[1]['request']->messages[2]['content'])->toContain('«Tu pedido va en camino» necesita un pedido');

    FakeAiGateway::install()->replyJson(copilotFlowProposal($graph))->replyJson(copilotFlowProposal($graph));
    $p = $this->actingAs($this->owner)->postJson($url, ['prompt' => 'Un flujo para clientes en riesgo con un correo'])->assertCreated()->json('proposal');
    expect(implode(' ', $p['warnings']))->toContain('«Tu pedido va en camino» necesita un pedido');
});
