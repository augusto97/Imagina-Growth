<?php

use App\Domain\HelpPage\Support\HelpItems;
use App\Domain\Intelligence\Ai\Agent\Actions\ApplyKnowledgeChanges;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentLesson;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/HelpFixtures.php';

/*
 * Qué se muestra en la página de ayuda (0.91.0, docs/diseno/casos-pqr-ayuda.md §6). Nada se publica solo; lo que parece interno se aparta diciendo
 * por qué y una persona lo lee antes; y lo que está a la vista cambia con lo que sabe el agente.
 */

beforeEach(function () {
    hlpSetup($this);
    $this->k = hlpKnowledge($this);
});

/** @return array<string, array<string, mixed>> por título */
function hlpChoose($test): array
{
    return collect($test->getJson("{$test->api}/items")->assertOk()->json('items'))->keyBy('title')->all();
}

it('nada queda a la vista solo: ni lo de antes ni lo nuevo que aprende el agente', function () {
    $this->getJson($this->api)->assertOk()->assertJsonPath('settings.on', false)->assertJsonPath('counts', ['on' => 0, 'held' => 0, 'off' => 5]);
    hlpVisit($this)->assertNotFound()->assertDontSee('cambiar la talla');

    // Prendida y sin nada elegido, tampoco enseña lo que sabe el agente.
    hlpOn($this);
    $this->actingAs($this->owner);
    hlpFaq($this, '¿Abren los domingos?', 'No, de lunes a sábado.');
    hlpVisit($this)->assertOk()->assertDontSee('domingos')->assertDontSee('cambiar la talla');
});

it('«Elegir qué mostrar» trae lo que se puede mostrar, con su tema propuesto, y aparta lo que parece interno diciendo por qué', function () {
    hlpProfile($this, ['shipping' => 'Enviamos con dos transportadoras.', 'returns' => 'Treinta días.', 'about' => 'Vendemos velas.', 'payment_methods' => '']);
    hlpIn($this, fn () => app(SaveKnowledgeSource::class)->create($this->ws, 'web', ['url' => 'https://tienda.co/x'], null, null));
    hlpIn($this, fn () => app(SaveKnowledgeSource::class)->create($this->ws, 'file', [], UploadedFile::fake()->create('lista.pdf', 10), null));
    hlpFaq($this, '¿Le devolvieron el dinero a doña Marta?', 'Sí, el martes.', ['from_chat' => true]);

    $items = hlpChoose($this);
    // Ni archivos, ni páginas web, ni lo demás de la ficha: solo preguntas, textos y las políticas que tienen algo escrito.
    expect(array_keys($items))->toEqualCanonicalizing(['¿Cómo son los envíos?', '¿Cómo son los cambios y las devoluciones?', '¿Puedo cambiar la talla?', '¿Hacen envíos a todo el país?', 'Cómo cuidar tu vela', '¿Hasta cuánto puedo bajar?', '¿Quién atiende los reclamos?', '¿Le devolvieron el dinero a doña Marta?']);
    expect($items['¿Puedo cambiar la talla?'])->toMatchArray(['kind' => 'faq', 'state' => 'off', 'topic' => 'cambios', 'findings' => [], 'lead' => 'Sí, tienes 30 días. Trae la prenda sin usar.', 'url' => null])
        ->and($items['¿Cómo son los envíos?'])->toMatchArray(['id' => 'profile:shipping', 'kind' => 'profile', 'topic' => 'envios', 'findings' => []])
        ->and($items['Cómo cuidar tu vela'])->toMatchArray(['kind' => 'text', 'topic' => null]);
    expect(array_column($items['¿Hasta cuánto puedo bajar?']['findings'], 'kind'))->toBe(['cost'])
        ->and($items['¿Hasta cuánto puedo bajar?']['findings'][0]['why'])->toBe('Habla de tus costos, de lo que ganas o de hasta dónde puedes bajar el precio.')
        ->and($items['¿Quién atiende los reclamos?']['findings'][0])->toMatchArray(['kind' => 'email', 'text' => 'carolina.perez@gmail.com'])
        ->and(array_column($items['¿Le devolvieron el dinero a doña Marta?']['findings'], 'kind'))->toBe(['chat']);
});

it('lo que está listo se muestra de una vez; lo apartado, solo si alguien dice que ya lo leyó', function () {
    $res = $this->putJson("{$this->api}/items", ['items' => array_map(fn ($s): array => ['id' => $s->publicId(), 'show' => true], [$this->k->size, $this->k->ship, $this->k->cost, $this->k->team])])->assertOk();
    $pending = collect($res->json('pending'))->keyBy('title');
    expect($pending->keys()->all())->toEqualCanonicalizing(['¿Hasta cuánto puedo bajar?', '¿Quién atiende los reclamos?'])
        ->and($res->json('counts'))->toBe(['on' => 2, 'held' => 0, 'off' => 3])
        ->and($this->k->cost->refresh()->public_at)->toBeNull()
        ->and($this->k->size->refresh()->public_slug)->toBe('puedo-cambiar-la-talla');

    // Leer otra cosa no vale: hay que haber leído lo que trae.
    $this->putJson("{$this->api}/items", ['items' => [['id' => $this->k->team->publicId(), 'show' => true, 'reviewed' => ['email:000000000000']]]])->assertOk()->assertJsonCount(1, 'pending');
    $this->putJson("{$this->api}/items", ['items' => [['id' => $this->k->team->publicId(), 'show' => true, 'reviewed' => array_column($pending['¿Quién atiende los reclamos?']['findings'], 'mark')]]])->assertOk()->assertJsonPath('pending', [])->assertJsonPath('counts.on', 3);
    expect(hlpChoose($this)['¿Quién atiende los reclamos?'])->toMatchArray(['state' => 'on', 'findings' => []]);

    // Queda dicho quién la mostró.
    expect(DB::table('audit_logs')->where('action', 'agent.help_shown')->pluck('user_id')->unique()->all())->toBe([$this->owner->id]);
});

it('una respuesta se lee entera antes de mostrarla, con lo que trae', function () {
    hlpProfile($this, ['shipping' => "Enviamos con dos transportadoras.\n\nA Pasto llega en 5 días."]);
    $team = $this->k->team->publicId();
    $this->getJson("{$this->api}/items/{$team}")->assertOk()->assertJsonPath('item.id', $team)->assertJsonPath('item.body', 'Escríbele a carolina.perez@gmail.com')
        ->assertJsonPath('item.findings.0.text', 'carolina.perez@gmail.com')->assertJsonPath('item.state', 'off');
    $this->getJson("{$this->api}/items/profile:shipping")->assertOk()->assertJsonPath('item.title', '¿Cómo son los envíos?')->assertJsonPath('item.body', "Enviamos con dos transportadoras.\n\nA Pasto llega en 5 días.");
    // Lo que no se puede mostrar o no existe dice lo mismo.
    foreach (['profile:about', 'profile:returns', 'kns_01MAM43NJH52JYTKZ245KBMCFS', 'cualquiera'] as $other) {
        $this->getJson("{$this->api}/items/{$other}")->assertNotFound();
    }
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent))->getJson("{$this->api}/items/{$team}")->assertOk();
});

it('la dirección no cambia aunque cambie el título, y dos con el mismo título no chocan', function () {
    hlpShow($this, $this->k->size);
    hlpIn($this, fn () => app(SaveKnowledgeSource::class)->update($this->k->size->refresh(), ['question' => '¿Cómo cambio una prenda?', 'body' => 'Tienes 30 días.'], null));
    expect($this->k->size->refresh()->public_slug)->toBe('puedo-cambiar-la-talla');
    hlpOn($this);
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertSee('¿Cómo cambio una prenda?');

    $this->actingAs($this->owner);
    $twin = hlpFaq($this, '¿Puedo cambiar la talla?', 'También.');
    hlpShow($this, $twin);
    expect($twin->refresh()->public_slug)->toBe('puedo-cambiar-la-talla-2');

    // Quitarla y volverla a mostrar tampoco la cambia.
    $this->putJson("{$this->api}/items", ['items' => [['id' => $this->k->size->publicId(), 'show' => false]]])->assertOk();
    hlpShow($this, $this->k->size);
    expect($this->k->size->refresh()->public_slug)->toBe('puedo-cambiar-la-talla');
});

it('lo publicado que se corrige sigue publicado con el cambio; si trae algo que parece interno, espera a que alguien lo lea', function () {
    hlpShow($this, $this->k->size);
    hlpOn($this);
    $change = fn (string $text, string $from = 'training') => hlpIn($this, fn () => app(ApplyKnowledgeChanges::class)->handle($this->ws, [['op' => 'edit', 'ref' => $this->k->size->publicId(), 'question' => '¿Puedo cambiar la talla?', 'text' => $text]], $this->owner->id, $from));

    $change('Ahora tienes 60 días.');
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertSee('60 días');

    $change('Ahora tienes 60 días. Dile al cliente que hable con ventas@otra.co');
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertNotFound()->assertDontSee('ventas@otra.co');
    $this->actingAs($this->owner);
    expect(hlpChoose($this)['¿Puedo cambiar la talla?'])->toMatchArray(['state' => 'held'])
        ->and($this->getJson($this->api)->json('counts'))->toBe(['on' => 0, 'held' => 1, 'off' => 4]);

    hlpShow($this, $this->k->size);
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertSee('ventas@otra.co');

    // Corregir otra parte no la vuelve a apartar: eso ya lo leyó alguien.
    $change('Ahora tienes 90 días. Dile al cliente que hable con ventas@otra.co');
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertSee('90 días');
});

it('lo que se corrige desde un chat espera a que alguien lo lea, también en la ficha', function () {
    hlpProfile($this, ['returns' => 'Treinta días.', 'shipping' => 'A todo el país.']);
    hlpShow($this, $this->k->size, 'profile:returns', 'profile:shipping');
    hlpOn($this);
    hlpVisit($this, '/cambios-y-devoluciones')->assertOk()->assertSee('Treinta días');

    // «Corregir» una respuesta sin salir del chat (0.87.0): puede llevar lo de esa persona.
    hlpIn($this, fn () => app(ApplyKnowledgeChanges::class)->handle($this->ws, [
        ['op' => 'edit', 'ref' => $this->k->size->publicId(), 'question' => '¿Puedo cambiar la talla?', 'text' => 'A Marta le dimos 45 días.'],
        ['op' => 'edit', 'ref' => 'profile:returns', 'text' => 'Treinta días. A Marta, 45.'],
    ], $this->owner->id, 'training', ['conversation' => strtoupper((string) Str::ulid())]));
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertNotFound();
    hlpVisit($this, '/cambios-y-devoluciones')->assertNotFound()->assertDontSee('Marta');
    // Lo que no cambió sigue ahí.
    hlpVisit($this, '/envios')->assertOk();
    $this->actingAs($this->owner);
    expect(hlpChoose($this)['¿Cómo son los cambios y las devoluciones?'])->toMatchArray(['state' => 'held'])
        ->and(hlpChoose($this)['¿Cómo son los cambios y las devoluciones?']['findings'][0])->toMatchArray(['kind' => 'chat', 'why' => 'Salió de un chat: puede tener un dato de esa persona.']);
    hlpShow($this, 'profile:returns');
    hlpVisit($this, '/cambios-y-devoluciones')->assertOk()->assertSee('A Marta, 45');
});

it('ordenar lo que sabe no la aparta, salvo que le junte algo que salió de un chat', function () {
    hlpShow($this, $this->k->size);
    hlpOn($this);
    $twin = hlpFaq($this, '¿Cambian tallas?', 'Sí, 30 días.');
    $order = fn (array $changes) => hlpIn($this, fn () => app(ApplyKnowledgeChanges::class)->handle($this->ws, $changes, $this->owner->id, 'review'));
    $edit = fn (string $text): array => ['op' => 'edit', 'ref' => $this->k->size->publicId(), 'question' => '¿Puedo cambiar la talla?', 'text' => $text];

    $order([['op' => 'delete', 'ref' => $twin->publicId()], $edit('Sí, 30 días con la factura.')]);
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertSee('con la factura');

    // Una pregunta que se le enseñó desde un chat, y una regla que aprendió de lo que contestó el equipo.
    $chat = hlpFaq($this, '¿Y si perdí la factura?', 'A doña Rosa se la cambiamos sin factura.', ['from_chat' => true]);
    $order([['op' => 'delete', 'ref' => $chat->publicId()], $edit('Sí, 30 días. A doña Rosa, sin factura.')]);
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertNotFound();
    $this->actingAs($this->owner);
    hlpShow($this, $this->k->size);
    $rule = hlpIn($this, fn () => app(SaveAgentLesson::class)->create($this->ws->id, 'Si es talla única, ofrece otra prenda.', 'active', 'team_reply'));
    $order([['op' => 'delete', 'ref' => $rule->publicId()], $edit('Sí, 30 días. Si es talla única, otra prenda.')]);
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertNotFound();
});

it('lo que se le enseña desde un chat se lee antes de mostrarlo', function () {
    $gap = hlpIn($this, fn () => app(RecordKnowledgeGap::class)->handle($this->ws->id, '¿El pedido de Marta ya salió?'));
    $this->postJson("/api/w/{$this->ws->publicId()}/agent/knowledge/gaps/{$gap->publicId()}/answer", ['answer' => 'Sale mañana.'])->assertOk();
    expect(hlpChoose($this)['¿El pedido de Marta ya salió?'])->toMatchArray(['state' => 'off'])
        ->and(array_column(hlpChoose($this)['¿El pedido de Marta ya salió?']['findings'], 'kind'))->toBe(['chat']);
});

it('la que reemplaza a una publicada queda en su dirección; si trae algo por leer, espera', function () {
    hlpShow($this, $this->k->size, $this->k->ship);
    hlpOn($this);
    $api = "/api/w/{$this->ws->publicId()}/agent/knowledge/sources";
    $new = $this->postJson($api, ['kind' => 'faq', 'question' => '¿Cuántos días tengo para cambiar?', 'body' => 'Ahora son 60 días.', 'replaces' => [$this->k->size->publicId()]])->assertCreated()->json('source');
    expect($new['help'])->toMatchArray(['state' => 'on', 'topic' => 'cambios']);
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertSee('¿Cuántos días tengo para cambiar?')->assertSee('Ahora son 60 días.');

    $this->actingAs($this->owner);
    $held = $this->postJson($api, ['kind' => 'faq', 'question' => '¿Envían a San Andrés?', 'body' => 'Pregúntale a bodega@otra.co', 'replaces' => [$this->k->ship->publicId()]])->assertCreated()->json('source');
    expect($held['help'])->toMatchArray(['state' => 'held', 'url' => null]);
    hlpVisit($this, '/hacen-envios-a-todo-el-pais')->assertNotFound();
});

it('deshacer una corrección trae de vuelta la respuesta con su dirección, aunque otra la haya tomado', function () {
    hlpShow($this, $this->k->size);
    hlpOn($this);
    $row = $this->k->size->refresh()->getRawOriginal();
    hlpIn($this, fn () => app(SaveKnowledgeSource::class)->delete($this->k->size));
    $other = hlpFaq($this, '¿Puedo cambiar la talla?', 'Con factura.');
    hlpShow($this, $other);
    expect($other->refresh()->public_slug)->toBe('puedo-cambiar-la-talla');
    hlpIn($this, fn () => (new KnowledgeSource)->setRawAttributes($row)->save());
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertOk()->assertSee('Con factura');
    hlpVisit($this, '/puedo-cambiar-la-talla-2')->assertOk()->assertSee('30 días');
});

it('se muestra o se quita al guardar la pregunta, con un solo «Guardar»', function () {
    $api = "/api/w/{$this->ws->publicId()}/agent/knowledge/sources";
    $new = $this->postJson($api, ['kind' => 'faq', 'question' => '¿Hacen velas a pedido?', 'body' => 'Sí, desde 20 unidades.', 'help' => ['show' => true, 'topic' => 'pedidos']])->assertCreated()->json('source');
    expect($new['help'])->toMatchArray(['state' => 'on', 'topic' => 'pedidos']);

    // Con algo por leer no guarda nada: dice qué encontró, y se acepta o se corrige.
    $body = ['question' => '¿Hacen velas a pedido?', 'body' => 'Sí. A nosotros nos cuestan 8.500.', 'help' => ['show' => true, 'topic' => 'pedidos']];
    $res = $this->postJson("{$api}/{$new['id']}", $body)->assertStatus(422)->assertJsonPath('errors.help.0', 'Lee lo que encontramos antes de mostrarla: cualquiera la va a poder ver.');
    expect($res->json('findings.0'))->toMatchArray(['kind' => 'cost'])
        ->and(hlpIn($this, fn () => KnowledgeSource::findByPublicId($new['id'])->body))->toBe('Sí, desde 20 unidades.');
    $this->postJson("{$api}/{$new['id']}", array_replace_recursive($body, ['help' => ['reviewed' => array_column($res->json('findings'), 'mark')]]))->assertOk()->assertJsonPath('source.help.state', 'on');

    $this->postJson("{$api}/{$new['id']}", ['body' => 'Sí.', 'help' => ['show' => false]])->assertOk()->assertJsonPath('source.help.state', 'off')->assertJsonPath('source.body', 'Sí.');
    // Sin decir nada de la página, no cambia.
    $this->postJson("{$api}/{$new['id']}", ['body' => 'Sí, claro.', 'help' => ['show' => true]])->assertOk();
    $this->postJson("{$api}/{$new['id']}", ['body' => 'Sí, por supuesto.'])->assertOk()->assertJsonPath('source.help.state', 'on')->assertJsonPath('source.help.topic', 'pedidos');

    // Sin elegir tema, va al que parece por lo que dice; «Otras preguntas» se elige a propósito.
    $auto = fn (array $help) => $this->postJson($api, ['kind' => 'faq', 'question' => '¿Cuánto tarda el envío a Pasto?', 'body' => 'Cinco días hábiles.', 'help' => ['show' => true] + $help])->assertCreated()->json('source.help.topic');
    expect($auto([]))->toBe('envios')->and($auto(['topic' => 'otras']))->toBeNull();
});

it('quitar algo de la página no se lo quita al agente, y borrarlo de la biblioteca lo quita de la página', function () {
    hlpShow($this, $this->k->size, $this->k->ship);
    hlpOn($this);
    $this->putJson("{$this->api}/items", ['items' => [['id' => $this->k->size->publicId(), 'show' => false]]])->assertOk()->assertJsonPath('counts.on', 1);
    hlpVisit($this, '/puedo-cambiar-la-talla')->assertNotFound()->assertDontSee('30 días');
    expect(hlpIn($this, fn () => KnowledgeSource::query()->find($this->k->size->id)))->not->toBeNull();

    hlpIn($this, fn () => app(SaveKnowledgeSource::class)->delete($this->k->ship->refresh()));
    hlpVisit($this, '/hacen-envios-a-todo-el-pais')->assertNotFound();
});

it('los temas se cambian de nombre, se ordenan, se agregan y se quitan sin que se pierda una respuesta', function () {
    hlpShow($this, $this->k->size, $this->k->care);
    $topics = $this->getJson($this->api)->json('settings.topics');
    expect(array_column($topics, 'key'))->toBe(['envios', 'cambios', 'pagos', 'pedidos', 'citas', 'horarios']);

    $saved = $this->putJson($this->api, ['on' => true, 'topics' => [['key' => null, 'name' => 'Cuidados de tu vela'], ['key' => 'cambios', 'name' => 'Cambios'], ['key' => null, 'name' => 'Cambios']]])->assertOk()->json('settings.topics');
    expect($saved)->toBe([['key' => 'cuidados-de-tu-vela', 'name' => 'Cuidados de tu vela'], ['key' => 'cambios', 'name' => 'Cambios'], ['key' => 'cambios-2', 'name' => 'Cambios']]);
    $this->putJson("{$this->api}/items", ['items' => [['id' => $this->k->care->publicId(), 'topic' => 'cuidados-de-tu-vela']]])->assertOk();
    hlpVisit($this)->assertOk()->assertSeeInOrder(['Cuidados de tu vela', 'Cómo cuidar tu vela', 'Cambios', '¿Puedo cambiar la talla?'])->assertDontSee('Pagos');

    // Al quitar el tema, sus respuestas pasan a «Otras preguntas».
    $this->actingAs($this->owner)->putJson($this->api, ['topics' => [['key' => 'cuidados-de-tu-vela', 'name' => 'Cuidados']]])->assertOk();
    hlpVisit($this)->assertOk()->assertSeeInOrder(['Cuidados', 'Cómo cuidar tu vela', 'Otras preguntas', '¿Puedo cambiar la talla?']);
});

it('un tema sin nombre, repetido o demasiado largo se dice sin tecnicismos', function () {
    $this->putJson($this->api, ['topics' => [['key' => null, 'name' => '']]])->assertStatus(422)->assertJsonValidationErrors('topics.0.name');
    $this->putJson($this->api, ['topics' => array_map(fn (int $i): array => ['key' => null, 'name' => "Tema {$i}"], range(1, 21))])->assertStatus(422)->assertJsonPath('errors.topics.0', 'Puedes tener hasta 20 temas.');
    $this->putJson("{$this->api}/items", ['items' => [['id' => $this->k->size->publicId(), 'show' => true, 'topic' => 'no-existe']]])->assertStatus(422)->assertJsonPath('errors.items.0', 'Ese tema ya no existe. Recarga la página y elige otro.');
});

it('quien usa la bandeja la ve; cambiarla, solo quien administra el agente', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson($this->api)->assertOk()->assertJsonPath('can_manage', false);
    $this->actingAs($agent)->getJson("{$this->api}/items")->assertOk();
    $this->actingAs($agent)->putJson($this->api, ['on' => true])->assertForbidden();
    $this->actingAs($agent)->putJson("{$this->api}/items", ['items' => [['id' => $this->k->size->publicId(), 'show' => true]]])->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/preview", [])->assertForbidden();
});

it('mil preguntas se muestran de un toque', function () {
    $rows = array_map(fn (int $i): array => ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'kind' => 'faq', 'status' => 'ready', 'title' => "¿Pregunta {$i}?", 'question' => "¿Pregunta {$i}?", 'body' => "Respuesta {$i} sobre el envío.", 'bytes' => 1, 'chunks_count' => 1, 'words' => 5, 'created_at' => now(), 'updated_at' => now()], range(1, 1000));
    foreach (array_chunk($rows, 250) as $chunk) {
        DB::table('knowledge_sources')->insert($chunk);
    }
    DB::enableQueryLog();
    $this->putJson("{$this->api}/items", ['items' => array_map(fn (array $r): array => ['id' => 'kns_'.$r['id'], 'show' => true], $rows)])->assertOk()->assertJsonPath('counts.on', 1000);
    expect(count(DB::getQueryLog()))->toBeLessThan(60);
    hlpOn($this);
    hlpVisit($this)->assertOk()->assertSee('Ver las 1.000');
    DB::flushQueryLog();
    $start = microtime(true);
    hlpVisit($this, '?q=pregunta+777')->assertOk()->assertSee('¿Pregunta 777?');
    expect(microtime(true) - $start)->toBeLessThan(1.0)->and(count(DB::getQueryLog()))->toBeLessThan(25);
});

it('cada respuesta dice si está a la vista desde la misma lista de la biblioteca', function () {
    hlpShow($this, $this->k->size);
    hlpOn($this);
    $sources = collect($this->getJson("/api/w/{$this->ws->publicId()}/agent/knowledge")->assertOk()->json('sources'))->keyBy('id');
    expect($sources[$this->k->size->publicId()]['help'])->toMatchArray(['state' => 'on', 'topic' => 'cambios'])
        ->and($sources[$this->k->size->publicId()]['help']['url'])->toEndWith('/ayuda/puedo-cambiar-la-talla')
        ->and($sources[$this->k->cost->publicId()]['help'])->toMatchArray(['state' => 'off', 'url' => null]);
    expect(hlpIn($this, fn () => HelpItems::find($this->ws, $this->k->size->publicId()))->visible())->toBeTrue();
});

it('sin publicar la página nadie da una dirección que no abre: ni la lista, ni la biblioteca, ni la ficha', function () {
    hlpProfile($this, ['shipping' => 'Enviamos con dos transportadoras.']);
    hlpShow($this, $this->k->size, 'profile:shipping');
    $id = $this->k->size->publicId();
    $api = "/api/w/{$this->ws->publicId()}/agent/knowledge";
    $urls = function () use ($id, $api): array {
        $knowledge = $this->getJson($api)->assertOk()->json();

        return [collect($this->getJson("{$this->api}/items")->json('items'))->firstWhere('id', $id)['url'], collect($knowledge['sources'])->firstWhere('id', $id)['help']['url'], $knowledge['help_profile']['shipping']['url'],
            $this->getJson("{$api}/sources/{$id}")->assertOk()->json('source.help.url')];
    };
    expect($urls())->toBe([null, null, null, null]);
    hlpOn($this);
    expect(array_filter($urls()))->toHaveCount(4);
});

it('al lado de la ficha se dice qué políticas están en la página', function () {
    hlpProfile($this, ['shipping' => 'Enviamos con dos transportadoras.', 'returns' => 'Treinta días.', 'about' => 'Vendemos velas.']);
    hlpOn($this);
    $api = "/api/w/{$this->ws->publicId()}/agent/knowledge?view=draft";
    $this->getJson($api)->assertOk()->assertJsonPath('help_profile', []);
    hlpShow($this, 'profile:shipping');
    $help = $this->getJson($api)->assertOk()->json('help_profile');
    expect(array_keys($help))->toBe(['shipping'])->and($help['shipping'])->toMatchArray(['state' => 'on', 'topic' => 'envios'])->and($help['shipping']['url'])->toEndWith('/ayuda/envios');

    // Con algo por leer deja de verse, y también se dice.
    hlpProfile($this, ['shipping' => 'Enviamos con dos transportadoras. Nuestro costo es de 8.500.']);
    expect($this->getJson($api)->json('help_profile.shipping'))->toMatchArray(['state' => 'held', 'url' => null]);
});
