<?php

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Knowledge\Jobs\ProcessKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\SendableFiles;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * Archivos de la biblioteca que el agente puede mandar (0.87.0, docs/diseno/agente-pregunta-equipo.md §4): cuáles se pueden
 * marcar, qué se guarda y el enlace para un canal que no recibe archivos.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}/agent/knowledge";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

/** Lo que empieza como un PDF: para mandarlo no hace falta que se pueda leer. */
function afPdf(string $text = 'lista'): string
{
    return "%PDF-1.4\n% {$text}\n%%EOF\n";
}

function afUpload($test, array $payload, int $status = 201)
{
    return $test->actingAs($test->owner)->post("{$test->api}/sources", $payload + ['kind' => 'file'], ['Accept' => 'application/json'])->assertStatus($status);
}

function afList($test, array $more = []): array
{
    return afUpload($test, ['file' => UploadedFile::fake()->createWithContent('lista_v3_final.pdf', afPdf()), 'title' => 'Lista de precios 2027'] + $more)->json('source');
}

/** Un JPG de 600×400 con la parte de arriba roja y lo que guarda un celular: dónde se tomó y que va girado. */
function afPhonePhoto(): string
{
    $img = imagecreatetruecolor(600, 400);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 0, 0, 255));
    imagefilledrectangle($img, 0, 0, 599, 40, (int) imagecolorallocate($img, 255, 0, 0));
    ob_start();
    imagejpeg($img, null, 90);
    $jpg = (string) ob_get_clean();
    // Orientación 6: se tomó con el celular parado. Y un texto que no debe llegarle a nadie.
    $tiff = "II\x2A\x00\x08\x00\x00\x00"."\x02\x00"."\x0E\x01\x02\x00\x0A\x00\x00\x00\x26\x00\x00\x00"."\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00"."\x00\x00\x00\x00"."Calle 123\x00";
    $app1 = "Exif\x00\x00".$tiff;

    return substr($jpg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpg, 2);
}

it('un archivo nace sin marcar; marcarlo dice cuándo y con qué nombre le llega, y no lo vuelve a leer', function () {
    $source = afList($this);
    expect($source)->toMatchArray(['sendable' => false, 'can_send' => true, 'send_when' => null, 'send_name' => null, 'sent_as' => 'Lista de precios 2027.pdf']);
    expect(($this->in)(fn () => SendableFiles::all($this->ws->id)))->toBe([]);

    Queue::fake();
    $marked = $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$source['id']}", ['sendable' => true, 'send_when' => ' cuando pidan la lista de precios ', 'send_name' => 'Precios 2027.pdf'])
        ->assertOk()->json('source');
    Queue::assertNotPushed(ProcessKnowledgeSource::class);
    expect($marked)->toMatchArray(['sendable' => true, 'send_when' => 'cuando pidan la lista de precios', 'send_name' => 'Precios 2027', 'sent_as' => 'Precios 2027.pdf', 'title' => 'Lista de precios 2027',
        'status' => $source['status']]);

    [$file] = ($this->in)(fn () => SendableFiles::all($this->ws->id));
    expect(array_intersect_key(get_object_vars($file), array_flip(['id', 'name', 'label', 'kind', 'mime', 'when', 'about'])))->toBe(['id' => $source['id'], 'label' => 'Precios 2027', 'name' => 'Precios 2027.pdf',
        'kind' => 'document', 'mime' => 'application/pdf', 'when' => 'cuando pidan la lista de precios', 'about' => null]);

    // Quitar la marca se nota de una vez, y lo que se escribió queda por si la vuelve a poner.
    $off = $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$source['id']}", ['sendable' => false])->assertOk()->json('source');
    expect($off)->toMatchArray(['sendable' => false, 'send_when' => 'cuando pidan la lista de precios', 'send_name' => 'Precios 2027'])
        ->and(($this->in)(fn () => SendableFiles::find($this->ws->id, $source['id'])))->toBeNull();
    // Quién lo dejó salir y quién lo quitó queda en el registro.
    $audit = DB::table('audit_logs')->whereIn('action', ['agent.file_shared', 'agent.file_unshared'])->orderBy('id')->get();
    expect($audit->pluck('action')->all())->toBe(['agent.file_shared', 'agent.file_unshared'])
        ->and(json_decode($audit[0]->changes, true)['subject_name'])->toBe('Lista de precios 2027')->and($audit[0]->user_id)->toBe($this->owner->id);
});

it('un nombre que no se puede guardar en un celular sale limpio', function (string $name, string $expected) {
    $source = afList($this, ['sendable' => true, 'send_name' => $name]);
    expect($source['sent_as'])->toBe($expected);
})->with([
    ['Menú / carta: «postres»', 'Menú carta «postres».pdf'],
    ["Precios\n  2027.PDF", 'Precios 2027.pdf'],
    ['..\\..\\etc', 'etc.pdf'],
    // Si no queda nada, vale el título.
    ['???', 'Lista de precios 2027.pdf'],
]);

it('solo se marcan los PDF y las fotos, y dice qué hacer con lo demás', function () {
    $doc = afUpload($this, ['file' => UploadedFile::fake()->createWithContent('Precios.txt', 'Pasteles desde 20 mil')])->json('source');
    expect($doc)->toMatchArray(['can_send' => false, 'sendable' => false]);

    $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$doc['id']}", ['sendable' => true])->assertUnprocessable()->assertJsonValidationErrors(['sendable']);
    afUpload($this, ['file' => UploadedFile::fake()->createWithContent('Precios.txt', 'Pasteles'), 'sendable' => '1'], 422)->assertJsonValidationErrors(['sendable']);
    // Un texto o una página tampoco: no hay archivo que mandar.
    $this->actingAs($this->owner)->postJson("{$this->api}/sources", ['kind' => 'text', 'title' => 'Garantía', 'body' => 'Un año.', 'sendable' => true])->assertUnprocessable();

    // Cambiar un archivo que ya sale por uno de Word lo dejaría sin mandar: se dice antes.
    $list = afList($this, ['sendable' => true]);
    $this->actingAs($this->owner)->post("{$this->api}/sources/{$list['id']}", ['file' => UploadedFile::fake()->createWithContent('Precios.txt', 'Pasteles')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['sendable']);
    expect(($this->in)(fn () => SendableFiles::find($this->ws->id, $list['id'])?->name))->toBe('Lista de precios 2027.pdf');
});

it('una foto no se lee sola: el agente sabe lo que el negocio escribe de ella', function () {
    afUpload($this, ['file' => UploadedFile::fake()->image('carta.png', 300, 200)], 422)->assertJsonValidationErrors(['body']);

    $photo = afUpload($this, ['file' => UploadedFile::fake()->image('IMG_2041.png', 300, 200), 'body' => 'Carta de postres: cheesecake, tres leches y brownie. Está vigente hasta enero.', 'sendable' => '1', 'send_when' => 'cuando pregunten por los postres'])->json('source');
    // Sin título, el nombre sale de lo que escribió, no del de la cámara.
    expect($photo)->toMatchArray(['photo' => true, 'can_send' => true, 'can_resync' => false, 'title' => 'Carta de postres', 'body' => 'Carta de postres: cheesecake, tres leches y brownie. Está vigente hasta enero.']);
    $source = ($this->in)(fn () => KnowledgeSource::findByPublicId($photo['id']));
    expect($source->status)->toBe('ready')
        ->and(($this->in)(fn () => KnowledgeChunk::query()->where('source_id', $source->id)->value('text')))->toContain('tres leches');

    // Cambiar lo que trae sí cambia lo que sabe el agente.
    $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$photo['id']}", ['body' => 'Carta de postres con merengón.'])->assertOk();
    expect(($this->in)(fn () => KnowledgeChunk::query()->where('source_id', $source->id)->value('text')))->toContain('merengón');
    $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$photo['id']}", ['body' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['body']);
});

it('la foto sale derecha, liviana y sin decir dónde se tomó; una WebP queda en JPG', function () {
    $photo = afUpload($this, ['file' => UploadedFile::fake()->createWithContent('fachada.jpg', afPhonePhoto()), 'body' => 'Fachada del local', 'sendable' => '1'])->json('source');
    $file = ($this->in)(fn () => SendableFiles::find($this->ws->id, $photo['id']));
    $bytes = (string) Storage::disk('local')->get($file->path);
    [$width, $height] = (array) getimagesizefromstring($bytes);
    $img = imagecreatefromstring($bytes);
    // Se tomó parado: 400 de ancho y la franja roja, que estaba arriba, queda a la derecha.
    $right = imagecolorsforindex($img, imagecolorat($img, 395, 300));
    expect([$width, $height])->toBe([400, 600])->and($right['red'])->toBeGreaterThan(200)->and($right['blue'])->toBeLessThan(60)
        ->and(str_contains($bytes, 'Calle 123'))->toBeFalse()->and($file)->kind->toBe('image')->mime->toBe('image/jpeg')->name->toBe('Fachada del local.jpg')->size->toBe(strlen($bytes));

    $webp = afUpload($this, ['file' => UploadedFile::fake()->image('plano.webp', 320, 200), 'body' => 'Plano del apartamento de dos alcobas', 'sendable' => '1'])->json('source');
    expect($webp['file_name'])->toBe('plano.jpg')->and(($this->in)(fn () => SendableFiles::find($this->ws->id, $webp['id'])?->mime))->toBe('image/jpeg');

    // Una imagen que no lo es no entra.
    afUpload($this, ['file' => UploadedFile::fake()->createWithContent('foto.jpg', 'no soy una foto'), 'body' => 'Algo'], 422)->assertJsonValidationErrors(['file']);
});

it('un PDF escaneado que no se puede leer igual se puede mandar', function () {
    $scan = afList($this, ['sendable' => true, 'send_when' => 'cuando pidan el certificado']);
    $now = ($this->in)(fn () => KnowledgeSource::findByPublicId($scan['id']));
    expect($now->status)->toBe('failed')->and(($this->in)(fn () => SendableFiles::find($this->ws->id, $scan['id'])?->name))->toBe('Lista de precios 2027.pdf')
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/sources/{$scan['id']}")->json('source.error_message'))->toEndWith('El agente igual lo puede mandar.');
});

it('al cambiar un PDF por una foto hay que decir qué trae, y al volver a un PDF eso se olvida', function () {
    $list = afList($this, ['sendable' => true]);
    $replace = fn (array $payload) => $this->actingAs($this->owner)->post("{$this->api}/sources/{$list['id']}", $payload, ['Accept' => 'application/json']);
    $replace(['file' => UploadedFile::fake()->image('precios.jpg', 300, 200)])->assertUnprocessable()->assertJsonValidationErrors(['body']);
    $photo = $replace(['file' => UploadedFile::fake()->image('precios.jpg', 300, 200), 'body' => 'Precios de los cortes de cabello'])->assertOk()->json('source');
    expect($photo)->toMatchArray(['photo' => true, 'sendable' => true, 'sent_as' => 'Lista de precios 2027.jpg']);
    // Otra foto del mismo tema no obliga a escribirlo otra vez.
    $replace(['file' => UploadedFile::fake()->image('precios2.jpg', 300, 200)])->assertOk()->assertJsonPath('source.body', 'Precios de los cortes de cabello');

    $pdf = $replace(['file' => UploadedFile::fake()->createWithContent('precios.pdf', afPdf())])->assertOk()->json('source');
    expect($pdf)->toMatchArray(['photo' => false, 'sendable' => true, 'body' => null, 'sent_as' => 'Lista de precios 2027.pdf']);
});

it('al reemplazarlo se manda el último; borrado o sin su archivo, ninguno', function () {
    $list = afList($this, ['sendable' => true]);
    $before = ($this->in)(fn () => SendableFiles::find($this->ws->id, $list['id']));
    $this->actingAs($this->owner)->post("{$this->api}/sources/{$list['id']}", ['file' => UploadedFile::fake()->createWithContent('nueva.pdf', afPdf('la nueva'))], ['Accept' => 'application/json'])->assertOk();
    $after = ($this->in)(fn () => SendableFiles::find($this->ws->id, $list['id']));
    expect(Storage::disk('local')->get($after->path))->toContain('la nueva')->and($after->version)->not->toBe($before->version)->and($after->name)->toBe('Lista de precios 2027.pdf')
        ->and(Storage::disk('local')->exists($before->path))->toBeFalse();

    Storage::disk('local')->delete($after->path);
    expect(($this->in)(fn () => SendableFiles::find($this->ws->id, $list['id'])))->toBeNull()->and(($this->in)(fn () => SendableFiles::all($this->ws->id)))->toBe([]);

    $other = afList($this, ['sendable' => true]);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/sources/{$other['id']}")->assertOk();
    expect(($this->in)(fn () => SendableFiles::find($this->ws->id, $other['id'])))->toBeNull();
});

it('hasta 30 archivos marcados, y dice cómo hacer campo', function () {
    ($this->in)(function () {
        foreach (range(1, SendableFiles::MAX) as $n) {
            KnowledgeSource::query()->create(['workspace_id' => $this->ws->id, 'kind' => 'file', 'title' => "Ficha {$n}", 'status' => 'ready', 'file_path' => "knowledge/{$this->ws->id}/{$n}.pdf", 'file_name' => "{$n}.pdf", 'sendable' => true]);
        }
    });
    $one = afList($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$one['id']}", ['sendable' => true])->assertUnprocessable()
        ->assertJsonPath('errors.sendable.0', 'El agente puede tener hasta 30 archivos para mandar. Quítale el permiso a uno que ya no uses.');
    // Uno que ya estaba marcado se puede seguir cambiando.
    $marked = ($this->in)(fn () => KnowledgeSource::query()->where('sendable', true)->firstOrFail());
    $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$marked->publicId()}", ['sendable' => true, 'send_when' => 'cuando pidan la ficha'])->assertOk();
});

it('solo quien administra la bandeja decide qué puede salir', function () {
    $list = afList($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->postJson("{$this->api}/sources/{$list['id']}", ['sendable' => true])->assertForbidden();
    expect(($this->in)(fn () => SendableFiles::all($this->ws->id)))->toBe([]);
});

describe('el enlace, para un canal que no recibe archivos', function () {
    it('abre solo ese archivo, con su nombre, y siempre el último', function () {
        $list = afList($this, ['sendable' => true]);
        $url = ($this->in)(fn () => SendableFiles::link(SendableFiles::find($this->ws->id, $list['id'])));
        app('auth')->forgetGuards();
        $open = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Robots-Tag', 'noindex');
        expect($url)->toContain('/Lista-de-precios-2027.pdf')->not->toContain($this->ws->publicId())
            ->and($open->headers->get('Content-Disposition'))->toContain('Lista de precios 2027.pdf')->toStartWith('inline')
            ->and($open->streamedContent())->toContain('lista');

        $this->actingAs($this->owner)->post("{$this->api}/sources/{$list['id']}", ['file' => UploadedFile::fake()->createWithContent('nueva.pdf', afPdf('la nueva'))], ['Accept' => 'application/json'])->assertOk();
        app('auth')->forgetGuards();
        expect($this->get($url)->assertOk()->streamedContent())->toContain('la nueva');
    });

    it('deja de abrir al quitar la marca o borrarlo, y no sirve para ver otro', function () {
        $list = afList($this, ['sendable' => true]);
        $private = afList($this, ['title' => 'Costos internos']);
        $url = ($this->in)(fn () => SendableFiles::link(SendableFiles::find($this->ws->id, $list['id'])));
        // Con la dirección de uno no se llega a otro, ni sin firma.
        $this->get(str_replace($list['id'], $private['id'], $url))->assertForbidden();
        $this->get(strtok($url, '?'))->assertForbidden();

        $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$list['id']}", ['sendable' => false])->assertOk();
        app('auth')->forgetGuards();
        $this->get($url)->assertNotFound()->assertSee('Este archivo ya no está disponible');

        $this->actingAs($this->owner)->postJson("{$this->api}/sources/{$list['id']}", ['sendable' => true])->assertOk();
        $this->actingAs($this->owner)->deleteJson("{$this->api}/sources/{$list['id']}")->assertOk();
        app('auth')->forgetGuards();
        $this->get($url)->assertNotFound();
    });
});

it('el nombre del archivo en su dirección se lee, sin tildes ni espacios', function (string $name, string $expected) {
    expect(InboxMedia::urlName($name))->toBe($expected);
})->with([
    ['Lista de precios 2027.pdf', 'Lista-de-precios-2027.pdf'],
    ['Menú «Ñapa» & más.pdf', 'Menu-Napa-mas.pdf'],
    ['lista-de-precios.pdf', 'lista-de-precios.pdf'],
    ['日本.jpg', 'archivo.jpg'],
    ['sin extension', 'sin-extension.bin'],
]);
