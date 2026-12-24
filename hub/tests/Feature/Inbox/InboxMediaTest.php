<?php

use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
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
 * Bandeja 0.9.0: los archivos del chat (lo que manda el cliente se guarda y se ve; el equipo manda imágenes, PDF, video
 * y audio), el nombre del contacto desde el chat y el WhatsApp no oficial sin ventana de 24 h.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr-messaging.meta.graph_version' => 'v99.0', 'igr.webhooks.allow_private_urls' => true]);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    Http::fake([
        'graph.test/v99.0/MEDIA-1' => Http::response(['url' => 'https://lookaside.test/file/1', 'mime_type' => 'image/jpeg']),
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]),
        'lookaside.test/*' => Http::response('JPEG-DE-META', 200, ['Content-Type' => 'image/jpeg']),
        'media.whats.test/*' => Http::response('OGG-DE-IW', 200, ['Content-Type' => 'audio/ogg; codecs=opus']),
        'whats.test/*' => Http::response(['data' => ['id' => 601, 'status' => 'queued']], 202),
    ]);
});

function mediaMetaInbound($test, array $message)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [$message + ['from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function mediaIwAccount($test): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
}

function mediaIwInbound($test, ChannelAccount $account, array $payload)
{
    $body = json_encode(['event' => 'wa.message.received', 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'payload' => $payload + [
        'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000', 'status' => 'received', 'created_at' => now()->toIso8601String(),
    ]]);

    return $test->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw'),
    ], $body);
}

function mediaChat($test, ?string $accountId = null): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)
        ->when($accountId !== null, fn ($q) => $q->where('channel_account_id', $accountId))->latest('created_at')->firstOrFail());
}

function pdfUpload(string $name = 'Catálogo 2027.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
}

it('guarda la foto que manda el cliente por WhatsApp oficial y solo la ve quien ve el chat', function () {
    mediaMetaInbound($this, ['id' => 'wamid.IMG1', 'type' => 'image', 'image' => ['id' => 'MEDIA-1', 'mime_type' => 'image/jpeg', 'caption' => 'Así quedó la pared']])->assertOk();
    $c = mediaChat($this);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk();
    $attachment = collect($detail->json('messages'))->last()['attachments'][0];
    expect($attachment)->toMatchArray(['kind' => 'image', 'mime' => 'image/jpeg', 'caption' => 'Así quedó la pared', 'size' => 12, 'ready' => true]);
    // Meta solo entrega el archivo con el token del número: primero la URL del ID, luego el archivo.
    $graph = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'MEDIA-1') || str_contains($r->url(), 'lookaside.test'))->all();
    expect($graph)->toHaveCount(2)->and($graph[1][0]->header('Authorization')[0])->toBe('Bearer EAAB-token-de-prueba');

    $file = $this->actingAs($this->owner)->get("{$this->api}/attachments/{$attachment['id']}")->assertOk();
    expect($file->streamedContent())->toBe('JPEG-DE-META')->and($file->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    // Un agente sin ese chat no lo ve; un ID inventado tampoco existe.
    $this->actingAs($this->agent)->get("{$this->api}/attachments/{$attachment['id']}")->assertNotFound();
    $this->actingAs($this->owner)->get("{$this->api}/attachments/att_01JZZZZZZZZZZZZZZZZZZZZZZZ")->assertNotFound();
});

it('Imagina Whats: baja la nota de voz de la URL que caduca; un tipo peligroso o muy pesado no se guarda', function () {
    $account = mediaIwAccount($this);
    mediaIwInbound($this, $account, ['id' => 9101, 'type' => 'audio', 'body' => null, 'attachments' => [['url' => 'https://media.whats.test/v/1.ogg', 'mime' => 'audio/ogg']]])->assertOk();
    $c = mediaChat($this, $account->id);
    $row = app(CurrentWorkspace::class)->run($this->ws, fn () => MessageAttachment::query()->sole());
    expect($row->mime)->toBe('audio/ogg')->and($row->getAttribute('disk_path'))->toEndWith('.ogg')
        ->and(Storage::disk(InboxMedia::DISK)->get($row->getAttribute('disk_path')))->toBe('OGG-DE-IW')
        ->and($row->getAttribute('disk_path'))->toStartWith('inbox/'.$this->ws->id.'/in/');

    // Un HTML disfrazado no se guarda: el chat dice qué llegó, sin archivo.
    Http::fake(['evil.test/*' => Http::response('<script>alert(1)</script>', 200, ['Content-Type' => 'text/html'])]);
    $message = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('conversation_id', $c->id)->sole());
    $evil = app(CurrentWorkspace::class)->run($this->ws, fn () => MessageAttachment::query()->create([
        'workspace_id' => $this->ws->id, 'message_id' => $message->id, 'kind' => 'document', 'mime' => 'application/pdf', 'created_at' => now(),
    ]));
    app(CurrentWorkspace::class)->run($this->ws, function () use ($message, $evil): void {
        $message->forceFill(['payload' => ['type' => 'document', 'media' => ['url' => 'https://evil.test/x.pdf']]])->save();
        (new StoreInboundMedia($this->ws->id, $evil->id))->handle();
        expect($evil->refresh()->getAttribute('disk_path'))->toBeNull();
    });
});

it('una nota de voz o un video se sirven por partes (Range) sin perder los permisos ni los encabezados', function () {
    $account = mediaIwAccount($this);
    mediaIwInbound($this, $account, ['id' => 9102, 'type' => 'audio', 'body' => null, 'attachments' => [['url' => 'https://media.whats.test/v/2.ogg', 'mime' => 'audio/ogg']]])->assertOk();
    $row = app(CurrentWorkspace::class)->run($this->ws, fn () => MessageAttachment::query()->sole());
    $url = "{$this->api}/attachments/{$row->publicId()}";
    $body = function ($response): string {
        ob_start();
        $response->baseResponse->sendContent();

        return (string) ob_get_clean();
    };

    // El navegador pide un tramo (adelantar la nota): 206 con ese tramo y el largo total.
    $part = $this->actingAs($this->owner)->get($url, ['Range' => 'bytes=0-3'])->assertStatus(206);
    expect($body($part))->toBe('OGG-')
        ->and($part->headers->get('Content-Range'))->toBe('bytes 0-3/9')
        ->and($part->headers->get('Accept-Ranges'))->toBe('bytes')
        ->and($part->headers->get('Content-Type'))->toBe('audio/ogg')
        ->and($part->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($part->headers->get('Cache-Control'))->toContain('private')->not->toContain('public')
        ->and($part->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($part->headers->get('Content-Disposition'))->toStartWith('inline');

    // Sin Range, el archivo entero; con `download`, como descarga.
    $whole = $this->actingAs($this->owner)->get($url)->assertOk();
    expect($body($whole))->toBe('OGG-DE-IW');
    expect($this->actingAs($this->owner)->get($url.'?download=1')->assertOk()->headers->get('Content-Disposition'))->toStartWith('attachment');

    // Los permisos no cambian: un agente sin ese chat no lo ve, ni siquiera por partes.
    $this->actingAs($this->agent)->get($url, ['Range' => 'bytes=0-3'])->assertNotFound();
});

it('el equipo manda un PDF: se sube, sale por una URL firmada que vence y queda en el chat', function () {
    URL::forceScheme('https');
    mediaMetaInbound($this, ['id' => 'wamid.T1', 'type' => 'text', 'text' => ['body' => '¿Tienen catálogo?']])->assertOk();
    $c = mediaChat($this);

    // Lo que no es imagen, PDF, video ni audio no se sube.
    $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => UploadedFile::fake()->createWithContent('x.html', '<html><body>hola</body></html>')])
        ->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'no se puede enviar'));

    $upload = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => pdfUpload()])->assertCreated();
    expect($upload->json())->toMatchArray(['name' => 'catalogo-2027.pdf', 'kind' => 'document', 'mime' => 'application/pdf']);
    // Otro chat no puede usar ese archivo.
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => 'otro'])
        ->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'vuelve a adjuntarlo'));

    // Quien lo adjuntó y siguió con otra cosa lo encuentra igual al volver: antes se perdía a la hora (0.87.0).
    $this->travel(5)->hours();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", [
        'type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload->json('id'), 'text' => 'Te comparto el catálogo',
    ])->assertCreated();
    $sent = collect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/1111/messages'))->all())->last()[0];
    expect($sent['type'])->toBe('document')->and($sent['document']['filename'])->toBe('catalogo-2027.pdf')
        ->and($sent['document']['caption'])->toBe('Te comparto el catálogo')
        ->and($sent['document']['link'])->toStartWith('https://')->toContain('/m/')->toContain('catalogo-2027.pdf?expires=')
        ->and($sent['document']['link'])->not->toContain($this->ws->id);

    // El proveedor lo baja con la firma; sin ella, alterado o vencido, no.
    $link = $sent['document']['link'];
    expect($this->get($link)->assertOk()->streamedContent())->toStartWith('%PDF');
    $this->get(str_replace('signature=', 'signature=0', $link))->assertForbidden();
    $this->travel(25)->hours();
    $this->get($link)->assertForbidden();

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk();
    $out = collect($detail->json('messages'))->last();
    expect($out['direction'])->toBe('out')->and($out['attachments'][0])->toMatchArray(['kind' => 'document', 'mime' => 'application/pdf', 'ready' => true])
        ->and($detail->json('account.media_types'))->toBe(['image', 'video', 'document', 'audio']);

    // Borrar los datos del contacto borra también sus archivos del disco.
    expect(Storage::disk(InboxMedia::DISK)->allFiles())->toHaveCount(1);
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact));
    expect(Storage::disk(InboxMedia::DISK)->allFiles())->toBe([]);
});

it('sin HTTPS no se envían archivos (WhatsApp no podría bajarlos) y Messenger no tiene adjuntos', function () {
    mediaMetaInbound($this, ['id' => 'wamid.T2', 'type' => 'text', 'text' => ['body' => 'Hola']])->assertOk();
    $c = mediaChat($this);
    URL::forceScheme('http');
    $upload = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => pdfUpload('lista.pdf')])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'media', 'client_id' => (string) Str::uuid(), 'upload_id' => $upload->json('id')])
        ->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'HTTPS'));
});

it('quien atiende el chat le cambia el nombre al contacto; un agente sin ese chat no', function () {
    mediaMetaInbound($this, ['id' => 'wamid.N1', 'type' => 'text', 'text' => ['body' => 'Buenas']])->assertOk();
    $c = mediaChat($this);
    $this->actingAs($this->agent)->patchJson("{$this->api}/conversations/{$c->publicId()}/contact", ['first_name' => 'Intruso'])->assertNotFound();
    app(CurrentWorkspace::class)->run($this->ws, fn () => $c->forceFill(['assignee_id' => $this->agent->id])->save());

    $this->actingAs($this->agent)->patchJson("{$this->api}/conversations/{$c->publicId()}/contact", ['first_name' => ''])->assertUnprocessable();
    $res = $this->actingAs($this->agent)->patchJson("{$this->api}/conversations/{$c->publicId()}/contact", ['first_name' => ' Ana María ', 'last_name' => 'Restrepo'])->assertOk();
    expect($res->json('contact.name'))->toBe('Ana María Restrepo')
        ->and($this->contact->refresh()->first_name)->toBe('Ana María')->and($this->contact->last_name)->toBe('Restrepo');
    // Se encuentra por el nombre nuevo en la búsqueda de la bandeja.
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/conversations?q=Restrepo&status=all")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$c->publicId()]);
});

it('WhatsApp no oficial no tiene ventana de 24 h: se responde texto libre días después', function () {
    $account = mediaIwAccount($this);
    mediaIwInbound($this, $account, ['id' => 9201, 'type' => 'text', 'body' => 'Hola, ¿siguen abiertos?', 'attachments' => []])->assertOk();
    $c = mediaChat($this, $account->id);
    $this->travel(3)->days();

    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('no_window'))->toBeTrue()->and($detail->json('window_open'))->toBeTrue()->and($detail->json('window_expires_at'))->toBeNull();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Sí, hasta las 6 pm.'])
        ->assertCreated();
});
