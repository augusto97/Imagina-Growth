<?php

use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\HeaderSampleFailed;
use App\Domain\Messaging\Support\MetaHeaderSample;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * E14 (docs/revision-modulos-2026-12.md): el ejemplo del encabezado de imagen, video o documento va a Meta como el
 * identificador de su carga reanudable (`POST /{app-id}/uploads` → `POST /upload:…` → `h`), no como una URL.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    config(['igr-messaging.meta.app_id' => '999000', 'igr-connections.meta.app_id' => '999000']);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->jpeg = "\xFF\xD8\xFF\xE0".str_repeat('a', 2048);
    $this->payload = fn (string $format = 'IMAGE', string $example = 'https://tienda.test/fotos/oferta.jpg') => [
        'account' => $this->wa->publicId(), 'name' => 'novedades_diciembre', 'language' => 'es', 'category' => 'MARKETING',
        'header' => ['format' => $format, 'example' => $example],
        'body' => ['text' => 'Hola {{1}}, llegó la colección de diciembre.', 'examples' => ['Ana']],
    ];
});

/** @return list<Request> */
function graphRequests(string $needle): array
{
    return array_values(array_map(fn (array $pair) => $pair[0], array_filter(Http::recorded()->all(), fn (array $pair) => str_contains($pair[0]->url(), $needle))));
}

it('sube el ejemplo con la carga reanudable y manda a Meta el identificador, no la URL; al editar, lo mismo', function () {
    $mp4 = "\x00\x00\x00\x18ftypmp42".str_repeat('v', 4096);
    Http::fake([
        'tienda.test/fotos/oferta.jpg' => Http::response($this->jpeg, 200, ['Content-Type' => 'image/jpeg; charset=binary']),
        'tienda.test/videos/demo' => Http::response($mp4, 200, ['Content-Type' => 'application/octet-stream']),
        'graph.test/v27.0/999000/uploads*' => Http::sequence()
            ->push(['id' => 'upload:MTphdHRhY2htZW50?sig=ARZ1'])
            ->push(['id' => 'upload:MTphdHRhY2htZW50?sig=ARZ2']),
        'graph.test/v27.0/upload:*' => Http::sequence()->push(['h' => '4::aW1hZ2Vu'])->push(['h' => '4::dmlkZW8=']),
        'graph.test/v27.0/2222/message_templates*' => Http::response(['id' => '778', 'status' => 'PENDING', 'category' => 'MARKETING']),
        'graph.test/v27.0/778' => Http::response(['success' => true]),
    ]);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ($this->payload)())->assertCreated();

    // Lo guardado conserva la URL (vista previa y edición).
    expect($res->json('data.components.0'))->toBe(['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['https://tienda.test/fotos/oferta.jpg']]]);

    // 1) La sesión de carga: nombre, largo y tipo del archivo; el token en el encabezado, nunca en la URL.
    $session = graphRequests('/999000/uploads')[0];
    parse_str((string) parse_url($session->url(), PHP_URL_QUERY), $query);
    expect($query)->toBe(['file_name' => 'oferta.jpg', 'file_length' => (string) strlen($this->jpeg), 'file_type' => 'image/jpeg'])
        ->and($session->method())->toBe('POST')
        ->and($session->header('Authorization'))->toBe(['OAuth EAAB-token-de-prueba'])
        ->and($session->url())->not->toContain('access_token');

    // 2) La carga: a la sesión que devolvió Meta, desde el byte 0, con los bytes del archivo.
    $upload = graphRequests('/upload:')[0];
    expect($upload->url())->toBe('https://graph.test/v27.0/upload:MTphdHRhY2htZW50?sig=ARZ1')
        ->and($upload->header('file_offset'))->toBe(['0'])
        ->and($upload->header('Authorization'))->toBe(['OAuth EAAB-token-de-prueba'])
        ->and($upload->body())->toBe($this->jpeg);

    // 3) La plantilla va a revisión con el identificador `h`.
    $submitted = graphRequests('message_templates')[0];
    expect($submitted->data()['components'][0])->toBe(['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['4::aW1hZ2Vu']]])
        ->and($submitted->data()['components'][1]['example']['body_text'])->toBe([['Ana']]);

    // Al editar con un video cuyo servidor no dice el tipo, se reconoce por sus bytes y también va el identificador.
    $this->actingAs($this->owner)->putJson("{$this->api}/wa-templates/{$res->json('data.id')}", [
        'header' => ['format' => 'VIDEO', 'example' => 'https://tienda.test/videos/demo'],
        'body' => ['text' => 'Hola {{1}}, mira el video de la colección.', 'examples' => ['Ana']],
    ])->assertOk()->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.components.0.example.header_handle.0', 'https://tienda.test/videos/demo');
    parse_str((string) parse_url(graphRequests('/999000/uploads')[1]->url(), PHP_URL_QUERY), $query);
    expect($query)->toBe(['file_name' => 'ejemplo.mp4', 'file_length' => (string) strlen($mp4), 'file_type' => 'video/mp4']);
    $edited = graphRequests('/v27.0/778')[0];
    expect($edited->data()['components'][0]['example']['header_handle'])->toBe(['4::dmlkZW8=']);
});

it('un identificador que ya no es URL se manda igual, sin descargar ni subir nada', function () {
    Http::fake();
    $components = [['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => ['4::cGRm']]], ['type' => 'BODY', 'text' => 'Tu factura']];

    expect(MetaHeaderSample::forMeta($this->wa, $components))->toBe($components);
    Http::assertNothingSent();
});

it('sin archivo de ejemplo el editor dice qué falta y no llama a Meta', function () {
    Http::fake();
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ($this->payload)('IMAGE', ''))
        ->assertUnprocessable()->assertJsonValidationErrors(['header.example' => 'Pega la dirección (https) de un archivo de ejemplo para el encabezado: Meta lo pide para revisar la plantilla.']);
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ($this->payload)('DOCUMENT', 'factura.pdf'))
        ->assertUnprocessable()->assertJsonValidationErrors('header.example');
    Http::assertNothingSent();
});

it('si la carga falla, el motivo sale en palabras en el campo del ejemplo y la plantilla no se crea', function (array $fakes, string $message) {
    Http::fake($fakes + [
        'graph.test/v27.0/999000/uploads*' => Http::response(['id' => 'upload:MTph?sig=X']),
        'graph.test/v27.0/upload:*' => Http::response(['h' => '4::ok']),
        'graph.test/v27.0/2222/message_templates*' => Http::response(['id' => '779', 'status' => 'PENDING']),
    ]);
    $payload = ($this->payload)();

    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $payload)
        ->assertUnprocessable()->assertJsonValidationErrors(['header.example' => $message]);
    expect(graphRequests('message_templates'))->toBe([]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => expect(WaTemplate::query()->count())->toBe(0));
})->with([
    'la dirección no existe' => [
        fn () => ['tienda.test/*' => Http::response('no', 404)],
        'No se pudo descargar el archivo de ejemplo del encabezado: la dirección responde 404.',
    ],
    'no es una imagen' => [
        fn () => ['tienda.test/*' => Http::response('<html>hola</html>', 200, ['Content-Type' => 'text/html'])],
        'El archivo de ejemplo del encabezado debe ser una imagen JPG o PNG.',
    ],
    'pesa demasiado' => [
        fn () => ['tienda.test/*' => Http::response("\xFF\xD8\xFF".str_repeat('x', 5 * 1024 * 1024), 200, ['Content-Type' => 'image/jpeg'])],
        'El archivo de ejemplo pesa más de 5 MB, lo máximo para una imagen JPG o PNG.',
    ],
    'Meta rechaza la sesión' => [
        fn () => [
            'tienda.test/*' => Http::response("\xFF\xD8\xFF\xE0abc", 200, ['Content-Type' => 'image/png']),
            'graph.test/v27.0/999000/uploads*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.', 'code' => 190]], 400),
        ],
        'No se pudo subir el archivo de ejemplo del encabezado a Meta: Invalid OAuth access token.',
    ],
    'Meta no devuelve el identificador' => [
        fn () => [
            'tienda.test/*' => Http::response("\x89PNGabc", 200, ['Content-Type' => 'image/png']),
            'graph.test/v27.0/upload:*' => Http::response(['error' => ['message' => 'File upload failed']], 500),
        ],
        'No se pudo subir el archivo de ejemplo del encabezado a Meta: File upload failed',
    ],
]);

it('sin el ID de la app de Meta en la plataforma lo dice y no envía la plantilla', function () {
    config(['igr-messaging.meta.app_id' => null, 'igr-connections.meta.app_id' => null]);
    Http::fake(['graph.test/*' => Http::response(['id' => '780', 'status' => 'PENDING'])]);

    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ($this->payload)())
        ->assertUnprocessable()->assertJsonValidationErrors(['header.example' => 'La plataforma no tiene el ID de la app de Meta (Plataforma → Ajustes): sin él no se puede subir el archivo de ejemplo del encabezado.']);
    Http::assertNothingSent();
});

it('la falla es una HeaderSampleFailed con el motivo para la persona', function () {
    Http::fake(['tienda.test/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg'])]);

    expect(fn () => MetaHeaderSample::upload($this->wa, 'https://tienda.test/vacia.jpg', 'IMAGE'))
        ->toThrow(HeaderSampleFailed::class, 'El archivo de ejemplo del encabezado está vacío.');
});
