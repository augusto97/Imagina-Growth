<?php

declare(strict_types=1);

use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Jobs\UnderstandInboundMedia;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsMedia;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Fotos y notas de voz que llegan por Imagina Whats (0.22.1): la URL del webhook puede venir con `http://`, relativa,
 * con una redirección al almacenamiento, vencida o vacía (Imagina Whats aún baja el archivo de WhatsApp). El hub la
 * arregla, pide una nueva por la API si hace falta y reintenta; la clave solo va al servidor de Imagina Whats.
 */

/** Bytes reales del comienzo de un JPEG y de un OGG (el tipo se reconoce por el contenido). */
const IW_JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00".'FOTO-DE-IW';

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-06 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr.webhooks.allow_private_urls' => true]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->iw = ($this->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
});

/** @param array<string, mixed> $payload */
function iwMediaWebhook($test, array $payload)
{
    $body = json_encode(['event' => 'wa.message.received', 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'payload' => $payload + [
        'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000', 'status' => 'received', 'created_at' => now()->toIso8601String(),
    ]]);

    return $test->call('POST', '/webhooks/imagina-whats/'.$test->iw->publicId(), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw'),
    ], $body);
}

function iwMediaRow($test): MessageAttachment
{
    return ($test->in)(fn () => MessageAttachment::query()->sole());
}

it('baja la foto aunque la URL venga con http, redirija al almacenamiento y este no diga el tipo', function () {
    Http::fake([
        'https://whats.test/media/abc*' => Http::response('', 302, ['Location' => 'https://storage.test/bucket/abc.jpg?firma=1']),
        'https://storage.test/*' => Http::response(IW_JPEG, 200, ['Content-Type' => 'binary/octet-stream']),
    ]);
    iwMediaWebhook($this, ['id' => 9301, 'type' => 'image', 'body' => 'Así quedó', 'attachments' => [['url' => 'http://whats.test/media/abc?signature=x', 'mime' => 'image/jpeg', 'size' => 30]]])->assertOk();

    $row = iwMediaRow($this);
    expect($row->kind)->toBe('image')->and($row->mime)->toBe('image/jpeg')->and($row->caption)->toBe('Así quedó')
        ->and($row->getAttribute('disk_path'))->toEndWith('.jpg')
        ->and(Storage::disk(InboxMedia::DISK)->get($row->getAttribute('disk_path')))->toBe(IW_JPEG);
    // La clave va solo al servidor de Imagina Whats (por https); el almacenamiento la recibe sin ella.
    $own = Http::recorded(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://whats.test/media/'))->first()[0];
    $storage = Http::recorded(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://storage.test/'))->first()[0];
    expect($own->header('Authorization')[0])->toBe('Bearer iw-clave-de-prueba')
        ->and($storage->hasHeader('Authorization'))->toBeFalse();
    Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'http://whats.test'));
});

it('la nota de voz sin URL todavía: espera a que Imagina Whats la tenga y la pide por la API', function () {
    Queue::fake([StoreInboundMedia::class]);
    $ready = false;
    Http::fake(function (HttpRequest $r) use (&$ready) {
        if (str_contains($r->url(), '/api/v1/messages/9302')) {
            return Http::response(['data' => ['id' => 9302, 'type' => 'ptt', 'direction' => 'in',
                'attachments' => $ready ? [['url' => '/storage/wa/9302.ogg', 'mime' => 'audio/ogg; codecs=opus']] : []]]);
        }
        if ($r->url() === 'https://whats.test/storage/wa/9302.ogg') {
            return Http::response('OGG-NOTA', 200, ['Content-Type' => 'audio/ogg; codecs=opus']);
        }

        return Http::response('', 404);
    });
    iwMediaWebhook($this, ['id' => 9302, 'type' => 'ptt', 'body' => null, 'attachments' => []])->assertOk();

    $row = iwMediaRow($this);
    $message = ($this->in)(fn () => Message::query()->findOrFail($row->message_id));
    expect($row->kind)->toBe('audio')->and($message->payload['type'])->toBe('audio');
    Queue::assertPushed(StoreInboundMedia::class);

    // Primer intento: Imagina Whats aún no tiene el archivo → se reintenta en 15 s, sin darlo por perdido.
    $first = (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions();
    ($this->in)(fn () => $first->handle());
    $first->assertReleased(15);
    expect($row->refresh()->getAttribute('disk_path'))->toBeNull();

    // Ya está: la URL relativa es del servidor de Imagina Whats.
    $ready = true;
    $second = (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions();
    ($this->in)(fn () => $second->handle());
    $second->assertNotReleased();
    expect($row->refresh()->mime)->toBe('audio/ogg')
        ->and(Storage::disk(InboxMedia::DISK)->get($row->getAttribute('disk_path')))->toBe('OGG-NOTA');
    $lookup = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/api/v1/messages/9302'))->first()[0];
    expect($lookup->header('Authorization')[0])->toBe('Bearer iw-clave-de-prueba');
});

it('si la URL del webhook venció pide una nueva; si nunca llega, el chat dice que no se pudo bajar', function () {
    Queue::fake([StoreInboundMedia::class]);
    Http::fake([
        'https://cdn.test/viejo.jpg' => Http::response('Expired', 403),
        'https://whats.test/api/v1/messages/9303' => Http::response(['data' => ['id' => 9303, 'attachments' => [['url' => 'https://cdn.test/nuevo.jpg', 'mime' => 'image/jpeg']]]]),
        'https://whats.test/api/v1/messages/9304' => Http::response(['data' => ['id' => 9304, 'attachments' => []]]),
        'https://cdn.test/nuevo.jpg' => Http::response(IW_JPEG, 200, ['Content-Type' => 'image/jpeg']),
    ]);
    iwMediaWebhook($this, ['id' => 9303, 'type' => 'image', 'attachments' => [['url' => 'https://cdn.test/viejo.jpg', 'mime' => 'image/jpeg']]])->assertOk();
    $row = iwMediaRow($this);
    ($this->in)(fn () => (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions()->handle());
    expect(Storage::disk(InboxMedia::DISK)->get($row->refresh()->getAttribute('disk_path')))->toBe(IW_JPEG);
    // Al CDN de otro dominio no se le manda la clave.
    Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://cdn.test/') && $r->hasHeader('Authorization'));

    // Una nota de voz que nunca aparece: en el último intento queda «no se pudo bajar» (la bandeja ofrece reintentar).
    config(['igr-ai.media.transcription.provider' => 'local']);
    iwMediaWebhook($this, ['id' => 9304, 'type' => 'audio', 'attachments' => []])->assertOk();
    $lost = ($this->in)(fn () => MessageAttachment::query()->whereNull('disk_path')->sole());
    $job = (new StoreInboundMedia($this->ws->id, $lost->id))->withFakeQueueInteractions();
    $job->job->attempts = 5;
    ($this->in)(fn () => $job->handle());
    $job->assertNotReleased();
    $message = ($this->in)(fn () => Message::query()->findOrFail($lost->message_id));
    expect($lost->refresh()->getAttribute('disk_path'))->toBeNull()
        ->and($message->payload['transcript']['status'] ?? null)->toBe('failed')
        ->and($message->payload['transcript']['reason'] ?? null)->toBe('download')
        // Y dice por qué (0.23.4): Imagina Whats nunca tuvo el archivo.
        ->and($message->payload['media_problem']['code'] ?? null)->toBe('not_ready');
});

it('lee el adjunto con los nombres de campo que se han visto y arregla la URL', function () {
    expect(ImaginaWhatsMedia::attachment(['type' => 'image', 'attachments' => [['download_url' => 'https://x.test/a', 'mime_type' => 'image/png']]]))
        ->toMatchArray(['url' => 'https://x.test/a', 'mime' => 'image/png', 'kind' => 'image'])
        ->and(ImaginaWhatsMedia::attachment(['type' => 'voice', 'attachments' => []]))->toMatchArray(['url' => null, 'mime' => 'audio/ogg', 'kind' => 'audio'])
        ->and(ImaginaWhatsMedia::attachment(['type' => 'audio', 'attachments' => [['url' => 'https://x.test/b', 'transcript' => 'hola']]]))->toMatchArray(['transcript' => 'hola', 'mime' => 'audio/ogg'])
        ->and(ImaginaWhatsMedia::attachment(['type' => 'text', 'body' => 'hola', 'attachments' => []]))->toBeNull()
        // `type: media` (como en el envío): el tipo sale del `kind` o del adjunto, y el MIME de la extensión del nombre.
        ->and(ImaginaWhatsMedia::attachment(['type' => 'media', 'kind' => 'image', 'attachments' => []]))->toMatchArray(['kind' => 'image', 'mime' => 'image/jpeg'])
        ->and(ImaginaWhatsMedia::attachment(['type' => 'media', 'attachments' => [['url' => 'https://x.test/a', 'name' => 'nota.OGG']]]))->toMatchArray(['mime' => 'audio/ogg'])
        ->and(ImaginaWhatsMedia::attachment(['type' => 'media', 'attachment' => ['url' => 'https://x.test/b/factura.pdf']]))->toMatchArray(['mime' => 'application/pdf'])
        ->and(ImaginaWhatsMedia::absolute('/storage/x.ogg'))->toBe('https://whats.test/storage/x.ogg')
        ->and(ImaginaWhatsMedia::absolute('http://whats.test/m/1'))->toBe('https://whats.test/m/1')
        ->and(ImaginaWhatsMedia::absolute('http://otro.test/m/1'))->toBe('http://otro.test/m/1')
        ->and(ImaginaWhatsMedia::absolute('ftp://otro.test/m/1'))->toBeNull()
        ->and(ImaginaWhatsMedia::absolute('javascript:alert(1)'))->toBeNull()
        ->and(ImaginaWhatsMedia::absolute('storage/wa/x.jpg'))->toBe('https://whats.test/storage/wa/x.jpg')
        // Un enlace firmado con un dominio interno (el APP_URL del servidor de Imagina Whats) se pide al servidor configurado;
        // con otro dominio público se prueba allí y también en el servidor de Imagina Whats.
        ->and(ImaginaWhatsMedia::candidates('http://localhost/storage/wa/1.jpg?expires=9&signature=abc'))->toBe(['https://whats.test/storage/wa/1.jpg?expires=9&signature=abc'])
        ->and(ImaginaWhatsMedia::candidates('http://10.0.0.5:8080/storage/wa/1.jpg?expires=9&signature=abc'))->toBe(['https://whats.test/storage/wa/1.jpg?expires=9&signature=abc'])
        ->and(ImaginaWhatsMedia::candidates('https://viejo.test/storage/wa/1.jpg?expires=9&signature=abc'))->toBe(['https://viejo.test/storage/wa/1.jpg?expires=9&signature=abc', 'https://whats.test/storage/wa/1.jpg?expires=9&signature=abc'])
        ->and(ImaginaWhatsMedia::candidates('https://cdn.test/a.jpg?X-Amz-Signature=1'))->toBe(['https://cdn.test/a.jpg?X-Amz-Signature=1'])
        ->and(ImaginaWhatsMedia::candidates(null))->toBe([])
        ->and(ImaginaWhatsMedia::ownHost('https://whats.test/m/1'))->toBeTrue()
        ->and(ImaginaWhatsMedia::ownHost('https://whats.test.evil.test/m/1'))->toBeFalse();
    // El tipo de un archivo: el encabezado manda; si es genérico, el contenido o lo que avisó el proveedor; un HTML no pasa.
    expect(InboxMedia::detect('image/png', 'image/jpeg', IW_JPEG))->toBe('image/png')
        ->and(InboxMedia::detect('application/octet-stream', null, IW_JPEG))->toBe('image/jpeg')
        ->and(InboxMedia::detect('', 'audio/ogg', 'bytes-sin-firma'))->toBe('audio/ogg')
        ->and(InboxMedia::detect('binary/octet-stream', 'image/jpeg', '<!DOCTYPE html><html><body>x</body></html>'))->toBe('text/html');
});

it('un enlace firmado con el dominio interno del servidor de Imagina Whats se pide a su dominio público', function () {
    Http::fake([
        'https://whats.test/storage/wa/9310.jpg*' => Http::response(IW_JPEG, 200, ['Content-Type' => 'image/jpeg']),
        '*' => Http::response('', 500),
    ]);
    iwMediaWebhook($this, ['id' => 9310, 'type' => 'image', 'attachments' => [['url' => 'http://localhost/storage/wa/9310.jpg?expires=1765100000&signature=f1rma', 'mime' => 'image/jpeg']]])->assertOk();

    $row = iwMediaRow($this);
    ($this->in)(fn () => (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions()->handle());
    expect(Storage::disk(InboxMedia::DISK)->get($row->refresh()->getAttribute('disk_path')))->toBe(IW_JPEG);
    // La firma y la consulta van tal cual; a localhost no se le pidió nada.
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://whats.test/storage/wa/9310.jpg?expires=1765100000&signature=f1rma');
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'localhost'));
});

it('una página de inicio de sesión no es el archivo: pide una URL nueva por la API y la baja', function () {
    Http::fake([
        'https://whats.test/files/9311*' => Http::response('', 302, ['Location' => '/login']),
        'https://whats.test/login' => Http::response('<!DOCTYPE html><html><body>Ingresar</body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
        'https://whats.test/api/v1/messages/9311' => Http::response(['data' => ['id' => 9311, 'attachments' => [['url' => 'https://whats.test/storage/wa/9311.jpg?expires=1&signature=s', 'mime' => 'image/jpeg']]]]),
        'https://whats.test/storage/wa/9311.jpg*' => Http::response(IW_JPEG, 200, ['Content-Type' => 'image/jpeg']),
    ]);
    iwMediaWebhook($this, ['id' => 9311, 'type' => 'image', 'attachments' => [['url' => 'https://whats.test/files/9311', 'mime' => 'image/jpeg']]])->assertOk();

    $row = iwMediaRow($this);
    ($this->in)(fn () => (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions()->handle());
    expect($row->refresh()->mime)->toBe('image/jpeg')
        ->and(Storage::disk(InboxMedia::DISK)->get($row->getAttribute('disk_path')))->toBe(IW_JPEG);
});

it('si el enlace firmado se niega con la clave, lo pide sin ella', function () {
    Http::fake(function (HttpRequest $r) {
        if (str_starts_with($r->url(), 'https://whats.test/storage/wa/9312.jpg')) {
            return $r->hasHeader('Authorization') ? Http::response('Forbidden', 403) : Http::response(IW_JPEG, 200, ['Content-Type' => 'image/jpeg']);
        }

        return Http::response('', 500);
    });
    iwMediaWebhook($this, ['id' => 9312, 'type' => 'image', 'attachments' => [['url' => 'https://whats.test/storage/wa/9312.jpg?expires=1&signature=s']]])->assertOk();

    $row = iwMediaRow($this);
    ($this->in)(fn () => (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions()->handle());
    expect(Storage::disk(InboxMedia::DISK)->get($row->refresh()->getAttribute('disk_path')))->toBe(IW_JPEG);
});

it('un 404 mientras Imagina Whats termina de escribir el archivo se reintenta en lugar de darlo por perdido', function () {
    $written = false;
    Http::fake(function (HttpRequest $r) use (&$written) {
        if (str_contains($r->url(), '/api/v1/messages/9313')) {
            return Http::response(['data' => ['id' => 9313, 'attachments' => [['url' => 'https://whats.test/storage/wa/9313.jpg?expires=1&signature=s']]]]);
        }
        if (str_starts_with($r->url(), 'https://whats.test/storage/wa/9313.jpg')) {
            return $written ? Http::response(IW_JPEG, 200, ['Content-Type' => 'image/jpeg']) : Http::response('<!DOCTYPE html><html>404</html>', 404, ['Content-Type' => 'text/html']);
        }

        return Http::response('', 500);
    });
    iwMediaWebhook($this, ['id' => 9313, 'type' => 'image', 'attachments' => [['url' => 'https://whats.test/storage/wa/9313.jpg?expires=1&signature=s', 'mime' => 'image/jpeg']]])->assertOk();

    $row = iwMediaRow($this);
    $first = (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions();
    ($this->in)(fn () => $first->handle());
    $first->assertReleased(15);
    $message = ($this->in)(fn () => Message::query()->findOrFail($row->message_id));
    expect($message->payload)->not->toHaveKey('media_problem');

    $written = true;
    $second = (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions();
    ($this->in)(fn () => $second->handle());
    $second->assertNotReleased();
    expect(Storage::disk(InboxMedia::DISK)->get($row->refresh()->getAttribute('disk_path')))->toBe(IW_JPEG);
});

it('dice por qué no se pudo: el permiso de la clave, un mensaje bloqueado; y la bandeja deja volver a intentar', function () {
    Queue::fake([StoreInboundMedia::class]);
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-prueba']);
    Http::fake([
        'https://cdn.test/*' => Http::response('Expired', 403),
        'https://whats.test/api/v1/messages/9314' => Http::response(['error' => ['code' => 'missing_ability', 'message' => 'Falta wa.read', 'details' => ['ability' => 'wa.read']]], 403),
        'https://whats.test/api/v1/messages/9315' => Http::response(['data' => ['id' => 9315, 'locked_at' => '2026-12-06T15:00:00Z', 'body' => null, 'attachments' => []]]),
    ]);
    iwMediaWebhook($this, ['id' => 9314, 'type' => 'image', 'attachments' => [['url' => 'https://cdn.test/9314.jpg', 'mime' => 'image/jpeg']]])->assertOk();
    $row = iwMediaRow($this);
    $message = ($this->in)(fn () => Message::query()->findOrFail($row->message_id));
    expect($message->payload['vision']['status'] ?? null)->toBe('pending');

    $job = (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions();
    ($this->in)(fn () => $job->handle());
    $job->assertNotReleased(); // un permiso que falta no se arregla esperando
    $message->refresh();
    expect($message->payload['media_problem'])->toMatchArray(['code' => 'key_permission', 'status' => 403, 'host' => 'whats.test'])
        ->and($message->payload['vision'])->toMatchArray(['status' => 'failed', 'reason' => 'download']);

    // La bandeja lo dice en la burbuja (sin la URL) y «Volver a intentar» lo baja otra vez y limpia el motivo.
    $api = "/api/w/{$this->ws->publicId()}/inbox";
    $conversation = ($this->in)(fn () => Conversation::query()->findOrFail($message->conversation_id));
    $bubble = collect($this->actingAs($this->owner)->getJson("{$api}/conversations/{$conversation->publicId()}")->assertOk()->json('messages'))->last();
    expect($bubble['attachments'][0]['ready'])->toBeFalse()
        ->and($bubble['attachments'][0]['problem'])->toMatchArray(['code' => 'key_permission', 'status' => 403, 'host' => 'whats.test'])
        ->and($bubble['attachments'][0]['problem'])->toHaveKey('at')
        ->and(json_encode($bubble))->not->toContain('cdn.test/9314');
    config(['igr-ai.enabled' => false]); // con la visión apagada también se puede volver a bajar
    $this->actingAs($this->owner)->postJson("{$api}/attachments/{$row->publicId()}/understand")->assertStatus(202)->assertJsonPath('key', 'download');
    Queue::assertPushed(StoreInboundMedia::class, 2);
    expect($message->refresh()->payload)->not->toHaveKey('media_problem');

    // Un mensaje que Imagina Whats ocultó (plan, créditos o bandeja apagada) dice eso.
    iwMediaWebhook($this, ['id' => 9315, 'type' => 'image', 'attachments' => []])->assertOk();
    $locked = ($this->in)(fn () => MessageAttachment::query()->whereNull('disk_path')->latest('id')->firstOrFail());
    ($this->in)(fn () => (new StoreInboundMedia($this->ws->id, $locked->id))->withFakeQueueInteractions()->handle());
    $lockedMessage = ($this->in)(fn () => Message::query()->findOrFail($locked->message_id));
    expect($lockedMessage->payload['media_problem']['code'] ?? null)->toBe('locked');
});

it('si el trabajo se cae, el chat no se queda «mirando el archivo» para siempre', function () {
    Queue::fake([StoreInboundMedia::class, UnderstandInboundMedia::class]);
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-prueba', 'igr-ai.media.transcription.provider' => 'local']);
    iwMediaWebhook($this, ['id' => 9316, 'type' => 'image', 'attachments' => [['url' => 'https://cdn.test/9316.jpg', 'mime' => 'image/jpeg']]])->assertOk();
    $row = iwMediaRow($this);

    // `failed()` corre fuera del middleware del job: sin espacio de trabajo puesto.
    (new StoreInboundMedia($this->ws->id, $row->id))->failed(new RuntimeException('timeout'));
    $message = ($this->in)(fn () => Message::query()->findOrFail($row->message_id));
    expect($message->payload['vision'])->toMatchArray(['status' => 'failed', 'reason' => 'download'])
        ->and($message->payload['media_problem']['code'] ?? null)->toBe('crashed');

    // Lo mismo al entender el archivo: la nota de voz no se queda en «Transcribiendo…».
    iwMediaWebhook($this, ['id' => 9317, 'type' => 'audio', 'attachments' => [['url' => 'https://cdn.test/9317.ogg', 'mime' => 'audio/ogg']]])->assertOk();
    $voice = ($this->in)(fn () => MessageAttachment::query()->where('kind', 'audio')->sole());
    (new UnderstandInboundMedia($this->ws->id, $voice->id, 'transcript'))->failed(new RuntimeException('timeout'));
    $voiceMessage = ($this->in)(fn () => Message::query()->findOrFail($voice->message_id));
    expect($voiceMessage->payload['transcript'])->toMatchArray(['status' => 'failed', 'reason' => 'provider']);
});
