<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Queries\CaseDetail;
use App\Domain\Cases\Support\CasePdf;
use App\Domain\Contacts\Support\XlsxReader;
use App\Domain\Workspaces\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * La evidencia de los casos (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): uno en PDF y el registro de todos en una hoja. Ayudas con el prefijo
 * `cee`.
 */

beforeEach(function () {
    Storage::fake('local');
    casSetup($this);
    $this->owner->forceFill(['name' => 'Laura Ríos'])->save();
    $this->url = "/api/w/{$this->ws->publicId()}/cases";
});

/** Lo que se lee en el PDF, sin etiquetas. */
function ceePaper($test, SupportCase $case, bool $notes = false): string
{
    $html = casIn($test, function () use ($test, $case, $notes): string {
        $test->actingAs($test->owner);

        return view('cases.pdf', CasePdf::view($test->ws, app(CaseDetail::class)->for($test->ws, SupportCase::query()->findOrFail($case->id), $test->owner->id, true), $notes))->render();
    });

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode((string) preg_replace(['~<(style|title)>.*?</\1>~s', '/<[^>]+>/'], ['', ' '], $html), ENT_QUOTES)));
}

/** Las filas del registro, con el encabezado como clave. */
function ceeSheet($test, array $query = []): array
{
    $file = $test->actingAs($test->owner)->get($test->url.'/export?'.http_build_query($query))->assertOk()->baseResponse->getFile()->getPathname();
    $rows = XlsxReader::rows($file);
    $head = $rows[2];

    return array_map(fn (array $r): array => collect($head)->mapWithKeys(fn (string $label, int $i): array => [$label => $r[$i] ?? null])->all(), array_slice($rows, 3));
}

it('un caso en PDF para entregar trae todo lo que vio el cliente y nada del equipo', function () {
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'subject' => 'Tapa rota', 'reference' => 'A-77', 'sender' => ['name' => 'Ana P.', 'email' => 'ana@otro.co', 'phone' => null]]);
    casDo($this, fn (CaseDesk $d) => $d->assign($case, $this->owner->id, null, $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Ojo: es la tercera tapa rota de ese lote.', [], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya pedimos una nueva.', [UploadedFile::fake()->image('guia.jpg', 10, 10)], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->extend($case, '2027-02-02', 'La fábrica cierra en enero.', $this->owner->id));
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:30', 'America/Bogota'));
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te cambiamos la tapa sin costo.', [], true, $this->owner->id));
    $paper = ceePaper($this, $case);

    expect($paper)->toContain('Caso 1001')->toContain('Reclamo · Resuelto')->toContain('4 de enero de 2027, 8:00 a. m. · Por el formulario')
        ->toContain('Hasta el 2 de febrero de 2027. Antes era hasta el 26 de enero de 2027 (15 días hábiles).')->toContain('20 de enero de 2027, 10:30 a. m. · a tiempo, en 11 días hábiles')
        ->toContain('Tapa rota El pedido llegó con la tapa rota y se regó la mitad. Como lo escribió el cliente')->toContain('En el formulario escribió Ana P. · a**@o***.co')->toContain('Pedido A-77')
        ->toContain('Se le escribió al cliente Ya pedimos una nueva. Archivo: guia.jpg')->toContain('Se dio más tiempo: del 26 de enero de 2027 al 2 de febrero de 2027 La fábrica cierra en enero.')
        ->toContain('La respuesta Te cambiamos la tapa sin costo.')->toContain('Las horas son las del negocio (UTC-05:00).')
        ->not->toContain('tercera tapa')->not->toContain('Laura')->not->toContain('Nota del equipo')->not->toContain('uso interno')->not->toContain('a cargo');

    $full = ceePaper($this, $case, true);
    expect($full)->toContain('es para uso interno')->toContain('Nota del equipo · Laura Ríos Ojo: es la tercera tapa rota de ese lote.')->toContain('Responsable Laura Ríos')->toContain('Se le escribió al cliente · Laura Ríos');
});

it('si lo registró el equipo lo dice, y un caso anulado o reabierto cuenta por qué', function () {
    $case = casOpen($this, ['via' => 'team', 'what' => '<b>Llamó</b> molesta 😡😡 & pide el cambio ❤️']);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Listo.', [], true, $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->reopen($case, 'customer', 'Sigue igual.'));
    casDo($this, fn (CaseDesk $d) => $d->cancel($case, 'Estaba repetido.', true, $this->owner->id));
    expect(ceePaper($this, $case))->toContain('Reclamo · Anulado')->toContain('<b>Llamó</b> molesta (emoji) & pide el cambio ❤ Como lo registró el equipo')->toContain('Se volvió a abrir una vez')
        ->toContain('El cliente dijo que no quedó resuelto y se volvió a abrir Sigue igual.')->toContain('Por qué se anuló Estaba repetido.');
});

it('lo que resumió el agente con IA no se le atribuye al equipo, hasta que alguien lo corrige', function () {
    $case = casOpen($this, ['via' => 'agent', 'by' => null]);
    expect(ceePaper($this, $case))->toContain('Como lo resumió el agente con IA')->not->toContain('Como lo registró el equipo');
    casDo($this, fn (CaseDesk $d) => $d->edit($case, ['what' => 'Llegó con la tapa rota y dos vinilos manchados.'], $this->owner->id));
    expect(ceePaper($this, $case))->toContain('manchados. Como lo registró el equipo')->not->toContain('resumió');

    // Si la persona lo leyó y dijo que sí, eso también se cuenta (0.93.0).
    $said = casOpen($this, ['via' => 'agent', 'by' => null, 'confirmed' => true]);
    expect(ceePaper($this, $said))->toContain('Como lo resumió el agente con IA y lo confirmó el cliente')->not->toContain('Como lo registró el equipo');
});

it('se baja con el número en el nombre, lo que ve a medias sale a medias y queda en el registro de actividad', function () {
    $agent = casAgent($this);
    $case = casOpen($this, ['ownerId' => $agent->id]);
    $response = $this->actingAs($agent)->get($this->url.'/'.$case->publicId().'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->headers->get('Content-Disposition'))->toBe('attachment; filename="caso-1001.pdf"')->and(substr((string) $response->getContent(), 0, 5))->toBe('%PDF-');
    $this->actingAs($this->owner)->get($this->url.'/'.$case->publicId().'/pdf?notes=1')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="caso-1001-completo.pdf"');
    expect(AuditLog::query()->where('action', 'support_case.pdf_exported')->count())->toBe(2);

    $this->actingAs($agent);
    $data = casIn($this, fn () => CasePdf::view($this->ws, app(CaseDetail::class)->for($this->ws, SupportCase::query()->findOrFail($case->id), $agent->id, false), false));
    expect(collect($data['facts'])->firstWhere(0, 'Cliente')[1])->toContain('Ana')->not->toContain((string) $this->contact->refresh()->phone);

    $other = casOpen($this);
    $this->actingAs($agent)->getJson($this->url.'/'.$other->publicId().'/pdf')->assertNotFound();
});

it('el registro lleva todos los que entraron en esos días, también los anulados, y se lee como texto', function () {
    casOpen($this, ['receivedAt' => CarbonImmutable::parse('2026-10-01 10:00', 'America/Bogota'), 'what' => 'Uno viejo.']);
    $case = casOpen($this, ['via' => 'form', 'by' => null, 'subject' => '=HYPERLINK("https://malo.test")', 'what' => "+57 me deben\nplata", 'reference' => '-5', 'sender' => ['name' => '@Ana', 'email' => null, 'phone' => null]]);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Se devolvió.', [], true, $this->owner->id));
    $gone = casOpen($this, ['kind' => 'complaint']);
    casDo($this, fn (CaseDesk $d) => $d->cancel($gone, 'Repetido.', false, $this->owner->id));

    $rows = ceeSheet($this, ['days' => 30]);
    expect(array_column($rows, 'Número'))->toBe(['1002', '1003'])
        ->and($rows[0])->toMatchArray(['De qué es' => 'Reclamo', 'Estado' => 'Resuelto', 'Entró' => '2027-01-04', 'Por dónde' => 'Por el formulario', 'Cliente' => 'Ana', 'Asunto' => '=HYPERLINK("https://malo.test")', 'Qué pasó' => '+57 me deben plata',
            'Pedido o cita' => '-5', 'Responder a más tardar' => '2027-01-26', 'Respondido' => '2027-01-04', '¿A tiempo?' => 'Sí', 'Días hábiles que tardó' => '0', 'La respuesta' => 'Se devolvió.', 'Teléfono' => (string) $this->contact->refresh()->phone])
        ->and($rows[1])->toMatchArray(['De qué es' => 'Queja', 'Estado' => 'Anulado', 'Por qué se anuló' => 'Repetido.', 'Responsable' => 'Laura Ríos', '¿A tiempo?' => null])
        ->and(array_column(ceeSheet($this, ['days' => 0]), 'Número'))->toBe(['1001', '1002', '1003']);
    expect(AuditLog::query()->where('action', 'support_case.list_exported')->orderBy('id')->first()->changes)->toBe(['count' => 2, 'days' => 30]);

    $this->actingAs(casAgent($this))->getJson($this->url.'/export')->assertForbidden();
});
