<?php

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\HelpPage\Models\HelpFeedback;
use App\Domain\HelpPage\Support\HelpLinks;
use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\CloseWorkspace;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/HelpFixtures.php';

/*
 * La página de ayuda como la ve un cliente (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): sin sesión y sin JavaScript, solo con lo que el negocio
 * eligió, con buscador, y siempre con por dónde seguir.
 */

beforeEach(function () {
    hlpSetup($this);
    $this->ws->forceFill(['settings' => ['business_profile' => ['name' => 'Velas del Sur', 'whatsapp' => '300 123 4567', 'contact' => 'hola@velasdelsur.co']] + (array) $this->ws->settings])->save();
    $this->k = hlpKnowledge($this);
    hlpShow($this, $this->k->size, $this->k->ship, $this->k->care);
    hlpOn($this);
});

it('se ve por temas, con el nombre del negocio, sin JavaScript y sin nada de afuera', function () {
    $page = hlpVisit($this)->assertOk()->assertSeeInOrder(['Ayuda de Velas del Sur', 'Envíos', '¿Hacen envíos a todo el país?', 'Cambios y devoluciones', '¿Puedo cambiar la talla?', 'Otras preguntas', 'Cómo cuidar tu vela'])
        ->assertDontSee('¿Hasta cuánto puedo bajar?')->assertDontSee('carolina.perez');
    $html = $page->getContent();
    foreach (['<script', ' onclick', 'javascript:', '="//', 'rel="stylesheet"', '@import', '@font-face'] as $never) {
        expect(str_contains($html, $never))->toBeFalse("Trae «{$never}»");
    }
    expect($page->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($page->headers->getCookies())->toBe([])
        ->and(strlen(gzencode($html, 6)))->toBeLessThan(9000);
    $page->assertSee('https://wa.me/573001234567?text=Hola%2C%20tengo%20una%20pregunta.', false);
});

it('busca sin importar tildes, mayúsculas ni plurales, y con otras palabras', function (string $query, string $title) {
    hlpVisit($this, '?q='.rawurlencode($query))->assertOk()->assertSee($title)->assertSee('/ayuda/'.($title === '¿Puedo cambiar la talla?' ? 'puedo-cambiar-la-talla' : 'hacen-envios-a-todo-el-pais').'?q='.rawurlencode($query), false);
})->with([
    'envio' => ['envio', '¿Hacen envíos a todo el país?'],
    'envíos' => ['envíos', '¿Hacen envíos a todo el país?'],
    'mayúsculas' => ['ENVÍO', '¿Hacen envíos a todo el país?'],
    'otra palabra' => ['domicilio', '¿Hacen envíos a todo el país?'],
    'una frase' => ['cambio de talla', '¿Puedo cambiar la talla?'],
    'con error' => ['tayas cambiar', '¿Puedo cambiar la talla?'],
]);

it('si no encuentra nada, ofrece el WhatsApp con la pregunta ya escrita y los temas', function () {
    hlpVisit($this, '?q='.rawurlencode('garantía del difusor'))->assertOk()->assertSee('No encontramos nada sobre «garantía del difusor»')
        ->assertSee('text=Hola%2C%20tengo%20una%20pregunta%3A%20garant%C3%ADa%20del%20difusor', false)->assertSee('/ayuda/tema/envios', false);
});

it('lo que se escribe en el buscador nunca se vuelve código', function () {
    $html = hlpVisit($this, '?q='.rawurlencode('"><script>alert(1)</script>'))->assertOk()->getContent();
    expect($html)->not->toContain('<script>')->toContain('&lt;script&gt;');
    hlpVisit($this, '?q[]=a&vista[]=b')->assertOk()->assertSee('Ayuda de Velas del Sur');
});

it('una respuesta larga se lee bien: índice, tablas, enlaces y emojis, y nada de código ajeno', function () {
    $long = "## Antes de pedir\n\nMira la [tabla de tallas](https://velasdelsur.co/tallas) 🙂\n\n".str_repeat("Un párrafo con información útil sobre el envío. \n\n", 60)."## Tarifas\n\n| Ciudad | Valor |\n|---|---:|\n| Bogotá | $ 8.500 |\n\n### Municipios\n\nDos días más.\n\n## Seguimiento\n\n<img src=x onerror=alert(1)><script>alert(2)</script>\n\n[mal](javascript:alert(3))";
    $source = hlpText($this, 'Todo sobre los envíos <b>2026</b>', $long);
    hlpShow($this, $source);
    expect($source->refresh()->public_slug)->toStartWith('todo-sobre-los-envios');
    $html = hlpVisit($this, '/'.$source->public_slug)->assertOk()->assertSee('En esta respuesta')->getContent();
    foreach (['<a href="#tarifas">Tarifas</a>', '<h2 id="tarifas">', '<td class="num">$ 8.500</td>', 'href="https://velasdelsur.co/tallas"', '🙂', 'Todo sobre los envíos &lt;b&gt;2026&lt;/b&gt;'] as $needed) {
        expect(str_contains($html, $needed))->toBeTrue("Falta «{$needed}»");
    }
    foreach (['<script>', '<img src=x', 'href="javascript:', '<b>2026</b>'] as $never) {
        expect(str_contains($html, $never))->toBeFalse("Trae «{$never}»");
    }
});

it('un enlace copiado con algo de más lleva a la respuesta; uno que ya no existe lo dice y sigue ayudando', function () {
    hlpVisit($this, '/Puedo-Cambiar-la-Talla).')->assertStatus(301)->assertRedirect($this->page.'/puedo-cambiar-la-talla');
    hlpVisit($this, '/no-existe')->assertNotFound()->assertSee('Esta respuesta ya no está')->assertSee('¿Puedo cambiar la talla?')->assertSee('Escribir por WhatsApp');
    // Lo que no está a la vista dice lo mismo que lo que no existe.
    $hidden = hlpVisit($this, '/hasta-cuanto-puedo-bajar')->assertNotFound()->getContent();
    expect(str_replace('hasta-cuanto-puedo-bajar', 'X', $hidden))->not->toContain('bajar');
});

it('un tema con muchas respuestas se ve por páginas', function () {
    $items = array_map(fn (int $i) => hlpFaq($this, sprintf('¿Envío número %03d?', $i), 'Sí.'), range(1, 65));
    hlpShow($this, ...$items);
    hlpVisit($this)->assertOk()->assertSee('Ver las 66');
    hlpVisit($this, '/tema/envios')->assertOk()->assertSee('Página 1 de 2')->assertSee('¿Envío número 001?')->assertDontSee('¿Envío número 065?')->assertSee('rel="next"', false);
    hlpVisit($this, '/tema/envios?pagina=2')->assertOk()->assertSee('¿Envío número 065?')->assertDontSee('¿Envío número 001?');
    hlpVisit($this, '/tema/envios?pagina=99')->assertOk()->assertSee('Página 2 de 2');
    hlpVisit($this, '/tema/pagos')->assertNotFound();
});

it('en Google solo si el negocio lo eligió, y los datos de pregunta frecuente solo entonces', function () {
    foreach (['', '/puedo-cambiar-la-talla', '/tema/envios'] as $path) {
        $res = hlpVisit($this, $path)->assertOk()->assertHeader('X-Robots-Tag', 'noindex')->assertSee('<meta name="robots" content="noindex">', false);
        expect($res->getContent())->not->toContain('ld+json')->not->toContain('rel="canonical"');
    }
    HelpSettings::save($this->ws, ['index' => true]);
    $base = rtrim((string) config('app.url'), '/').$this->page;
    $res = hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertHeaderMissing('X-Robots-Tag')->assertDontSee('noindex')->assertSee('<link rel="canonical" href="'.$base.'/puedo-cambiar-la-talla">', false);
    preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $res->getContent(), $m);
    expect(json_decode($m[1], true)['mainEntity'][0])->toBe(['@type' => 'Question', 'name' => '¿Puedo cambiar la talla?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Sí, tienes 30 días. Trae la prenda sin usar.']]);
    // Un texto no es una pregunta frecuente.
    expect(hlpVisit($this, '/como-cuidar-tu-vela')->assertOk()->assertHeaderMissing('X-Robots-Tag')->getContent())->not->toContain('ld+json');
    // Una búsqueda, lo que venga de una y la vista previa, nunca.
    hlpVisit($this, '?q=envio')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    hlpVisit($this, '/puedo-cambiar-la-talla?q=talla')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    hlpVisit($this, '/no-existe')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex');
});

it('un título o una respuesta no se pueden salir de los datos para Google', function () {
    HelpSettings::save($this->ws, ['index' => true]);
    $source = hlpFaq($this, '¿Qué hace </script><script>alert(1)</script>?', "Nada: </script> & \"comillas\" 'y más'.");
    hlpShow($this, $source);
    $html = hlpVisit($this, '/'.$source->refresh()->public_slug)->assertOk()->getContent();
    expect(substr_count($html, '<script'))->toBe(1)->and($html)->not->toContain('<script>alert');
});

it('sin nada elegido dice que la están preparando y cómo escribirle; no sale en Google', function () {
    HelpSettings::save($this->ws, ['index' => true]);
    $ids = array_map(fn ($s): array => ['id' => $s->publicId(), 'show' => false], [$this->k->size, $this->k->ship, $this->k->care]);
    $this->actingAs($this->owner)->putJson("{$this->api}/items", ['items' => $ids])->assertOk();
    hlpVisit($this)->assertOk()->assertSee('Estamos preparando esta página')->assertSee('Escribir por WhatsApp')->assertDontSee('role="search"', false)->assertHeader('X-Robots-Tag', 'noindex');
});

it('apagada, cerrada o con una clave inventada no dice nada de adentro', function () {
    HelpSettings::save($this->ws, ['on' => false]);
    hlpVisit($this)->assertNotFound()->assertSee('Esta página no está disponible')->assertSee('Escribir por WhatsApp')->assertDontSee('talla');
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertNotFound()->assertDontSee('talla');
    hlpVisit($this, '?q=talla')->assertNotFound()->assertDontSee('¿Puedo');
    HelpSettings::save($this->ws, ['on' => true]);
    $this->get('/p/ws_01MAMAMAMAMAMAMAMAMAMAMAMA/ayuda')->assertNotFound()->assertSee('Esta página no está disponible')->assertDontSee('Velas');
    app(CloseWorkspace::class)->handle($this->ws, $this->owner, $this->ws->name);
    hlpVisit($this)->assertNotFound()->assertDontSee('Velas del Sur')->assertDontSee('wa.me');
});

it('sin el agente en el plan no se ve, porque nadie podría corregirla ni quitarla; al volver, sigue como estaba', function () {
    $plan = app(Entitlements::class);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function allows(Workspace $workspace, string $module): bool
        {
            return $module !== 'ai_agent';
        }

        public function limit(Workspace $workspace, string $key): ?int
        {
            return null;
        }

        public function planFor(Workspace $workspace): ?string
        {
            return 'basico';
        }
    });
    hlpVisit($this)->assertNotFound()->assertSee('Escribir por WhatsApp')->assertDontSee('talla');
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertNotFound()->assertDontSee('30 días');
    expect(hlpIn($this, fn () => [HelpLinks::open($this->ws->refresh()), HelpLinks::forStore($this->ws)['page']]))->toBe([null, null]);
    app()->instance(Entitlements::class, $plan);
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertSee('30 días');
});

it('el enlace compartido sigue sirviendo aunque el negocio desconecte su sitio', function () {
    [$site] = $this->connectedSite($this->ws);
    expect(BookingSettings::publicKey($this->ws))->toBe($site->public_key);
    $this->get("/p/{$site->public_key}/ayuda/puedo-cambiar-la-talla")->assertOk()->assertSee('Ir a la web')->assertSee('https://tienda.co', false);
    $site->forceFill(['status' => Site::STATUS_DISCONNECTED])->save();
    $this->get("/p/{$site->public_key}/ayuda/puedo-cambiar-la-talla")->assertOk()->assertSee('30 días')->assertDontSee('Ir a la web');
});

it('ofrece el formulario de reclamos si el negocio lo tiene prendido', function () {
    hlpVisit($this)->assertDontSee('/pqr');
    $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->refresh()->settings, ['cases' => ['form' => ['on' => true]]])])->save();
    hlpVisit($this)->assertSee('Peticiones, quejas y reclamos')->assertSee("/p/{$this->ws->publicId()}/pqr", false);
});

it('la vista previa pinta lo que todavía no se ha guardado, aunque esté apagada, y no anota nada', function () {
    HelpSettings::save($this->ws, ['on' => false, 'title' => null]);
    $this->actingAs($this->owner);
    // Los ajustes llegan como están, apagada incluida.
    $url = $this->postJson("{$this->api}/preview", ['on' => false, 'title' => 'Preguntas de siempre', 'topics' => [['key' => 'cambios', 'name' => 'Tallas y cambios']], 'index' => true])->assertOk()->json('url');
    $path = substr($url, strpos($url, '/p/'));
    app('auth')->forgetGuards();
    $ua = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130'];
    $this->withHeaders($ua)->get($path)->assertOk()->assertSee('Vista previa')->assertSee('Preguntas de siempre')->assertSeeInOrder(['Tallas y cambios', 'Otras preguntas'])->assertDontSee('id="tema-envios"', false)->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('?vista=', false)->assertDontSee('¿Hasta cuánto puedo bajar?');
    $this->withHeaders($ua)->get($path.'&q='.rawurlencode('garantía del difusor'))->assertOk();
    expect(HelpFeedback::withoutWorkspaceScope()->count())->toBe(0);
    // Dentro del panel, lo que lleva a otra parte no reemplaza la página.
    $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->refresh()->settings, ['cases' => ['form' => ['on' => true]]])])->save();
    $this->withHeaders($ua)->get($path)->assertSee('/pqr" target="_blank"', false);
    hlpOn($this);
    $this->withHeaders($ua)->get($this->page)->assertSee('/pqr"', false)->assertDontSee('target="_blank"', false);
    HelpSettings::save($this->ws, ['on' => false]);
    // La de otro negocio no sirve aquí, y no dejó nada guardado.
    $other = $this->workspaceFor($this->owner, 'Otra tienda');
    $this->withHeaders($ua)->get(str_replace($this->ws->publicId(), $other->publicId(), $path))->assertNotFound()->assertDontSee('Preguntas de siempre');
    hlpVisit($this)->assertNotFound();
});

it('en otro país, los números y las palabras salen como se escriben ahí', function () {
    $this->ws->forceFill(['locale' => 'es-MX', 'country' => 'MX'])->save();
    foreach (array_chunk(range(1, 1000), 250) as $chunk) {
        DB::table('knowledge_sources')->insert(array_map(fn (int $i): array => ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'kind' => 'faq', 'status' => 'ready', 'title' => "¿Envío {$i}?", 'question' => "¿Envío {$i}?", 'body' => 'Sí.', 'public_at' => now(), 'public_slug' => "envio-{$i}", 'public_topic' => 'envios', 'bytes' => 1, 'chunks_count' => 1, 'words' => 1, 'created_at' => now(), 'updated_at' => now()], $chunk));
    }
    HelpSettings::save($this->ws, ['title' => 'Ayuda']);
    hlpVisit($this)->assertOk()->assertSee('Ver las 1,001')->assertSee('lang="es-MX"', false);
});

it('muchas visitas seguidas esperan un minuto, dicho con calma', function () {
    foreach (range(1, 90) as $i) {
        hlpVisit($this, '/no-existe');
    }
    hlpVisit($this)->assertStatus(429)->assertSee('Espera un momento');
});

it('el horario que se ve es el único horario del negocio, con lo que aclara la ficha', function () {
    $hours = fn (string $until): array => ['mon' => "08:00-{$until}", 'tue' => "08:00-{$until}", 'wed' => "08:00-{$until}", 'thu' => "08:00-{$until}", 'fri' => "08:00-{$until}", 'sat' => '09:00-13:00', 'sun' => null, 'closed_holidays' => true];
    $this->ws->forceFill(['settings' => ['business_hours' => $hours('18:00')] + (array) $this->ws->refresh()->settings])->save();
    // Aunque el negocio nunca haya abierto la ficha del agente.
    $item = collect($this->actingAs($this->owner)->getJson("{$this->api}/items")->json('items'))->firstWhere('id', 'profile:hours');
    expect($item)->toMatchArray(['title' => '¿En qué horario atienden?', 'topic' => 'horarios', 'state' => 'off'])->and($item['lead'])->toContain('Lunes a viernes de 8:00 a 18:00');
    hlpShow($this, 'profile:hours');
    hlpVisit($this, '/horarios')->assertOk()->assertSee('Lunes a viernes de 8:00 a 18:00; sábado de 9:00 a 13:00; domingo cerrado. Los festivos, cerrado.');

    hlpProfile($this, ['hours' => 'En diciembre abrimos los domingos.']);
    $this->ws->forceFill(['settings' => ['business_hours' => $hours('19:00')] + (array) $this->ws->refresh()->settings])->save();
    hlpVisit($this, '/horarios')->assertOk()->assertSee('Lunes a viernes de 8:00 a 19:00')->assertSee('En diciembre abrimos los domingos.');
    hlpVisit($this, '?q=horario')->assertOk()->assertSee('¿En qué horario atienden?');
});
