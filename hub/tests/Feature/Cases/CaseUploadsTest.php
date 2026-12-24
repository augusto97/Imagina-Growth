<?php

use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Support\CaseUploads;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFormFixtures.php';

uses(MessagingFixtures::class);

/*
 * Lo que se sube desde una página pública (0.91.0, `CaseUploads`): cada archivo va solo y se revisa por dentro, uno que no se envía se borra, y
 * nadie llena el disco ni guarda algo que se pueda ejecutar.
 */

beforeEach(function () {
    casSetup($this);
    cfoOn($this);
});

/** Lo que hay guardado mientras se envía. */
function cfoWaiting(): array
{
    return Storage::disk('local')->allFiles(CaseUploads::DIR);
}

/** Los que quedaron en los casos, con el nombre que ve el equipo. */
function cfoNames(): array
{
    return SupportCaseFile::withoutWorkspaceScope()->orderBy('id')->get()->pluck('name')->all();
}

it('una foto y un PDF suben solos y quedan en el caso al enviarlo', function () {
    $photo = cfoUpload($this, cfoPhoto('IMG 2031.jpg'))->assertOk()->json();
    $pdf = cfoUpload($this, cfoPdf('Factura marzo.pdf'))->assertOk()->json();
    expect($photo)->toMatchArray(['name' => 'IMG 2031.jpg', 'locked' => false])->and($photo['size'])->toContain('KB')->and($photo['key'])->not->toContain('cases-tmp')->and(cfoWaiting())->toHaveCount(2)
        ->and(array_filter(cfoWaiting(), fn (string $p) => str_contains($p, 'IMG')))->toBe([], 'en el disco va con un nombre al azar');

    cfoSend($this, ['files' => [$photo['key'], $pdf['key']]])->assertStatus(303);
    expect(cfoWaiting())->toBe([])->and(cfoNames())->toBe(['IMG 2031.jpg', 'Factura marzo.pdf'])->and(Storage::disk('local')->allFiles('cases'))->toHaveCount(2);
});

it('el tipo sale de lo que hay adentro: nada disfrazado, nada que se ejecute y con palabras claras', function (string $name, string $content, string $says) {
    cfoUpload($this, cfoFile($name, $content))->assertStatus(422)->assertJsonPath('error', $says);
    expect(cfoWaiting())->toBe([]);
})->with([
    'un programa que dice ser foto' => ['foto.jpg', "MZ\x90\x00".str_repeat("\x00", 300), 'Ese archivo no se puede subir. Usa una foto o un PDF.'],
    'una página web que dice ser PDF' => ['factura.pdf', '<!DOCTYPE html><html><script>alert(1)</script></html>', 'Ese archivo no se puede subir. Usa una foto o un PDF.'],
    'PHP' => ['foto.jpg', '<?php system($_GET["x"]);', 'Ese archivo no se puede subir. Usa una foto o un PDF.'],
    'un dibujo con código' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'Ese archivo no se puede subir. Usa una foto o un PDF.'],
    'la foto de un iPhone' => ['IMG_1.heic', "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\x00", 200), 'Esa foto está en un formato que otros equipos no abren (HEIC). Tómale una captura de pantalla y sube la captura.'],
]);

it('uno muy pesado se rechaza diciendo cuánto cabe, y un PDF con clave se recibe con un aviso', function () {
    cfoUpload($this, cfoFile('foto.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF".str_repeat('a', 10 * 1024 * 1024 + 1)))->assertStatus(422)->assertJsonPath('error', 'Ese archivo pesa más de 10 MB. Sube uno más liviano.');
    cfoUpload($this, cfoPdf('extracto.pdf', locked: true))->assertOk()->assertJsonPath('locked', true);
    // Sin JavaScript el aviso sale en la página del caso.
    $url = cfoSend($this, ['photos' => [cfoPdf('extracto.pdf', locked: true)]])->assertStatus(303)->headers->get('Location');
    expect($url)->toEndWith('?nuevo=1&pdf=1');
    $this->get($url)->assertSee('Un PDF que subiste está protegido.');
});

it('los nombres quedan limpios', function (string $name) {
    $photo = cfoPhoto();
    $kept = cfoUpload($this, cfoFile($name, (string) file_get_contents($photo->getRealPath())))->assertOk()->json('name');
    expect($kept)->not->toContain('/')->not->toContain('\\')->not->toContain('<')->not->toContain("\u{202E}")->not->toContain("\n")->toEndWith('.jpg');
})->with(['../../../etc/passwd.jpg', "foto\u{202E}gpj.exe.jpg", "linea\nnueva.jpg", '<img src=x>.jpg', str_repeat('a', 300).'.jpg', '.jpg']);

it('una clave sirve en su página y en su negocio, por unas horas y sin tocarla', function () {
    $key = cfoUpload($this, cfoPhoto())->json('key');
    $case = cfoCase($this);
    // La del formulario no entra a un caso, y la de un negocio no entra a otro.
    $this->post(cfoPage($this, $case).'/agregar', ['files' => [$key], 't' => cfoStamp($this)])->assertStatus(422)->assertSee('Un archivo se perdió');
    $other = $this->workspaceFor($this->userWith2fa());
    expect(casIn($this, fn () => CaseUploads::find($this->ws, 'form', [$key])))->toHaveCount(1)->and(CaseUploads::find($other, 'form', [$key]))->toBe([])
        ->and(CaseUploads::find($this->ws, 'form', [$key.'x', 'cualquiera', '', null, ['a']]))->toBe([])->and(CaseUploads::find($this->ws, 'form', [$key, $key]))->toHaveCount(1);

    $this->travelTo(now()->addHours(7));
    expect(CaseUploads::find($this->ws, 'form', [$key]))->toBe([]);
    cfoSend($this, ['files' => [$key]])->assertStatus(422)->assertSee('Un archivo se perdió porque pasó mucho tiempo. Súbelo otra vez.')->assertSee('La crema llegó destapada.');
});

it('sin JavaScript van con el formulario, y si falta algo no hay que volver a escogerlos', function () {
    // Todos viajan juntos: ahí sí hay un total, y con JavaScript no se dice.
    $this->get(cfoBase($this).'/pqr')->assertSee("<span class=\"nojs\"> Entre todos, hasta 20\u{00A0}MB.</span>", false);
    $back = cfoSend($this, ['name' => '', 'photos' => [cfoPhoto('uno.jpg'), cfoPdf('dos.pdf')]])->assertStatus(422)->assertSee('uno.jpg')->assertSee('dos.pdf')->getContent();
    expect(preg_match_all('/name="files\[\]" value="([^"]+)"/', $back, $m))->toBe(2);
    cfoSend($this, ['files' => $m[1], 'photos' => [cfoPhoto('tres.jpg')]])->assertStatus(303);
    expect(cfoNames())->toBe(['uno.jpg', 'dos.pdf', 'tres.jpg']);

    // Uno malo no se lleva los buenos.
    $back = cfoSend($this, ['what' => 'Otra cosa.', 'photos' => [cfoPhoto('buena.jpg'), cfoFile('mala.jpg', '<?php')]])->assertStatus(422)->assertSee('Ese archivo no se puede subir.')->assertSee('buena.jpg');
    $back->assertDontSee('mala.jpg');
    cfoSend($this, ['what' => 'Otra cosa.', 'photos' => array_map(fn (int $i) => cfoPhoto($i.'.jpg'), range(1, 6))])->assertStatus(422)->assertSee('Puedes subir hasta 5 archivos.');
});

it('si la red se cortó después de guardarlo todo, enviarlo otra vez muestra el mismo caso', function () {
    $data = cfoData($this, ['files' => [cfoUpload($this, cfoPhoto())->json('key')]]);
    $first = $this->postJson(cfoBase($this).'/pqr', $data)->assertOk()->json('url');
    expect($this->postJson(cfoBase($this).'/pqr', $data)->assertOk()->json('url'))->toBe($first);
    // Volvió a cargar la página: otro sello, el mismo texto y las mismas claves.
    expect($this->postJson(cfoBase($this).'/pqr', ['t' => cfoStamp($this, 30)] + $data)->assertOk()->json('url'))->toBe($first)
        ->and(cfoCases($this))->toHaveCount(1)->and(DB::table('support_case_files')->count())->toBe(1);
});

it('con la página abierta desde hace horas devuelve otro sello para reintentar, y sin uno no recibe', function () {
    $stamp = cfoUpload($this, cfoPhoto(), more: ['t' => cfoStamp($this, 8 * 3600)])->assertStatus(409)->json('stamp');
    cfoUpload($this, cfoPhoto(), more: ['t' => $stamp])->assertOk();
    cfoUpload($this, cfoPhoto(), more: ['t' => ''])->assertStatus(409);
    $this->post(cfoBase($this).'/pqr/archivo', ['t' => cfoStamp($this)], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('error', 'Un archivo no alcanzó a subir. Inténtalo otra vez.');
});

it('hay un tope al día por conexión y por negocio, y sin archivos el caso sí entra', function () {
    config(['igr-public.cases.uploads_per_network_per_day' => 2]);
    cfoUpload($this, cfoPhoto())->assertOk();
    cfoUpload($this, cfoPhoto())->assertOk();
    cfoUpload($this, cfoPhoto())->assertStatus(429)->assertJsonPath('error', 'Hoy no podemos recibir más archivos. Envía lo que escribiste y dinos que falta uno.');
    cfoSend($this)->assertStatus(303);

    config(['igr-public.cases.uploads_per_network_per_day' => 99, 'igr-public.cases.uploads_mb_per_workspace_per_day' => 3]);
    cfoUpload($this, cfoPhoto())->assertOk();
    cfoUpload($this, cfoPhoto())->assertStatus(429);
});

it('lo que se subió y no se envió se borra solo', function () {
    cfoUpload($this, cfoPhoto())->assertOk();
    $this->artisan('igr:cases:sweep-uploads')->assertSuccessful();
    expect(cfoWaiting())->toHaveCount(1);
    $this->travelTo(now()->addHours(8));
    cfoUpload($this, cfoPhoto())->assertOk();
    $this->artisan('igr:cases:sweep-uploads')->assertSuccessful();
    expect(cfoWaiting())->toHaveCount(1);
});
