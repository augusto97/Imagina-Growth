<?php

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Notas de voz (0.37.0): una persona del equipo graba su voz en la bandeja y sale como nota de voz. La grabación es
 * real (Chromium, `tests/fixtures/voice/nota.ogg`, la misma que convierte `oggOpus.ts` en el navegador). Sin IA.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr-messaging.meta.graph_version' => 'v99.0']);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    Http::fake([
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]),
        'whats.test/*' => Http::response(['data' => ['id' => 701, 'status' => 'queued']], 202),
    ]);
});

function voiceNote(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('nota-de-voz-2026-12-10-1000.ogg', (string) file_get_contents(base_path('tests/fixtures/voice/nota.ogg')));
}

function voiceMetaChat($test): Conversation
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['id' => 'wamid.IN'.Str::random(6), 'type' => 'text', 'text' => ['body' => '¿Me explicas cómo funciona?'], 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();

    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)->latest('created_at')->firstOrFail());
}

function voiceMetaSent(): array
{
    return collect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/1111/messages'))->all())->map(fn ($pair) => $pair[0]->data())->values()->all();
}

it('la nota de voz grabada sale por WhatsApp oficial como nota de voz (Ogg con Opus y voice)', function () {
    $c = voiceMetaChat($this);
    $upload = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => voiceNote(), 'voice' => '1'])->assertCreated();
    expect($upload->json())->toMatchArray(['kind' => 'audio', 'mime' => 'audio/ogg', 'voice' => true])
        ->and($upload->json('name'))->toEndWith('.ogg');

    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", [
        'type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload->json('id'),
    ])->assertCreated();
    $sent = collect(voiceMetaSent())->last();
    expect($sent['type'])->toBe('audio')
        ->and($sent['audio']['voice'])->toBeTrue()
        ->and($sent['audio'])->not->toHaveKey('caption')
        ->and($sent['audio']['link'])->toStartWith('https://');
    // Meta baja exactamente la grabación.
    expect($this->get($sent['audio']['link'])->assertOk()->streamedContent())->toStartWith('OggS');

    // En el chat queda como un audio que se escucha.
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk();
    expect(collect($detail->json('messages'))->last()['attachments'][0])->toMatchArray(['kind' => 'audio', 'mime' => 'audio/ogg', 'ready' => true]);
});

it('un audio que no es Ogg con Opus sale como audio aunque diga que es nota de voz; un WebM sin convertir no se sube', function () {
    $c = voiceMetaChat($this);
    $mp3 = UploadedFile::fake()->createWithContent('saludo.mp3', "ID3\x03\x00\x00\x00\x00\x00\x0a".str_repeat("\x00", 10)."\xff\xfb\x90\x64".str_repeat("\x00", 400));
    $upload = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => $mp3, 'voice' => '1'])->assertCreated();
    expect($upload->json())->toMatchArray(['kind' => 'audio', 'mime' => 'audio/mpeg', 'voice' => false]);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", [
        'type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload->json('id'),
    ])->assertCreated();
    expect(collect(voiceMetaSent())->last()['audio'])->not->toHaveKey('voice');

    // Un archivo de audio adjunto (sin `voice`) tampoco va como nota de voz, aunque sea Ogg con Opus.
    $plain = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => voiceNote()])->assertCreated();
    expect($plain->json('voice'))->toBeFalse();

    // Lo que graba Chrome (WebM) se convierte en el navegador: el hub no lo acepta tal cual.
    $webm = UploadedFile::fake()->createWithContent('nota.webm', (string) file_get_contents(base_path('tests/fixtures/voice/nota.webm')));
    $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => $webm, 'voice' => '1'])
        ->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'no se puede enviar'));
    expect(InboxMedia::isOggOpus((string) file_get_contents(base_path('tests/fixtures/voice/nota.ogg'))))->toBeTrue()
        ->and(InboxMedia::isOggOpus((string) file_get_contents(base_path('tests/fixtures/voice/nota.webm'))))->toBeFalse();
});

it('«Enviar más tarde» con una nota de voz la manda a su hora, todavía como nota de voz', function () {
    $c = voiceMetaChat($this);
    $upload = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => voiceNote(), 'voice' => '1'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/scheduled", ['type' => 'media', 'upload_id' => $upload->json('id'), 'at' => '2026-12-10T15:00'])
        ->assertCreated();
    expect(voiceMetaSent())->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    $sent = voiceMetaSent();
    expect($sent)->toHaveCount(1)->and($sent[0]['type'])->toBe('audio')->and($sent[0]['audio']['voice'])->toBeTrue();
});

it('«Enviar más tarde» con un audio y texto manda el texto después, aparte (el audio no lleva pie)', function () {
    $c = voiceMetaChat($this);
    $upload = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => voiceNote(), 'voice' => '1'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/scheduled", [
        'type' => 'media', 'upload_id' => $upload->json('id'), 'text' => 'Te explico en el audio', 'at' => '2026-12-10T15:00',
    ])->assertCreated();

    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    $sent = voiceMetaSent();
    expect($sent)->toHaveCount(2)
        ->and($sent[0]['type'])->toBe('audio')->and($sent[0]['audio']['voice'])->toBeTrue()->and($sent[0]['audio'])->not->toHaveKey('caption')
        ->and($sent[1]['type'])->toBe('text')->and($sent[1]['text']['body'])->toBe('Te explico en el audio');

    // Otra vuelta no repite nada.
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect(voiceMetaSent())->toHaveCount(2);
});

it('por Imagina Whats la nota de voz sale como el audio Ogg, sin texto', function () {
    $account = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
    $body = json_encode(['event' => 'wa.message.received', 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'payload' => [
        'id' => 9301, 'type' => 'text', 'body' => 'Hola', 'attachments' => [],
        'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000', 'status' => 'received', 'created_at' => now()->toIso8601String(),
    ]]);
    $this->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign((string) $body, 'sec-iw'),
    ], $body)->assertOk();
    $c = app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->where('channel_account_id', $account->id)->firstOrFail());

    $upload = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => voiceNote(), 'voice' => '1'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", [
        'type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload->json('id'),
    ])->assertCreated();
    $sent = collect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages/whatsapp'))->all())->last()[0]->data();
    expect($sent['type'])->toBe('media')->and($sent['media_url'])->toStartWith('https://')->toContain('.ogg')
        ->and($sent)->not->toHaveKey('body');
});
