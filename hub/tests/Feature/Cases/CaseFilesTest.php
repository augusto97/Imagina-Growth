<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Las fotos y los documentos de un caso (0.91.0): el tipo sale de lo que hay adentro, los del chat se copian porque vencen antes, y si algo
 * falla no queda ninguno suelto en el disco.
 */

beforeEach(function () {
    Storage::fake('local');
    casSetup($this);
});

/** @return list<string> lo que hay en el disco */
function casDisk(string $under = 'cases'): array
{
    return Storage::disk('local')->allFiles($under);
}

function casPdf(string $name = 'factura.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
}

/** Uno de verdad: el de pruebas dice el tipo que tiene el nombre, y aquí importa lo que hay adentro. */
function casUpload(string $name, string $content): UploadedFile
{
    file_put_contents($path = (string) tempnam(sys_get_temp_dir(), 'cas'), $content);

    return new UploadedFile($path, $name, 'image/jpeg', test: true);
}

/** Un archivo que llegó por el chat (o que mandó el negocio, con `out`). */
function casAttachment($test, string $direction = 'in', string $mime = 'image/jpeg', ?string $filename = null): MessageAttachment
{
    return casIn($test, function () use ($test, $direction, $mime, $filename) {
        $chat = Conversation::query()->first() ?? casChat($test);
        $message = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'channel_account_id' => $test->wa->id,
            'provider' => 'meta_cloud', 'status' => 'sent', 'conversation_id' => $chat->id, 'payload' => ['media' => ['filename' => $filename]]]);
        Storage::disk('local')->put($path = 'inbox/'.$test->ws->id.'/a-'.$message->id, 'contenido');

        return MessageAttachment::query()->create(['workspace_id' => $test->ws->id, 'message_id' => $message->id, 'kind' => 'image', 'mime' => $mime, 'size' => 9, 'disk_path' => $path, 'created_at' => now()]);
    });
}

it('guarda las fotos y los PDF en el disco privado, con el nombre limpio y el tipo de lo que son', function () {
    $case = casOpen($this, ['files' => [UploadedFile::fake()->image('../../Tapa: rota?.png', 20, 20), casPdf('factura.PDF')]]);
    $files = casIn($this, fn () => $case->files()->get());

    expect($files->map->only(['name', 'mime', 'actor', 'visible'])->all())->toBe([
        ['name' => 'Tapa rota.png', 'mime' => 'image/png', 'actor' => 'team', 'visible' => true],
        ['name' => 'factura.pdf', 'mime' => 'application/pdf', 'actor' => 'team', 'visible' => true],
    ])->and(casDisk())->toHaveCount(2)->and($files[0]->path)->toMatch('#^cases/'.$this->ws->id.'/2027/01/[0-9a-z]{26}\.png$#')
        ->and($files[0]->event_id)->toBe(casLast($case, 'opened')->id);

    // Los de una nota no los ve el cliente; los de un mensaje, sí, y se lo dice.
    casDo($this, fn (CaseDesk $d) => $d->note($case, '', [casPdf()], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->tell($case, '', [casPdf(), casPdf()], $this->owner->id));
    expect(casIn($this, fn () => $case->files()->get()->pluck('visible')->all()))->toBe([true, true, false, true, true])
        ->and(end($this->mailer->dispatched)->context['text'])->toContain('Te dejamos 2 archivos en la página de tu caso.');
});

it('no acepta otra cosa disfrazada, ni muy pesada, ni demasiadas, y no deja nada en el disco', function () {
    $refused = fn (array $files, array $more = []) => casRefused(fn () => casOpen($this, ['files' => $files] + $more));

    expect($refused([casUpload('foto.jpg', '<?php echo 1;')]))->toBe('file_type')
        ->and($refused([casUpload('foto.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')]))->toBe('file_type')
        ->and($refused([UploadedFile::fake()->image('a.jpg', 5, 5)->size(10241)]))->toBe('file_size')
        ->and($refused(array_fill(0, 6, casPdf())))->toBe('files')
        // Una buena y una mala: ninguna.
        ->and($refused([casPdf(), casUpload('foto.jpg', 'texto')]))->toBe('file_type')
        // Los archivos están bien y el caso no: tampoco.
        ->and($refused([casPdf()], ['what' => '']))->toBe('empty')
        ->and($refused([casPdf()], ['kind' => 'otra']))->toBe('kind')
        ->and(SupportCase::withoutWorkspaceScope()->count())->toBe(0)->and(casDisk())->toBe([]);

    $case = casOpen($this, ['kind' => 'claim']);
    casDo($this, fn (CaseDesk $d) => $d->cancel($case, 'No era.', false, $this->owner->id));
    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Hola', [casPdf()]))))->toBe('cancelled')->and(casDisk())->toBe([]);
});

it('un paso repetido no guarda los archivos dos veces, y un caso no pasa de treinta', function () {
    $case = casOpen($this);
    foreach ([1, 2] as $_) {
        casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'La foto', [casPdf()], 'envio-1'));
    }
    expect(casDisk())->toHaveCount(1)->and(casIn($this, fn () => $case->files()->sole()->actor))->toBe('customer');

    $row = (array) DB::table('support_case_files')->first();
    foreach (range(1, 28) as $i) {
        DB::table('support_case_files')->insert(['id' => strtoupper((string) Str::ulid())] + $row);
    }
    expect(casRefused(fn () => casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Más', [casPdf(), casPdf()]))))->toBe('full')->and(casDisk())->toHaveCount(1)
        ->and(casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Una más', [casPdf()]))->isOpen())->toBeTrue();
});

it('una foto del chat se copia, y es del cliente aunque la agregue el equipo', function () {
    $theirs = casAttachment($this);
    $ours = casAttachment($this, 'out', 'application/pdf', 'Guía de envío.pdf');
    $case = casOpen($this, ['files' => [$theirs, $ours]]);

    expect(casIn($this, fn () => $case->files()->get()->map->only(['name', 'actor'])->all()))->toBe([['name' => 'Foto.jpg', 'actor' => 'customer'], ['name' => 'Guía de envío.pdf', 'actor' => 'team']])
        ->and(casDisk())->toHaveCount(2)->and(casDisk('inbox'))->toHaveCount(2, 'el del chat sigue en su lugar');
    // El del chat ya venció.
    Storage::disk('local')->delete((string) $theirs->getAttribute('disk_path'));
    expect(casRefused(fn () => casOpen($this, ['files' => [$theirs]])))->toBe('file_type')
        ->and(Storage::disk('local')->get(casIn($this, fn () => $case->files()->first()->path)))->toBe('contenido');
});

it('siempre se baja; solo una foto se puede ver en la página, y nunca otra ruta', function () {
    $case = casOpen($this, ['files' => [UploadedFile::fake()->image('a.jpg', 5, 5), casPdf()]]);
    [$photo, $pdf] = casIn($this, fn () => $case->files()->get()->all());
    $header = fn (SupportCaseFile $f, bool $view, string $name) => CaseFiles::response($f, $view)->headers->get($name);

    expect($header($photo, true, 'Content-Disposition'))->toStartWith('inline')->and($header($photo, false, 'Content-Disposition'))->toStartWith('attachment')
        ->and($header($pdf, true, 'Content-Disposition'))->toStartWith('attachment')->and($header($pdf, false, 'X-Content-Type-Options'))->toBe('nosniff')
        ->and($header($pdf, false, 'Content-Security-Policy'))->toContain('sandbox');
    foreach (['cases/otro/2027/01/a.pdf', '../.env', 'inbox/'.$this->ws->id.'/a'] as $path) {
        $photo->path = $path;
        expect(fn () => CaseFiles::response($photo))->toThrow(NotFoundHttpException::class);
    }
});
