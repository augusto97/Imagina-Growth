<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFormFixtures.php';

uses(MessagingFixtures::class);

/*
 * La página del caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §4): días después la persona abre su enlace y entiende en qué va, agrega algo, dice
 * que no quedó resuelto o lo califica. Sin cuenta, y sin que salga nada suyo ni del equipo.
 */

beforeEach(function () {
    casSetup($this);
    Storage::fake('local');
});

/** Lo que manda un botón de la página. */
function cfoAct($test, SupportCase $case, string $action, array $data = [], bool $json = false): TestResponse
{
    return $test->post(cfoPage($test, $case).'/'.$action, $data + ['t' => $test->stamp ??= cfoStamp($test)], $json ? ['Accept' => 'application/json'] : []);
}

it('dice en qué va, para cuándo se responde y lo que se le ha escrito, sin nada suyo ni del equipo', function () {
    $case = cfoCase($this, ['reference' => '#77', 'sender' => ['name' => 'Luz Marina', 'email' => 'luz@ejemplo.com', 'phone' => null]]);
    $page = $this->get(cfoPage($this, $case))->assertOk()->assertSee('Caso 1001')->assertSee('Reclamo')->assertSee('Ya lo recibimos.')->assertSee('26 de enero')->assertSee('El pedido llegó con la tapa rota')->assertSee('77')
        ->assertSee('Superintendencia de Industria y Comercio');
    expect($page->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')->and($page->headers->get('Cache-Control'))->toContain('no-store')->and($page->headers->get('Referrer-Policy'))->toBe('no-referrer');

    $this->travelTo(now()->addDay());
    casDo($this, fn (CaseDesk $d) => $d->review($case, $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->note(casNow($this, $case), 'Este cliente siempre se queja.', [], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->tell(casNow($this, $case), 'Ya hablamos con la transportadora.', [], $this->owner->id));
    $page = $this->get(cfoPage($this, $case))->assertSee('En revisión')->assertSee('Lo estamos revisando.')->assertSee('Ya hablamos con la transportadora.')->assertSee('Empezamos a revisarlo')->assertSee('5 de enero a las 8:00 a. m.')->getContent();
    // Sin los sellos ni las claves: son letras al azar y alguna vez traen «Ana».
    $page = (string) preg_replace('/[A-Za-z0-9+\/=_-]{24,}/', '', (string) $page);
    foreach (['siempre se queja', 'Ana', 'Luz', 'ana@ejemplo', 'luz@ejemplo', '300 123', '3001234567', (string) $this->owner->name, (string) $this->owner->email] as $private) {
        expect($page)->not->toContain($private);
    }

    // Se le espera algo: lo que se le pidió va junto a donde lo contesta.
    casDo($this, fn (CaseDesk $d) => $d->wait(casNow($this, $case), 'customer', null, $this->owner->id));
    $page = $this->get(cfoPage($this, $case))->assertSee('Falta algo tuyo')->assertSee('Agrega lo que falta')->getContent();
    expect(substr_count($page, 'Ya hablamos con la transportadora.'))->toBe(2)->and(strpos($page, 'Agrega lo que falta'))->toBeLessThan(strpos($page, 'En qué va'));
});

it('un caso que abrió el equipo no muestra lo que escribió el equipo', function () {
    $case = casOpen($this, ['what' => 'Cliente furioso, llamar con cuidado.', 'known' => true]);
    $this->get(cfoPage($this, $case))->assertOk()->assertSee('Abrimos tu caso')->assertDontSee('furioso');
});

it('si se pasó la fecha lo dice, y no la esconde', function () {
    $case = cfoCase($this);
    $this->travelTo(now()->addDays(40));
    $this->get(cfoPage($this, $case))->assertOk()->assertSee('Te íbamos a responder a más tardar el 26 de enero y todavía estamos en eso.');
});

it('agrega algo con una foto, y dos toques o una red cortada no lo repiten', function () {
    $case = cfoCase($this);
    casDo($this, fn (CaseDesk $d) => $d->wait($case, 'customer', null, $this->owner->id));
    $key = cfoUpload($this, cfoPhoto('lote.jpg'), cfoPage($this, $case).'/archivo')->assertOk()->json('key');

    $sent = ['body' => 'El lote es el 4471.', 'files' => [$key]];
    cfoAct($this, $case, 'agregar', $sent)->assertStatus(303)->assertRedirect(cfoPage($this, $case).'?hecho=agregado');
    // El servidor lo guardó y la persona no alcanzó a ver la respuesta: lo envía otra vez, y su foto ya no está donde estaba.
    cfoAct($this, $case, 'agregar', $sent, json: true)->assertOk()->assertJsonPath('url', cfoPage($this, $case).'?hecho=agregado');
    expect(casHistory($case))->toBe(['opened', 'waiting', 'added', 'reviewing'])->and(casNow($this, $case)->status)->toBe('reviewing')->and(DB::table('support_case_files')->count())->toBe(1);

    $page = $this->get(cfoPage($this, $case).'?hecho=agregado')->assertSee('Listo, lo agregamos a tu caso.')->assertSee('El lote es el 4471.')->assertSee('lote.jpg')->getContent();
    preg_match('#/archivo/cfi_\w+\?ver=1#', $page, $m);
    $this->get(cfoPage($this, $case).$m[0])->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    // Otra cosa con el mismo formulario abierto sí es otra.
    cfoAct($this, $case, 'agregar', ['body' => 'Y también le falta la tapa.'])->assertStatus(303);
    expect(casHistory($case))->toContain('added')->toHaveCount(5);
});

it('sin escribir nada, o con algo que no se puede subir, lo dice y no pierde lo escrito', function () {
    $case = cfoCase($this);
    cfoAct($this, $case, 'agregar')->assertStatus(422)->assertSee('Escribe algo o sube un archivo.');
    cfoAct($this, $case, 'agregar', ['body' => 'Va la factura.', 'photos' => [cfoFile('factura.jpg', "MZ\x90\x00".str_repeat('a', 200))]])->assertStatus(422)->assertSee('Ese archivo no se puede subir.')->assertSee('Va la factura.');
    cfoAct($this, $case, 'agregar', ['body' => str_repeat('a', 5001)], json: true)->assertStatus(422)->assertJsonPath('error', 'Es muy largo. Resúmelo o sube el resto en un PDF.');
    expect(casHistory($case))->toBe(['opened']);
});

it('resuelto: ve la respuesta, lo califica con un toque y dice que no quedó resuelto hasta siete días después', function () {
    $case = cfoCase($this);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te devolvimos el dinero.', [], true, $this->owner->id));
    $page = $this->get(cfoPage($this, $case))->assertSee('Nuestra respuesta')->assertSee('Te devolvimos el dinero.')->assertSee('¿Cómo te atendimos?')->assertSee('hasta el 11 de enero')->assertDontSee('¿Qué quieres agregar?')->getContent();
    expect(substr_count($page, 'Te devolvimos el dinero.'))->toBe(1, 'la respuesta se lee una vez');

    cfoAct($this, $case, 'calificar', ['rating' => 4])->assertStatus(303);
    cfoAct($this, $case, 'calificar', ['rating' => 9])->assertStatus(422)->assertSee('Elige de 1 a 5.');
    $this->get(cfoPage($this, $case).'?hecho=calificado')->assertSee('Lo calificaste con 4 de 5')->assertSee('Gracias por calificarlo.');

    cfoAct($this, $case, 'reabrir', ['body' => ''])->assertStatus(422)->assertSee('Cuéntanos qué pasó.');
    cfoAct($this, $case, 'reabrir', ['body' => 'No me ha llegado el dinero.'])->assertStatus(303)->assertRedirect(cfoPage($this, $case).'?hecho=abierto');
    $this->get(cfoPage($this, $case))->assertSee('No me ha llegado el dinero.')->assertSee('Lo volvimos a abrir.')->assertSee('Dijiste que no quedó resuelto')->assertDontSee('Lo calificaste con 4 de 5 ·');
    expect(casNow($this, $case)->status)->toBe('reviewing')->and(casNow($this, $case)->number)->toBe(1001);
});

it('si el caso cambió mientras escribía, se lo dice y le devuelve el texto', function () {
    $case = cfoCase($this);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], true, $this->owner->id));
    cfoAct($this, $case, 'agregar', ['body' => 'Se me olvidó decir algo.'])->assertStatus(409)->assertSee('Este caso ya tiene respuesta.')->assertSee('Se me olvidó decir algo.')->assertSee('<details id="reabrir" open>', false);
    cfoAct($this, $case, 'agregar', ['body' => 'Se me olvidó decir algo.'], json: true)->assertStatus(409)->assertJsonPath('moved', true);
});

it('pasados los siete días abre otro que dice de cuál viene, y es uno solo aunque toque dos veces', function () {
    $case = cfoCase($this, ['sender' => ['name' => 'Luz', 'email' => 'luz@ejemplo.com', 'phone' => null]]);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], true, $this->owner->id));
    $this->travelTo(now()->addDays(10));
    $this->get(cfoPage($this, $case))->assertSee('Abrir otro caso')->assertDontSee('No quedó resuelto</summary>', false);
    cfoAct($this, $case, 'reabrir', ['body' => 'Volvió a pasar.'])->assertStatus(409)->assertSee('Ya pasaron los siete días')->assertSee('Volvió a pasar.');

    $first = cfoAct($this, $case, 'otro', ['body' => 'Volvió a pasar.'])->assertStatus(303)->headers->get('Location');
    $again = cfoAct($this, $case, 'otro', ['body' => 'Volvió a pasar.'])->assertStatus(303)->headers->get('Location');
    [$old, $new] = cfoCases($this);
    expect($again)->toBe($first)->and(cfoCases($this))->toHaveCount(2)->and($new->parent_id)->toBe($old->id)->and($new->known)->toBeFalse()->and($new->sender['email'])->toBe('luz@ejemplo.com')
        ->and($first)->toEndWith(cfoPage($this, $new).'?nuevo=1');
    $this->get($first)->assertOk()->assertSee('Caso 1002')->assertSeeInOrder(['Viene del caso', '1001']);
});

it('anulado: dice por qué y deja abrir otro', function () {
    $case = cfoCase($this);
    casDo($this, fn (CaseDesk $d) => $d->cancel($case, 'Es el mismo caso 1000.', $this->owner->id));
    $this->get(cfoPage($this, $case))->assertOk()->assertSee('Este caso se anuló.')->assertSee('Es el mismo caso 1000.')->assertDontSee('En qué va')->assertSee('Abrir otro caso');
    cfoAct($this, $case, 'reabrir', ['body' => 'No.'])->assertStatus(409);
});

it('el enlace no se adivina, no sirve en otro negocio y se apaga cuando la persona pide borrar sus datos', function () {
    $case = cfoCase($this);
    $token = casIn($this, fn () => CaseLink::token($case));
    $other = $this->workspaceFor($this->userWith2fa());
    $this->get('/p/'.$other->publicId().'/caso/'.$token)->assertNotFound()->assertDontSee('1001');
    $this->get(cfoBase($this).'/caso/'.substr($token, 0, 26).str_repeat('0', 38))->assertNotFound();
    $this->get(cfoBase($this).'/caso/abc')->assertNotFound()->assertSee('El enlace puede estar incompleto')->assertSee('https://wa.me/573000000000', false);
    $this->post('/p/'.$other->publicId().'/caso/'.$token.'/agregar', ['body' => 'Hola'])->assertNotFound();

    casIn($this, fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->refresh()));
    $this->get(cfoBase($this).'/caso/'.$token)->assertNotFound()->assertDontSee('tapa rota');
    $this->post(cfoBase($this).'/caso/'.$token.'/agregar', ['body' => 'Hola'])->assertNotFound();
});

it('el archivo de un caso solo se ve con el enlace de ese caso, y nunca el que es del equipo', function () {
    [$mine, $other] = [cfoCase($this), cfoCase($this, ['what' => 'Otro.', 'contact' => casPerson($this, 'Pablo', '+573002223344')])];
    casDo($this, fn (CaseDesk $d) => $d->tell($mine, 'Tu factura.', [cfoPdf('factura.pdf')], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->note(casNow($this, $mine), 'Interno.', [cfoPdf('interno.pdf')], $this->owner->id));
    [$shown, $hidden] = casIn($this, fn () => casNow($this, $mine)->files()->orderBy('id')->get()->map->publicId()->all());

    $this->get(cfoPage($this, $mine).'/archivo/'.$shown)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get(cfoPage($this, $mine).'/archivo/'.$hidden)->assertNotFound();
    $this->get(cfoPage($this, $other).'/archivo/'.$shown)->assertNotFound();
    $this->get(cfoPage($this, $mine))->assertSee('factura.pdf')->assertDontSee('interno.pdf');
});

it('sigue abriendo con el formulario apagado y aunque esa tienda ya no esté conectada', function () {
    $case = cfoCase($this);
    $page = cfoPage($this, $case);
    CaseForm::save($this->ws, ['on' => false]);
    $this->get($page)->assertOk();
    Site::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->update(['status' => Site::STATUS_DISCONNECTED]);
    $this->get($page)->assertOk()->assertSee('Caso 1001');
    Workspace::query()->whereKey($this->ws->id)->update(['status' => 'closed']);
    $this->get($page)->assertNotFound();
});

it('tope por caso y día: quien tiene el enlace no lo llena', function () {
    config(['igr-public.cases.actions_per_case_per_day' => 2]);
    $case = cfoCase($this);
    cfoAct($this, $case, 'agregar', ['body' => 'Uno.'])->assertStatus(303);
    cfoAct($this, $case, 'agregar', ['body' => 'Dos.'])->assertStatus(303);
    cfoAct($this, $case, 'agregar', ['body' => 'Tres.'])->assertStatus(429)->assertSee('Hoy ya agregaste muchas cosas')->assertSee('Tres.');
});
