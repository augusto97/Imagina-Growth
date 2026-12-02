<?php

use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Bandeja 0.10.2: la ubicación y la tarjeta de contacto que comparte el cliente se ven como tarjetas, y su reacción
 * queda pegada al mensaje al que reaccionó (sin crear otro mensaje ni despertar al agente). Los archivos pesados ni se
 * descargan: se miran en la app del canal.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr-messaging.meta.graph_version' => 'v99.0', 'igr.webhooks.allow_private_urls' => true]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    Http::fake([
        'graph.test/v99.0/MEDIA-BIG' => Http::response(['url' => 'https://lookaside.test/file/big', 'mime_type' => 'video/mp4', 'file_size' => 40 * 1024 * 1024]),
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]], 'recipient_id' => '1', 'message_id' => 'm_'.Str::random(6)]),
        'lookaside.test/*' => Http::response('VIDEO', 200, ['Content-Type' => 'video/mp4']),
        'whats.test/*' => Http::response(['data' => ['id' => 601, 'status' => 'queued']], 202),
    ]);
});

function sharedMetaInbound($test, array $message)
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

function sharedChat($test, ?string $accountId = null): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)
        ->when($accountId !== null, fn ($q) => $q->where('channel_account_id', $accountId))->latest('created_at')->firstOrFail());
}

/** Un mensaje que el equipo ya mandó por esa cuenta, con el ID que le dio el proveedor. */
function sharedOutbound($test, Conversation $c, ChannelAccount $account, string $providerId): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $c, $account, $providerId) {
        $m = Message::query()->create([
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $account->id, 'channel' => $account->channel,
            'provider' => $account->provider, 'provider_message_id' => $providerId, 'direction' => 'out', 'kind' => MessageKind::Service,
            'source_type' => 'inbox', 'status' => 'sent', 'payload' => ['type' => 'text', 'text' => 'Te mando el catálogo'], 'queued_at' => now(),
        ]);
        $m->forceFill(['conversation_id' => $c->id])->save();

        return $m;
    });
}

function sharedDetail($test, Conversation $c): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/conversations/{$c->publicId()}")->assertOk()->json('messages');
}

it('muestra la ubicación que comparte el cliente por WhatsApp oficial, con nombre, dirección y coordenadas', function () {
    sharedMetaInbound($this, ['id' => 'wamid.LOC1', 'type' => 'location', 'location' => [
        'latitude' => 5.0689123456, 'longitude' => -75.5174, 'name' => 'Pinturas La 14', 'address' => 'Cra 23 #65-10, Manizales',
    ]])->assertOk();
    $c = sharedChat($this);
    $last = collect(sharedDetail($this, $c))->last();
    expect($last['type'])->toBe('location')->and($last['text'])->toBeNull()
        ->and($last['location'])->toBe(['lat' => 5.068912, 'lng' => -75.5174, 'name' => 'Pinturas La 14', 'address' => 'Cra 23 #65-10, Manizales'])
        ->and($last['contacts'])->toBeNull()->and($last['reaction'])->toBeNull();
    // La lista de chats dice qué fue («Ubicación») aunque no haya texto.
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk();
    expect(collect($list->json('data'))->firstWhere('id', $c->publicId())['preview'])->toMatchArray(['text' => null, 'type' => 'location']);
    // Sigue siendo un mensaje del cliente: queda por responder.
    expect($c->unread_count)->toBe(1);
});

it('muestra la tarjeta de contacto con nombre, empresa, correo y teléfonos', function () {
    sharedMetaInbound($this, ['id' => 'wamid.VC1', 'type' => 'contacts', 'contacts' => [[
        'name' => ['formatted_name' => 'Carlos Pérez', 'first_name' => 'Carlos'],
        'phones' => [['phone' => '+57 310 555 1234', 'wa_id' => '573105551234', 'type' => 'CELL'], ['phone' => '+57 310 555 1234']],
        'emails' => [['email' => 'carlos@ejemplo.com', 'type' => 'WORK']],
        'org' => ['company' => 'Taller Pérez'],
    ], [
        'name' => ['first_name' => 'Sin', 'last_name' => 'Número'], 'phones' => [],
    ]]])->assertOk();
    $last = collect(sharedDetail($this, sharedChat($this)))->last();
    expect($last['type'])->toBe('contacts')
        ->and($last['contacts'])->toBe([
            ['name' => 'Carlos Pérez', 'phones' => ['+57 310 555 1234'], 'email' => 'carlos@ejemplo.com', 'company' => 'Taller Pérez'],
            ['name' => 'Sin Número', 'phones' => []],
        ]);
});

it('la reacción del cliente queda pegada al mensaje, no crea otro, no toca la ventana y se puede quitar', function () {
    sharedMetaInbound($this, ['id' => 'wamid.IN1', 'type' => 'text', 'text' => ['body' => 'Hola, ¿tienen vinilo blanco?']])->assertOk();
    $c = sharedChat($this);
    $out = sharedOutbound($this, $c, $this->wa, 'wamid.OUT-CAT');
    $before = ($this->in)(fn () => [Message::query()->count(), $c->fresh()->window_expires_at?->toIso8601String(), $c->fresh()->unread_count]);

    $this->travel(2)->hours();
    sharedMetaInbound($this, ['id' => 'wamid.R1', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.OUT-CAT', 'emoji' => '❤️']])->assertOk();
    $after = ($this->in)(fn () => [Message::query()->count(), $c->fresh()->window_expires_at?->toIso8601String(), $c->fresh()->unread_count]);
    expect($after)->toBe($before);
    $mine = collect(sharedDetail($this, $c))->firstWhere('id', $out->publicId());
    expect($mine['reaction'])->toBe('❤️')->and($mine['text'])->toBe('Te mando el catálogo');

    // Cambiarla reemplaza el emoji; quitarla (emoji vacío) la borra.
    sharedMetaInbound($this, ['id' => 'wamid.R2', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.OUT-CAT', 'emoji' => '👍']])->assertOk();
    expect(collect(sharedDetail($this, $c))->firstWhere('id', $out->publicId())['reaction'])->toBe('👍');
    sharedMetaInbound($this, ['id' => 'wamid.R3', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.OUT-CAT']])->assertOk();
    expect(collect(sharedDetail($this, $c))->firstWhere('id', $out->publicId())['reaction'])->toBeNull();

    // A un mensaje que ya no está (o de otra cuenta): no pasa nada.
    sharedMetaInbound($this, ['id' => 'wamid.R4', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.VIEJO', 'emoji' => '😂']])->assertOk();
    expect(($this->in)(fn () => Message::query()->count()))->toBe($before[0]);
});

it('Messenger e Instagram: la reacción llega por nombre o emoji y se quita con unreact', function () {
    $messenger = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
        'display_name' => 'Pinturas La 14', 'status' => 'active', 'is_default' => true, 'external_id' => '5551', 'identity' => 'Pinturas La 14',
        'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token-de-la-pagina']]));
    $post = function (array $event) {
        $body = json_encode(['object' => 'page', 'entry' => [['id' => '5551', 'time' => now()->getTimestampMs(), 'messaging' => [
            ['sender' => ['id' => '9001'], 'recipient' => ['id' => '5551'], 'timestamp' => now()->getTimestampMs()] + $event,
        ]]]]);

        return $this->call('POST', '/webhooks/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
        ], $body);
    };
    $post(['message' => ['mid' => 'm_IN1', 'text' => 'Hola']])->assertOk();
    $c = ($this->in)(fn () => Conversation::query()->where('channel_account_id', $messenger->id)->sole());
    $contact = ($this->in)(fn () => $c->contact_id);
    $out = ($this->in)(function () use ($contact, $messenger, $c) {
        $m = Message::query()->create([
            'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel_account_id' => $messenger->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
            'provider_message_id' => 'm_OUT1', 'direction' => 'out', 'kind' => MessageKind::Service, 'source_type' => 'inbox', 'status' => 'sent',
            'payload' => ['type' => 'text', 'text' => 'Claro que sí'], 'queued_at' => now(),
        ]);
        $m->forceFill(['conversation_id' => $c->id])->save();

        return $m;
    });
    $count = ($this->in)(fn () => Message::query()->count());

    $post(['reaction' => ['mid' => 'm_OUT1', 'action' => 'react', 'reaction' => 'love']])->assertOk();
    expect(($this->in)(fn () => $out->fresh()->payload['reaction']['emoji'] ?? null))->toBe('❤️')
        ->and(($this->in)(fn () => Message::query()->count()))->toBe($count);
    $post(['reaction' => ['mid' => 'm_OUT1', 'action' => 'react', 'reaction' => 'other', 'emoji' => '🔥']])->assertOk();
    expect(($this->in)(fn () => $out->fresh()->payload['reaction']['emoji'] ?? null))->toBe('🔥');
    $post(['reaction' => ['mid' => 'm_OUT1', 'action' => 'unreact']])->assertOk();
    expect(($this->in)(fn () => $out->fresh()->payload['reaction'] ?? null))->toBeNull();
});

it('Imagina Whats: lee la ubicación y la tarjeta de contacto si llegan con la forma de su API de envío', function () {
    $account = ($this->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
    $send = function (array $payload) use ($account) {
        $body = json_encode(['event' => 'wa.message.received', 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'payload' => $payload + [
            'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000', 'status' => 'received', 'created_at' => now()->toIso8601String(),
        ]]);

        return $this->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw'),
        ], $body);
    };
    $send(['id' => 9201, 'type' => 'location', 'body' => null, 'location' => ['latitude' => 4.711, 'longitude' => -74.0721, 'name' => 'Bodega']])->assertOk();
    $send(['id' => 9202, 'type' => 'contact', 'body' => null, 'contact' => ['name' => 'Soporte', 'phones' => ['+573009998877']]])->assertOk();
    // Un texto común con un `contact` que no es una tarjeta (p. ej. quién escribe) sigue siendo texto.
    $send(['id' => 9203, 'type' => 'text', 'body' => 'Gracias', 'contact' => ['name' => 'Ana', 'phones' => ['+573001234567']]])->assertOk();

    $messages = collect(sharedDetail($this, sharedChat($this, $account->id)));
    expect($messages->pluck('type')->all())->toBe(['location', 'contacts', 'text'])
        ->and($messages[0]['location'])->toBe(['lat' => 4.711, 'lng' => -74.0721, 'name' => 'Bodega'])
        ->and($messages[1]['contacts'])->toBe([['name' => 'Soporte', 'phones' => ['+573009998877']]])
        ->and($messages[2]['contacts'])->toBeNull()->and($messages[2]['text'])->toBe('Gracias');
});

it('el agente y el clasificador leen qué compartió el cliente, sin el teléfono del contacto', function () {
    sharedMetaInbound($this, ['id' => 'wamid.LOC2', 'type' => 'location', 'location' => ['latitude' => 5.07, 'longitude' => -75.52, 'name' => 'Mi casa', 'address' => 'Calle 10 #5-20']])->assertOk();
    sharedMetaInbound($this, ['id' => 'wamid.VC2', 'type' => 'contacts', 'contacts' => [['name' => ['formatted_name' => 'Carlos Pérez'], 'phones' => [['phone' => '+57 310 555 1234']]]]])->assertOk();
    $c = sharedChat($this);
    $lines = ($this->in)(fn () => ClassificationContext::for($c, $this->contact)->lines);
    expect(array_column($lines, 'text'))->toBe(['[Compartió una ubicación: Mi casa, Calle 10 #5-20]', '[Compartió un contacto: Carlos Pérez]']);

    expect(SharedContent::describe(['type' => 'location', 'location' => ['lat' => 1.0, 'lng' => 2.0]]))->toBe('[Compartió una ubicación]')
        ->and(SharedContent::describe(['type' => 'text', 'text' => '  Hola  ']))->toBe('Hola')
        ->and(SharedContent::describe(['type' => 'sticker']))->toBe('');
});

it('normaliza lo compartido: coordenadas fuera de rango, contactos sin datos y topes', function () {
    expect(SharedContent::location(['latitude' => 95, 'longitude' => 10]))->toBeNull()
        ->and(SharedContent::location(['latitude' => 'abc', 'longitude' => 10]))->toBeNull()
        ->and(SharedContent::location('5,-75'))->toBeNull()
        ->and(SharedContent::location(['lat' => '5.1', 'long' => '-75.2', 'name' => '  ']))->toBe(['lat' => 5.1, 'lng' => -75.2]);

    $many = array_fill(0, 8, ['name' => 'X', 'phones' => array_map(fn ($i) => "+5731000000{$i}", range(0, 7))]);
    $contacts = SharedContent::contacts($many);
    expect($contacts)->toHaveCount(SharedContent::MAX_CONTACTS)->and($contacts[0]['phones'])->toHaveCount(SharedContent::MAX_PHONES)
        ->and(SharedContent::contacts([['phones' => [['phone' => '+57 300 111 2233']]]]))->toBe([['name' => '+57 300 111 2233', 'phones' => ['+57 300 111 2233']]])
        ->and(SharedContent::contacts([['name' => [], 'phones' => ['abc']]]))->toBeNull()
        ->and(SharedContent::contacts([['name' => 'Ana', 'email' => 'no-es-correo']]))->toBe([['name' => 'Ana', 'phones' => []]]);
});

it('un archivo de más de 16 MB ni se descarga: WhatsApp dice el tamaño antes', function () {
    sharedMetaInbound($this, ['id' => 'wamid.BIG1', 'type' => 'video', 'video' => ['id' => 'MEDIA-BIG', 'mime_type' => 'video/mp4']])->assertOk();
    $row = ($this->in)(fn () => MessageAttachment::query()->sole());
    expect($row->getAttribute('disk_path'))->toBeNull()
        ->and(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'MEDIA-BIG'))->count())->toBe(1)
        ->and(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'lookaside.test'))->count())->toBe(0);

    // Volver a intentarlo tampoco baja nada.
    ($this->in)(fn () => (new StoreInboundMedia($this->ws->id, $row->id))->handle());
    expect(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'lookaside.test'))->count())->toBe(0);
});
