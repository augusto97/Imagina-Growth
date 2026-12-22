<?php

use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Jobs\UnderstandInboundMedia;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Lo que se escribe desde la app del celular en un número con la app y la API a la vez (0.79.0): la cita encuentra el mensaje
 * aunque WhatsApp lo nombre con otro ID, y las fotos enviadas desde el celular se ven en el chat.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    $this->png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $this->media = fn () => Http::response(['url' => 'https://lookaside.test/foto', 'mime_type' => 'image/png', 'file_size' => strlen($this->png), 'id' => '555']);
    Http::fake([
        'graph.test/*/messages' => Http::response(['messages' => [['id' => 'wamid.OUT1']]]),
        'graph.test/*' => fn () => ($this->media)(),
        'lookaside.test/*' => fn () => Http::response($this->png, 200, ['Content-Type' => 'image/png']),
    ]);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

/** El ID de un mensaje como lo arma WhatsApp: quién, una marca y el número interno. */
function pmId(string $core, string $who = '573001234567', string $mark = "\x12"): string
{
    return 'wamid.'.base64_encode("\x1c\x18".chr(strlen($who)).$who."\x15\x02\x00".$mark."\x18".chr(strlen($core)).$core."\x00");
}

function pmWebhook($test, string $field, array $value)
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [[
        'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111']] + $value, 'field' => $field,
    ]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
}

function pmFromPhone($test, string $id, array $content): void
{
    pmWebhook($test, 'smb_message_echoes', ['message_echoes' => [['from' => '573000000000', 'to' => '573001234567', 'to_user_id' => 'CO.ANA', 'id' => $id,
        'timestamp' => (string) now()->getTimestamp()] + $content]]);
}

function pmCustomer($test, string $id, array $content): void
{
    pmWebhook($test, 'messages', ['contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp()] + $content]]);
}

function pmMessage($test, string $id): Message
{
    return ($test->in)(fn () => Message::query()->where('provider_message_id', $id)->sole());
}

function pmRow($test, string $id): array
{
    $m = pmMessage($test, $id);
    $chat = ($test->in)(fn () => Conversation::query()->findOrFail($m->conversation_id));

    return collect($test->actingAs($test->owner)->getJson("{$test->api}/conversations/{$chat->publicId()}")->assertOk()->json('messages'))->firstWhere('id', $m->publicId());
}

const PM_PHOTO = ['type' => 'image', 'image' => ['id' => '555', 'mime_type' => 'image/png', 'sha256' => 'x', 'caption' => 'Así quedó']];

it('encuentra el mensaje citado aunque WhatsApp lo nombre con otro teléfono, el BSUID u otra marca', function (string $citado) {
    pmFromPhone($this, pmId('3AADF8441347E8571C10'), ['type' => 'text', 'text' => ['body' => 'Te esperamos mañana a las 9']]);
    pmFromPhone($this, pmId('3AADF8441347E8571C11'), ['type' => 'text', 'text' => ['body' => 'Otro mensaje']]);
    pmCustomer($this, 'wamid.R1', ['type' => 'text', 'text' => ['body' => 'Listo'], 'context' => ['from' => '573000000000', 'id' => $citado]]);

    expect(pmRow($this, 'wamid.R1')['quoted'])->toBe(['id' => pmMessage($this, pmId('3AADF8441347E8571C10'))->publicId(), 'direction' => 'out', 'type' => 'text',
        'text' => 'Te esperamos mañana a las 9', 'image' => null]);
    // También cuenta como respuesta a ese mensaje.
    expect(pmMessage($this, pmId('3AADF8441347E8571C10'))->replied_at)->not->toBeNull()
        ->and(pmMessage($this, pmId('3AADF8441347E8571C11'))->replied_at)->toBeNull();
})->with([
    'el mismo ID' => fn () => pmId('3AADF8441347E8571C10'),
    'otra marca' => fn () => pmId('3AADF8441347E8571C10', mark: "\x11"),
    'con el BSUID' => fn () => pmId('3AADF8441347E8571C10', 'CO.13491208655302741918'),
    'el teléfono del negocio' => fn () => pmId('3AADF8441347E8571C10', '573000000000', "\x11"),
]);

it('la reacción y el borrado también encuentran el mensaje con otro ID', function () {
    pmCustomer($this, 'wamid.R0', ['type' => 'text', 'text' => ['body' => 'Hola']]);
    pmFromPhone($this, pmId('3AADF8441347E8571C10'), PM_PHOTO);
    pmCustomer($this, 'wamid.R1', ['type' => 'reaction', 'reaction' => ['message_id' => pmId('3AADF8441347E8571C10', mark: "\x11"), 'emoji' => '👍']]);
    expect(pmRow($this, pmId('3AADF8441347E8571C10'))['reaction'])->toBe('👍');

    pmCustomer($this, 'wamid.R2', ['type' => 'text', 'text' => ['body' => 'Qué bonito'], 'context' => ['from' => '573000000000', 'id' => pmId('3AADF8441347E8571C10', mark: "\x11")]]);
    pmFromPhone($this, 'wamid.borra', ['type' => 'revoke', 'revoke' => ['original_message_id' => pmId('3AADF8441347E8571C10', mark: "\x11")]]);
    $row = pmRow($this, pmId('3AADF8441347E8571C10'));
    expect($row['type'])->toBe('revoked')->and($row['attachments'])->toBe([])
        ->and(pmRow($this, 'wamid.R2')['quoted'])->toMatchArray(['type' => 'revoked', 'text' => null, 'image' => null]);
});

it('la foto enviada desde el celular se baja y se ve, también como miniatura al citarla, y la IA no la mira', function () {
    Queue::fake([UnderstandInboundMedia::class]);
    pmFromPhone($this, 'wamid.F1', PM_PHOTO);
    $row = pmRow($this, 'wamid.F1');
    expect($row['attachments'][0])->toMatchArray(['kind' => 'image', 'mime' => 'image/png', 'ready' => true, 'problem' => null])
        ->and($row['author']['kind'])->toBe('phone')
        ->and($row['vision'])->toBeNull();
    Queue::assertNotPushed(UnderstandInboundMedia::class);

    pmCustomer($this, 'wamid.R1', ['type' => 'text', 'text' => ['body' => '¡Me encanta!'], 'context' => ['from' => '573000000000', 'id' => 'wamid.F1']]);
    expect(pmRow($this, 'wamid.R1')['quoted'])->toMatchArray(['type' => 'image', 'text' => 'Así quedó', 'image' => $row['attachments'][0]['id']]);
});

it('la foto del historial que llega después también se baja', function () {
    $at = (string) now()->subDays(3)->getTimestamp();
    pmWebhook($this, 'history', ['history' => [['metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 100], 'threads' => [
        ['id' => '573001234567', 'context' => ['wa_id' => '573001234567', 'user_id' => 'CO.ANA'], 'messages' => [['from' => '573000000000', 'id' => 'wamid.H1', 'timestamp' => $at, 'type' => 'media_placeholder']]]]]]]);
    pmWebhook($this, 'history', ['messages' => [['from' => '573000000000', 'id' => 'wamid.H1', 'timestamp' => $at] + PM_PHOTO]]);
    expect(pmRow($this, 'wamid.H1')['attachments'][0]['ready'])->toBeTrue();
});

it('dice que WhatsApp ya no tiene el archivo y una falla pasajera se intenta otra vez', function () {
    $this->media = fn () => Http::response(['error' => ['code' => 100, 'message' => 'Unsupported get request. Object with ID 555 does not exist']], 400);
    pmFromPhone($this, 'wamid.F1', PM_PHOTO);
    expect(pmRow($this, 'wamid.F1')['attachments'][0])->toMatchArray(['ready' => false])
        ->and(pmRow($this, 'wamid.F1')['attachments'][0]['problem']['code'])->toBe('expired');

    $this->media = fn () => Http::response(['error' => ['code' => 2]], 500);
    $row = ($this->in)(fn () => MessageAttachment::query()->sole());
    $job = (new StoreInboundMedia($this->ws->id, $row->id))->withFakeQueueInteractions();
    ($this->in)(fn () => $job->handle());
    $job->assertReleased(15);
});

it('«Volver a intentar» también baja lo que se envió desde el celular', function () {
    $this->media = fn () => Http::response(['error' => ['code' => 190]], 401);
    pmFromPhone($this, 'wamid.F1', PM_PHOTO);
    $attachment = pmRow($this, 'wamid.F1')['attachments'][0];
    expect($attachment['problem'])->toMatchArray(['code' => 'http', 'status' => 401]);

    $this->media = fn () => Http::response(['url' => 'https://lookaside.test/foto', 'file_size' => 90]);
    $retry = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/attachments/{$attachment['id']}/understand");
    $retry()->assertStatus(202)->assertJsonPath('key', 'download');
    expect(pmRow($this, 'wamid.F1')['attachments'][0])->toMatchArray(['ready' => true, 'problem' => null]);
    $retry()->assertStatus(422); // ya está: no se manda a la IA
});

it('cada hora pide los archivos que nunca se bajaron, una sola vez y sin los muy viejos', function () {
    Queue::fake([StoreInboundMedia::class]);
    pmFromPhone($this, 'wamid.F1', PM_PHOTO);
    pmFromPhone($this, 'wamid.F2', PM_PHOTO);
    pmFromPhone($this, 'wamid.F3', PM_PHOTO);
    ($this->in)(fn () => InboxMedia::recordProblem(pmMessage($this, 'wamid.F2'), ['code' => 'expired']));
    ($this->in)(fn () => MessageAttachment::query()->where('message_id', pmMessage($this, 'wamid.F3')->id)->update(['created_at' => now()->subDays(20)]));
    Queue::assertPushed(StoreInboundMedia::class, 3);

    $this->artisan('igr:inbox:recover-media')->assertSuccessful();
    Queue::assertPushed(StoreInboundMedia::class, 3); // recién llegados: pueden estar bajando

    $this->travel(30)->minutes();
    $this->artisan('igr:inbox:recover-media')->assertSuccessful();
    Queue::assertPushed(StoreInboundMedia::class, 4);
    $id = ($this->in)(fn () => MessageAttachment::query()->where('message_id', pmMessage($this, 'wamid.F1')->id)->sole()->id);
    expect(Queue::pushed(StoreInboundMedia::class)->last()->attachmentId)->toBe($id);
});

it('una cita con el mismo número interno en otra cuenta no se mezcla', function () {
    pmFromPhone($this, pmId('3AADF8441347E8571C10'), ['type' => 'text', 'text' => ['body' => 'De esta cuenta']]);
    ($this->in)(function (): void {
        $other = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Otro número', 'status' => 'active', 'identity' => '+573009990000']);
        Message::query()->where('provider_message_id', pmId('3AADF8441347E8571C10'))->update(['channel_account_id' => $other->id]);
    });
    pmCustomer($this, 'wamid.R1', ['type' => 'text', 'text' => ['body' => 'Listo'], 'context' => ['from' => '573000000000', 'id' => pmId('3AADF8441347E8571C10', mark: "\x11")]]);
    expect(pmRow($this, 'wamid.R1')['quoted'])->toMatchArray(['id' => null, 'direction' => 'out']);
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'lookaside'));
});

/* Imagina Whats: el aviso trae el ID del mensaje citado aunque nunca haya pasado por la bandeja, y su API dice qué decía. */

function pmImaginaWhats($test, array $payload): void
{
    $test->iw ??= ($test->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active', 'external_id' => '7',
        'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
    $body = (string) json_encode(['event' => 'wa.message.received', 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'payload' => $payload + [
        'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000', 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => now()->toIso8601String()]]);
    $test->call('POST', '/webhooks/imagina-whats/'.$test->iw->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw')], $body)->assertOk();
}

it('le pregunta a Imagina Whats qué decía una campaña citada que no pasó por la bandeja', function () {
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr.webhooks.allow_private_urls' => true]);
    Http::fake(['whats.test/api/v1/messages/880' => Http::response(['data' => ['id' => 880, 'channel' => 'wa', 'direction' => 'out', 'from' => '+573105550000', 'to' => '+573001234567',
        'type' => 'text', 'body' => 'Este mes, 20 % en tu plan', 'attachments' => [], 'campaign_id' => 4]])]);
    pmImaginaWhats($this, ['id' => 9301, 'body' => 'Me interesa', 'reply_to' => 880]);
    expect(pmRow($this, '9301')['quoted'])->toBe(['id' => null, 'direction' => 'out', 'type' => 'text', 'text' => 'Este mes, 20 % en tu plan', 'image' => null])
        ->and((string) DB::table('messages')->where('provider_message_id', '9301')->value('payload'))->not->toContain('20 %');
    pmRow($this, '9301');
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages/880')))->toHaveCount(1); // una vez, no en cada vista
});

it('no muestra un mensaje de otra persona, y sin respuesta de Imagina Whats la pide al abrir el chat', function () {
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr.webhooks.allow_private_urls' => true]);
    $reply = fn () => Http::response(['data' => ['id' => 880, 'direction' => 'out', 'to' => '+573119998877', 'type' => 'text', 'body' => 'Para otra persona']]);
    Http::fake(['whats.test/*' => function () use (&$reply) {
        return $reply();
    }]);
    pmImaginaWhats($this, ['id' => 9301, 'body' => 'Me interesa', 'reply_to' => 880]);
    expect(pmRow($this, '9301')['quoted'])->toBe(['id' => null, 'direction' => null, 'type' => null, 'text' => null, 'image' => null]);

    $reply = fn () => Http::response(['error' => ['code' => 'missing_ability', 'details' => ['ability' => 'wa.read']]], 403);
    pmImaginaWhats($this, ['id' => 9302, 'body' => '¿Y este?', 'reply_to' => 881]);
    expect(pmRow($this, '9302')['quoted']['text'])->toBeNull();
    $reply = fn () => Http::response(['data' => ['id' => 881, 'direction' => 'in', 'from' => '+573001234567', 'type' => 'image', 'body' => null, 'attachments' => [['url' => 'https://whats.test/f.jpg', 'mime' => 'image/jpeg']]]]);
    $this->travel(31)->minutes();
    pmRow($this, '9302');
    expect(pmRow($this, '9302')['quoted'])->toMatchArray(['id' => null, 'direction' => 'in', 'type' => 'image', 'text' => null]);
});
