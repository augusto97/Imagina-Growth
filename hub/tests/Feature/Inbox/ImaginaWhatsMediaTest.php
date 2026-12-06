<?php

declare(strict_types=1);

use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsMedia;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Models\ChannelAccount;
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
    $job->job->attempts = 4;
    ($this->in)(fn () => $job->handle());
    $job->assertNotReleased();
    $message = ($this->in)(fn () => Message::query()->findOrFail($lost->message_id));
    expect($lost->refresh()->getAttribute('disk_path'))->toBeNull()
        ->and($message->payload['transcript']['status'] ?? null)->toBe('failed')
        ->and($message->payload['transcript']['reason'] ?? null)->toBe('download');
});

it('lee el adjunto con los nombres de campo que se han visto y arregla la URL', function () {
    expect(ImaginaWhatsMedia::attachment(['type' => 'image', 'attachments' => [['download_url' => 'https://x.test/a', 'mime_type' => 'image/png']]]))
        ->toMatchArray(['url' => 'https://x.test/a', 'mime' => 'image/png', 'kind' => 'image'])
        ->and(ImaginaWhatsMedia::attachment(['type' => 'voice', 'attachments' => []]))->toMatchArray(['url' => null, 'mime' => 'audio/ogg', 'kind' => 'audio'])
        ->and(ImaginaWhatsMedia::attachment(['type' => 'audio', 'attachments' => [['url' => 'https://x.test/b', 'transcript' => 'hola']]]))->toMatchArray(['transcript' => 'hola', 'mime' => 'audio/ogg'])
        ->and(ImaginaWhatsMedia::attachment(['type' => 'text', 'body' => 'hola', 'attachments' => []]))->toBeNull()
        ->and(ImaginaWhatsMedia::absolute('/storage/x.ogg'))->toBe('https://whats.test/storage/x.ogg')
        ->and(ImaginaWhatsMedia::absolute('http://whats.test/m/1'))->toBe('https://whats.test/m/1')
        ->and(ImaginaWhatsMedia::absolute('http://otro.test/m/1'))->toBe('http://otro.test/m/1')
        ->and(ImaginaWhatsMedia::absolute('ftp://otro.test/m/1'))->toBeNull()
        ->and(ImaginaWhatsMedia::ownHost('https://whats.test/m/1'))->toBeTrue()
        ->and(ImaginaWhatsMedia::ownHost('https://whats.test.evil.test/m/1'))->toBeFalse();
    // El tipo de un archivo: el encabezado manda; si es genérico, el contenido o lo que avisó el proveedor; un HTML no pasa.
    expect(InboxMedia::detect('image/png', 'image/jpeg', IW_JPEG))->toBe('image/png')
        ->and(InboxMedia::detect('application/octet-stream', null, IW_JPEG))->toBe('image/jpeg')
        ->and(InboxMedia::detect('', 'audio/ogg', 'bytes-sin-firma'))->toBe('audio/ogg')
        ->and(InboxMedia::detect('binary/octet-stream', 'image/jpeg', '<!DOCTYPE html><html><body>x</body></html>'))->toBe('text/html');
});
