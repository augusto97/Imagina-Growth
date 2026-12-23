<?php

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.32.0, revisión de módulos C9: fotos, PDF, video y audio por Messenger e Instagram. La Send API de Meta recibe el
 * archivo por URL (`attachment {type, payload {url, is_reusable}}`) y no junta texto y adjunto en un mismo mensaje: el
 * archivo sale primero y el pie como un mensaje aparte. Instagram no recibe audio (la bandeja sube MP3 y OGG).
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    [$this->messenger, $this->instagram] = ($this->in)(fn () => [
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => 'Pinturas La 14',
            'status' => 'active', 'is_default' => true, 'external_id' => '5551', 'identity' => 'Pinturas La 14',
            'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token-de-la-pagina']]),
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@pinturasla14',
            'status' => 'active', 'is_default' => true, 'external_id' => '1784', 'identity' => '@pinturasla14',
            'config' => ['page_id' => '5551', 'ig_user_id' => '1784', 'page_access_token' => 'EAAP-token-de-la-pagina']]),
    ]);
    $this->sent = [];
    $this->captionFails = false;
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if ($r->method() === 'POST' && str_ends_with($path, '/messages')) {
            $body = json_decode($r->body(), true);
            $this->sent[] = $body;
            if ($this->captionFails && isset($body['message']['text'])) {
                return Http::response(['error' => ['message' => 'Temporary error', 'code' => 2]], 500);
            }

            return Http::response(['recipient_id' => '1', 'message_id' => 'm_OUT'.count($this->sent)]);
        }

        return Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100]], 400);
    }]);
});

/** Un mensaje del cliente por Messenger (`page`) o Instagram (`instagram`), con la firma de la app. */
function cppInbound($test, string $sender, string $owner, string $object, string $mid)
{
    $body = json_encode(['object' => $object, 'entry' => [['id' => $owner, 'time' => now()->getTimestampMs(), 'messaging' => [
        ['sender' => ['id' => $sender], 'recipient' => ['id' => $owner], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => $mid, 'text' => '¿Tienen catálogo?']],
    ]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function cppChat($test, ChannelAccount $account): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('channel_account_id', $account->id)->sole());
}

/** Sube un archivo a la bandeja y lo manda con el pie, como el editor. */
function cppSendFile($test, Conversation $c, UploadedFile $file, string $text = '')
{
    $upload = $test->actingAs($test->owner)->post("{$test->api}/conversations/{$c->publicId()}/attachments", ['file' => $file])->assertCreated();

    return $test->actingAs($test->owner)->postJson("{$test->api}/conversations/{$c->publicId()}/messages", [
        'type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload->json('id'), 'text' => $text,
    ]);
}

function cppPdf(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('Lista de precios.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
}

function cppPng(): UploadedFile
{
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent('pared.png', (string) ob_get_clean());
}

it('Messenger: el PDF va como adjunto `file` por URL firmada y el pie después; la bandeja ofrece los cuatro tipos', function () {
    cppInbound($this, '9001', '5551', 'page', 'm_IN1')->assertOk();
    $c = cppChat($this, $this->messenger);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('account.media_types'))->toBe(['image', 'video', 'document', 'audio']);

    cppSendFile($this, $c, cppPdf(), 'Te comparto la lista')->assertCreated();

    expect($this->sent)->toHaveCount(2);
    [$file, $caption] = $this->sent;
    expect($file['recipient'])->toBe(['id' => '9001'])->and($file['messaging_type'])->toBe('RESPONSE')
        ->and($file['message']['attachment']['type'])->toBe('file')
        ->and($file['message']['attachment']['payload']['is_reusable'])->toBeFalse()
        ->and($file['message']['attachment']['payload']['url'])->toStartWith('https://')->toContain('/m/')->toContain('lista-de-precios.pdf?expires=')
        ->and($file['message'])->not->toHaveKey('text')
        ->and($caption['recipient'])->toBe(['id' => '9001'])->and($caption['message'])->toBe(['text' => 'Te comparto la lista']);
    // Meta baja el archivo con la firma.
    expect($this->get($file['message']['attachment']['payload']['url'])->assertOk()->streamedContent())->toStartWith('%PDF');

    // En el chat quedan los dos (0.84.0), cada uno con el ID que le dio Meta.
    [$out, $text] = ($this->in)(fn () => Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->orderBy('id')->get()->all());
    expect($out->status)->toBe('sent')->and($out->provider_message_id)->toBe('m_OUT1')->and($out->payload['media']['type'])->toBe('document')
        ->and($text->status)->toBe('sent')->and($text->provider_message_id)->toBe('m_OUT2')->and($text->payload['text'])->toBe('Te comparto la lista');
    $shown = collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk()->json('messages'))->firstWhere('id', $out->publicId());
    expect($shown['attachments'][0])->toMatchArray(['kind' => 'document', 'mime' => 'application/pdf', 'ready' => true]);
});

it('Instagram: foto sin pie en un solo mensaje y PDF; el audio no se deja enviar', function () {
    cppInbound($this, '7001', '1784', 'instagram', 'ig_IN1')->assertOk();
    $c = cppChat($this, $this->instagram);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('account.media_types'))->toBe(['image', 'video', 'document']);

    cppSendFile($this, $c, cppPng())->assertCreated();
    expect($this->sent)->toHaveCount(1)
        ->and($this->sent[0]['recipient'])->toBe(['id' => '7001'])
        ->and($this->sent[0]['message']['attachment']['type'])->toBe('image')
        ->and($this->sent[0]['message']['attachment']['payload']['url'])->toContain('pared.png?expires=');

    cppSendFile($this, $c, cppPdf())->assertCreated();
    expect($this->sent)->toHaveCount(2)->and($this->sent[1]['message']['attachment']['type'])->toBe('file');

    // Un MP3: Instagram no lo recibe; la bandeja lo dice antes de intentar.
    $mp3 = UploadedFile::fake()->createWithContent('nota.mp3', "ID3\x04\x00\x00\x00\x00\x00\x00".str_repeat("\xFF\xFB\x90\x64".str_repeat("\x00", 413), 3));
    cppSendFile($this, $c, $mp3)->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'no permite enviar ese tipo de archivo'));
    expect($this->sent)->toHaveCount(2);
});

it('si el texto falla, el archivo ya salió y no se repite: el texto queda esperando su propio intento', function () {
    cppInbound($this, '9001', '5551', 'page', 'm_IN2')->assertOk();
    $c = cppChat($this, $this->messenger);
    $this->captionFails = true;

    cppSendFile($this, $c, cppPng(), 'Así queda la pared')->assertCreated();

    expect($this->sent)->toHaveCount(2)->and($this->sent[0]['message'])->toHaveKey('attachment');
    [$out, $text] = ($this->in)(fn () => Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->orderBy('id')->get()->all());
    expect($out->status)->toBe('sent')->and($out->provider_message_id)->toBe('m_OUT1')->and($text->status)->not->toBe('sent');
});

it('lo automático llega junto al driver: el archivo queda enviado aunque el pie falle, y no se repite', function () {
    Log::spy();
    $this->captionFails = true;
    $sent = app(DriverRegistry::class)->for('meta_messenger')->send($this->messenger, new OutgoingMessage(messageId: 'msg_1', to: '9001', isMarketing: false, text: 'Así queda la pared',
        media: ['type' => 'image', 'url' => 'https://hub.test/m/x/pared.png']));

    expect($sent->ok)->toBeTrue()->and($sent->providerMessageId)->toBe('m_OUT1')->and($this->sent)->toHaveCount(2);
    // Se registra sin datos del contacto: solo el proveedor y el código.
    Log::shouldHaveReceived('warning')->withArgs(fn (string $event, array $ctx) => $event === 'igr.messaging.meta_social_caption_failed'
        && $ctx === ['provider' => 'meta_messenger', 'code' => '2'])->once();
});

it('el driver no manda un tipo que no recibe ni una URL que no es https', function () {
    $drivers = app(DriverRegistry::class);
    $instagram = $drivers->for('meta_instagram');
    $messenger = $drivers->for('meta_messenger');

    $audio = $instagram->send($this->instagram, new OutgoingMessage(messageId: 'msg_1', to: '7001', isMarketing: false, text: '', media: ['type' => 'audio', 'url' => 'https://hub.test/m/x/nota.mp3']));
    $http = $messenger->send($this->messenger, new OutgoingMessage(messageId: 'msg_2', to: '9001', isMarketing: false, text: 'Mira', media: ['type' => 'image', 'url' => 'http://hub.test/m/x/foto.jpg']));
    $empty = $messenger->send($this->messenger, new OutgoingMessage(messageId: 'msg_3', to: '9001', isMarketing: false, text: ''));

    expect($audio->ok)->toBeFalse()->and($audio->errorCode)->toBe('media_not_supported')
        ->and($http->ok)->toBeFalse()->and($http->errorCode)->toBe('media_not_supported')
        ->and($empty->ok)->toBeFalse()->and($this->sent)->toBe([])
        ->and($messenger->capabilities()->sends('audio'))->toBeTrue()
        ->and($instagram->capabilities()->sends('audio'))->toBeFalse()
        ->and($drivers->for('web')->capabilities()->media)->toBe(['image', 'document']);
});
