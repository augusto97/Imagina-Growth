<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.69.9: Messenger e Instagram según lo que documenta Meta. Lo que llega en `standby` (otra app controla el chat) entra
 * sin que nadie responda solo; el aviso de traspaso sin mensaje no es un mensaje; un `referral` suelto se atribuye al
 * próximo mensaje y un enlace m.me abre la ventana; todos los adjuntos quedan; a quien llegó sin nombre se le vuelve a
 * pedir el perfil; los límites de Meta se reintentan; Instagram mide el texto en bytes; y conectar Instagram no deja un
 * aviso falso por los campos de Messenger.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    [$this->messenger, $this->instagram] = ($this->in)(fn () => [
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => 'Pinturas La 14',
            'status' => 'active', 'is_default' => true, 'external_id' => '5551', 'identity' => 'Pinturas La 14',
            'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token-de-la-pagina']]),
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@pinturasla14',
            'status' => 'active', 'is_default' => true, 'external_id' => '1784', 'identity' => '@pinturasla14',
            'config' => ['page_id' => '5551', 'ig_user_id' => '1784', 'page_access_token' => 'EAAP-token-de-la-pagina']]),
    ]);
    $this->graph = [];
    $this->sendError = null;
    $this->profileFails = false;
    Http::fake(['graph.test/*' => fn (HttpRequest $r) => ($this->graphHandler)($r)]);
    $this->graphHandler = function (HttpRequest $r) {
        $this->graph[] = ['method' => $r->method(), 'url' => $r->url(), 'body' => $r->method() === 'POST' ? json_decode($r->body(), true) : null];
        $path = (string) parse_url($r->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/messages') && $this->sendError !== null => Http::response(['error' => $this->sendError], 400),
            str_ends_with($path, '/messages') => Http::response(['recipient_id' => '1', 'message_id' => 'm_OUT'.count($this->graph)]),
            str_ends_with($path, '/9001') && $this->profileFails => Http::response(['error' => ['message' => 'User consent is required to access the user profile', 'code' => 230]], 400),
            str_ends_with($path, '/9001') => Http::response(['first_name' => 'Luisa', 'last_name' => 'Gómez', 'id' => '9001']),
            str_ends_with($path, '/7001') => Http::response(['name' => 'Camila Ríos', 'username' => 'cami.rios', 'id' => '7001']),
            default => Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100]], 400),
        };
    };
});

function smrPost($test, array $payload)
{
    $body = json_encode($payload);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

/** Un evento de Messenger (`page`) o Instagram (`instagram`) en `entry[].messaging[]` o, con `$field = standby`, en `entry[].standby[]`. */
function smrEvent(string $sender, array $event, string $owner = '5551', string $object = 'page', string $field = 'messaging'): array
{
    return ['object' => $object, 'entry' => [['id' => $owner, 'time' => now()->getTimestampMs(), $field => [
        ['sender' => ['id' => $sender], 'recipient' => ['id' => $owner], 'timestamp' => now()->getTimestampMs()] + $event,
    ]]]];
}

function smrText(string $sender, string $text, string $mid, string $owner = '5551', string $object = 'page'): array
{
    return smrEvent($sender, ['message' => ['mid' => $mid, 'text' => $text]], $owner, $object);
}

function smrDriver(string $provider): MetaSocialDriver
{
    $driver = app(DriverRegistry::class)->for($provider);
    assert($driver instanceof MetaSocialDriver);

    return $driver;
}

function smrSocialInbound($test): array
{
    $rows = $test->chRows($test->ws, "SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'social.inbound' ORDER BY occurred_at, p");

    return array_map(fn (array $e) => json_decode($e['p'], true), $rows);
}

it('standby: lo que llega mientras otra app controla el chat entra a la bandeja marcado sin IA y sin despertar flujos', function () {
    Event::fake([InboundMessageReceived::class]);
    smrPost($this, smrEvent('9001', ['message' => ['mid' => 'm_SB1', 'text' => '¿Siguen ahí?']], field: 'standby'))->assertOk();

    $message = ($this->in)(fn () => Message::query()->where('provider_message_id', 'm_SB1')->sole());
    expect($message->payload)->toMatchArray(['type' => 'text', 'text' => '¿Siguen ahí?', 'standby' => true, 'no_ai' => true])
        ->and($message->conversation_id)->not->toBeNull()->and($message->channel_account_id)->toBe($this->messenger->id);
    // El equipo lo ve en la bandeja, pero las automatizaciones (`social.inbound`) no se enteran.
    Event::assertDispatched(InboundMessageReceived::class, fn (InboundMessageReceived $e) => $e->messageId === $message->id);
    expect(smrSocialInbound($this))->toBe([]);

    // Cuando Imagina Growth tiene el control, el mismo cliente entra como siempre.
    smrPost($this, smrText('9001', 'Hola otra vez', 'm_N1'))->assertOk();
    $normal = ($this->in)(fn () => Message::query()->where('provider_message_id', 'm_N1')->sole());
    expect($normal->payload)->not->toHaveKey('standby')->not->toHaveKey('no_ai')
        ->and(smrSocialInbound($this))->toHaveCount(1);
});

it('standby: no sale la bienvenida automática (Meta no dejaría enviarla); cuando Imagina Growth tiene el control, sí', function () {
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['auto_reply' => [
        'welcome' => ['enabled' => true, 'text' => null], 'away' => ['enabled' => true, 'text' => null], 'reply_minutes' => 30]]);
    $this->ws->forceFill(['settings' => $settings])->save();
    $autoReplies = fn () => ($this->in)(fn () => Message::query()->where('direction', 'out')->where('idempotency_key', 'like', AutoReply::KEY_PREFIX.'%')->count());

    smrPost($this, smrEvent('9001', ['message' => ['mid' => 'm_SB1', 'text' => 'Hola, ¿siguen abiertos?']], field: 'standby'))->assertOk();
    expect(($this->in)(fn () => Message::query()->where('provider_message_id', 'm_SB1')->exists()))->toBeTrue()
        ->and($autoReplies())->toBe(0)
        ->and(collect($this->graph)->filter(fn (array $c) => $c['method'] === 'POST' && str_ends_with((string) parse_url($c['url'], PHP_URL_PATH), '/messages'))->count())->toBe(0);

    smrPost($this, smrText('7001', 'Hola, ¿siguen abiertos?', 'ig_1', '1784', 'instagram'))->assertOk();
    expect($autoReplies())->toBe(1);
});

it('el aviso de traspaso de Meta sin mensaje (admin_text) y el traspaso mismo no son mensajes del cliente', function () {
    smrPost($this, smrEvent('9001', ['message' => ['admin_text' => 'La conversación pasó a la bandeja de la página.', 'handoff_reason' => 'thread_control_passed']]))->assertOk();
    smrPost($this, smrEvent('9001', ['message' => ['mid' => '', 'text' => '']]))->assertOk();
    smrPost($this, smrEvent('9001', ['pass_thread_control' => ['previous_owner_app_id' => '263902037430900', 'new_owner_app_id' => '1234', 'metadata' => '']]))->assertOk();

    expect(($this->in)(fn () => [Message::query()->count(), Conversation::query()->count(), Contact::query()->count()]))->toBe([0, 0, 1]);
});

it('un referral suelto se atribuye al próximo mensaje y un enlace m.me reabre la ventana de 24 h', function () {
    // Instagram: vuelve desde un anuncio a un chat que ya existía; el anuncio cuenta con lo que escribe después.
    smrPost($this, smrEvent('7001', ['referral' => ['source' => 'ADS', 'type' => 'OPEN_THREAD', 'ad_id' => '120200000009']], '1784', 'instagram'))->assertOk();
    expect(($this->in)(fn () => Message::query()->count()))->toBe(0);
    smrPost($this, smrText('7001', 'Quiero el galón azul', 'ig_AD1', '1784', 'instagram'))->assertOk();
    smrPost($this, smrText('7001', '¿Tienen envío?', 'ig_AD2', '1784', 'instagram'))->assertOk();

    [$first, $second] = ($this->in)(fn () => [Message::query()->where('provider_message_id', 'ig_AD1')->sole(), Message::query()->where('provider_message_id', 'ig_AD2')->sole()]);
    expect($first->payload)->toMatchArray(['referral_source' => 'ads', 'referral_id' => '120200000009'])
        ->and($second->payload)->not->toHaveKey('referral_source') // una sola vez
        ->and(DB::table('ad_chat_arrivals')->where('workspace_id', $this->ws->id)->where('ad_id', '120200000009')->where('message_id', $first->id)->count())->toBe(1)
        ->and(collect(smrSocialInbound($this))->firstWhere('referral_source_type', 'ads'))->toMatchArray(['referral_source_id' => '120200000009', 'channel' => 'instagram']);

    // Messenger: pasadas 24 h, un enlace m.me con `ref` abre otra vez la ventana, aunque todavía no escriba.
    smrPost($this, smrText('9001', 'Hola', 'm_IN1'))->assertOk();
    $this->travel(30)->hours();
    smrPost($this, smrEvent('9001', ['referral' => ['source' => 'SHORTLINK', 'type' => 'OPEN_THREAD', 'ref' => 'promo-diciembre']]))->assertOk();
    $chat = ($this->in)(fn () => Conversation::query()->where('channel_account_id', $this->messenger->id)->sole());
    expect($chat->window_expires_at?->equalTo(now()->addDay()))->toBeTrue()
        ->and(($this->in)(fn () => Message::query()->where('channel_account_id', $this->messenger->id)->count()))->toBe(1);
    smrPost($this, smrText('9001', 'Vengo por la promo', 'm_IN2'))->assertOk();
    expect(($this->in)(fn () => Message::query()->where('provider_message_id', 'm_IN2')->sole())->payload)
        ->toMatchArray(['referral_source' => 'shortlink', 'referral_id' => 'promo-diciembre']);
});

it('guarda todos los adjuntos de un mensaje, cada uno como un mensaje, con el texto en el primero', function () {
    smrPost($this, smrEvent('9001', ['message' => ['mid' => 'm_ATT', 'text' => 'Mira estos colores', 'attachments' => [
        ['type' => 'image', 'payload' => ['url' => 'https://cdn.test/1.jpg']],
        ['type' => 'image', 'payload' => ['url' => 'https://cdn.test/2.jpg']],
        ['type' => 'file', 'payload' => ['url' => 'https://cdn.test/cotizacion.pdf']],
    ]]]))->assertOk();

    $rows = ($this->in)(fn () => Message::query()->where('direction', 'in')->orderBy('provider_message_id')->get());
    expect($rows->pluck('provider_message_id')->all())->toBe(['m_ATT', 'm_ATT#2', 'm_ATT#3'])
        ->and($rows->map(fn (Message $m) => $m->payload['type'])->all())->toBe(['image', 'image', 'document'])
        ->and($rows->map(fn (Message $m) => $m->payload['media']['url'])->all())->toBe(['https://cdn.test/1.jpg', 'https://cdn.test/2.jpg', 'https://cdn.test/cotizacion.pdf'])
        ->and($rows[0]->payload['text'])->toBe('Mira estos colores')->and($rows[1]->payload)->not->toHaveKey('text')
        ->and($rows->pluck('conversation_id')->unique()->count())->toBe(1);
});

/** Lo que baja el hub de la CDN de Meta en las pruebas de adjuntos (0.71.1): fotos, videos y una página. */
function smrFakeCdn(): void
{
    Storage::fake(InboxMedia::DISK);
    config(['igr.webhooks.allow_private_urls' => true]);
    Http::fake([
        'cdn.test/*.jpg' => Http::response('JPEG-DE-META', 200, ['Content-Type' => 'image/jpeg']),
        'cdn.test/*.mp4' => Http::response('MP4-DE-META', 200, ['Content-Type' => 'video/mp4']),
        'cdn.test/*' => Http::response('<html><body>Publicación</body></html>', 200, ['Content-Type' => 'text/html']),
    ]);
}

it('Instagram: las publicaciones y reels que comparte el cliente (ig_post, ig_reel) se ven dentro del chat (0.71.1)', function () {
    smrFakeCdn();
    smrPost($this, smrEvent('7001', ['message' => ['mid' => 'm_IGP', 'attachments' => [
        ['type' => 'ig_post', 'payload' => ['url' => 'https://cdn.test/post.jpg', 'title' => 'Nueva colección', 'ig_post_media_id' => '1790']],
        ['type' => 'ig_reel', 'payload' => ['url' => 'https://cdn.test/reel.mp4', 'title' => 'Así quedó', 'reel_video_id' => '1791']],
    ]]], '1784', 'instagram'))->assertOk();

    $rows = ($this->in)(fn () => Message::query()->where('direction', 'in')->orderBy('provider_message_id')->get());
    $attachments = ($this->in)(fn () => MessageAttachment::query()->whereIn('message_id', $rows->pluck('id'))->get()->keyBy('message_id'));
    // Antes eran `other`: no se guardaba nada y el chat solo decía «Ver adjunto».
    expect($rows->map(fn (Message $m) => $m->payload['type'])->all())->toBe(['share', 'share'])
        ->and($attachments)->toHaveCount(2)
        ->and($attachments[$rows[0]->id]->mime)->toBe('image/jpeg')->and($attachments[$rows[0]->id]->disk_path)->not->toBeNull()
        ->and($attachments[$rows[1]->id]->mime)->toBe('video/mp4')->and($attachments[$rows[1]->id]->disk_path)->not->toBeNull()
        ->and(Storage::disk(InboxMedia::DISK)->get($attachments[$rows[0]->id]->disk_path))->toBe('JPEG-DE-META')
        ->and($rows[0]->payload)->not->toHaveKey('media_problem');
});

it('lo compartido que no es una foto ni un video queda como enlace, sin marcar error (0.71.1)', function () {
    smrFakeCdn();
    smrPost($this, smrEvent('9001', ['message' => ['mid' => 'm_LNK', 'attachments' => [
        ['type' => 'fallback', 'title' => 'Catálogo', 'url' => 'https://cdn.test/catalogo', 'payload' => ['url' => 'https://cdn.test/catalogo']],
    ]]]))->assertOk();

    $message = ($this->in)(fn () => Message::query()->where('provider_message_id', 'm_LNK')->sole());
    expect($message->payload['type'])->toBe('share')
        ->and($message->payload['media']['url'])->toBe('https://cdn.test/catalogo')
        ->and($message->payload)->not->toHaveKey('media_problem')
        ->and(($this->in)(fn () => MessageAttachment::query()->where('message_id', $message->id)->count()))->toBe(0)
        ->and(Storage::disk(InboxMedia::DISK)->allFiles())->toBe([]);
});

it('la respuesta a una historia guarda la historia; el sticker de Messenger y la foto temporal se nombran (0.71.1)', function () {
    smrFakeCdn();
    smrPost($this, smrEvent('7001', ['message' => ['mid' => 'm_STR', 'text' => '¡Me encanta ese color!',
        'reply_to' => ['story' => ['url' => 'https://cdn.test/historia.jpg', 'id' => '1795']]]], '1784', 'instagram'))->assertOk();
    smrPost($this, smrEvent('7001', ['message' => ['mid' => 'm_EPH', 'attachments' => [['type' => 'ephemeral', 'payload' => []]]]], '1784', 'instagram'))->assertOk();
    smrPost($this, smrEvent('9001', ['message' => ['mid' => 'm_STK', 'attachments' => [
        ['type' => 'sticker', 'payload' => ['url' => 'https://cdn.test/pulgar.jpg', 'sticker_id' => 369239263222822]],
    ]]]))->assertOk();

    [$story, $ephemeral, $sticker] = ($this->in)(fn () => array_map(fn (string $mid) => Message::query()->where('provider_message_id', $mid)->sole(), ['m_STR', 'm_EPH', 'm_STK']));
    $kinds = ($this->in)(fn () => MessageAttachment::query()->pluck('kind', 'message_id')->all());
    expect($story->payload)->toMatchArray(['type' => 'story_reply', 'text' => '¡Me encanta ese color!'])
        ->and($story->payload['media']['url'])->toBe('https://cdn.test/historia.jpg')
        ->and($kinds[$story->id] ?? null)->toBe('story_reply')
        ->and($ephemeral->payload['type'])->toBe('ephemeral')->and($kinds)->not->toHaveKey($ephemeral->id)
        ->and($sticker->payload['type'])->toBe('sticker')->and($kinds[$sticker->id] ?? null)->toBe('sticker');
    // Las automatizaciones siguen recibiendo los tipos de siempre: el sticker es una imagen.
    expect(array_column(smrSocialInbound($this), 'type'))->toEqualCanonicalizing(['story_reply', 'other', 'image']);
});

it('a quien quedó sin nombre (por un comentario) se le pide el perfil otra vez cuando escribe, como mucho cada 12 horas', function () {
    // Llegó por la respuesta privada a un comentario: Meta no da el perfil hasta que la persona escribe.
    $this->profileFails = true;
    $contact = ($this->in)(fn () => app(InboundHandler::class)->socialContact($this->ws, $this->messenger, '9001'));
    expect($contact?->refresh()->first_name)->toBeNull();

    $this->profileFails = false;
    smrPost($this, smrText('9001', 'Hola, vi tu mensaje', 'm_IN1'))->assertOk();
    expect($contact->refresh()->first_name)->toBe('Luisa')->and($contact->last_name)->toBe('Gómez');

    // Con nombre ya no se pide; y sin nombre, no más de una vez cada 12 horas.
    $asked = fn () => collect($this->graph)->filter(fn (array $c) => str_ends_with((string) parse_url($c['url'], PHP_URL_PATH), '/9001'))->count();
    $before = $asked();
    smrPost($this, smrText('9001', '¿Precio?', 'm_IN2'))->assertOk();
    expect($asked())->toBe($before);
    $this->profileFails = true;
    $nameless = ($this->in)(fn () => app(InboundHandler::class)->socialContact($this->ws, $this->instagram, '7002'));
    $this->graph = [];
    smrPost($this, smrText('7002', 'Hola', 'ig_1', '1784', 'instagram'))->assertOk();
    smrPost($this, smrText('7002', '¿Siguen?', 'ig_2', '1784', 'instagram'))->assertOk();
    expect(collect($this->graph)->filter(fn (array $c) => str_ends_with((string) parse_url($c['url'], PHP_URL_PATH), '/7002'))->count())->toBe(1)
        ->and($nameless?->refresh()->first_name)->toBeNull();
});

it('reintenta los límites de Meta (80006, 80002, 341 e is_transient) y explica cuando otra app controla el chat', function () {
    $send = fn (string $provider, ChannelAccount $account) => smrDriver($provider)->send($account, new OutgoingMessage('msg_1', '9001', false, text: 'Hola'));

    foreach ([['code' => 80006, 'message' => 'Messenger BUC'], ['code' => 80002, 'message' => 'Instagram BUC'], ['code' => 341, 'message' => 'Application limit reached'],
        ['code' => 100, 'message' => 'Temporal', 'is_transient' => true]] as $error) {
        $this->sendError = $error;
        $result = $send('meta_messenger', $this->messenger);
        expect($result->ok)->toBeFalse()->and($result->retryable)->toBeTrue()->and($result->errorCode)->toBe((string) $error['code']);
    }

    $this->sendError = ['code' => 10, 'error_subcode' => 2018300, 'message' => '(#10) This message is sent outside of allowed window.'];
    $result = $send('meta_instagram', $this->instagram);
    expect($result->ok)->toBeFalse()->and($result->retryable)->toBeFalse()->and($result->errorCode)->toBe(MetaSocialDriver::THREAD_CONTROLLED_SUBCODE)
        ->and($result->error)->toContain('Otra app controla esta conversación')->toContain('Enrutamiento de conversaciones');

    $this->sendError = ['code' => 100, 'message' => 'Invalid parameter'];
    expect($send('meta_messenger', $this->messenger)->retryable)->toBeFalse();
});

it('Instagram mide el texto en bytes: menos de 1.000 en cada mensaje, y la respuesta privada se corta sin partir una letra', function () {
    $ig = smrDriver('meta_instagram');
    $texts = fn (): array => collect($this->graph)->where('method', 'POST')->pluck('body.message.text')->values()->all();
    // 500 «ñ» son 500 caracteres pero 1.000 bytes: lo que no cabe sale en otro mensaje (0.84.0; antes no salía nada).
    expect($ig->send($this->instagram, new OutgoingMessage('msg_1', '7001', false, text: str_repeat('ñ', 500)))->ok)->toBeTrue()
        ->and($texts())->toBe([str_repeat('ñ', 499), 'ñ']);
    $this->graph = [];
    expect($ig->send($this->instagram, new OutgoingMessage('msg_2', '7001', false, text: str_repeat('ñ', 499).'a'))->ok)->toBeTrue()->and($texts())->toHaveCount(1);
    // Messenger sigue contando caracteres.
    expect(smrDriver('meta_messenger')->send($this->messenger, new OutgoingMessage('msg_3', '9001', false, text: str_repeat('ñ', 1500)))->ok)->toBeTrue();

    $this->graph = [];
    $ig->privateReply($this->instagram, '17890001', str_repeat('á', 600));
    $text = (string) $this->graph[0]['body']['message']['text'];
    expect(strlen($text))->toBeLessThanOrEqual(999)->and(mb_check_encoding($text, 'UTF-8'))->toBeTrue()->and($text)->toBe(str_repeat('á', 499));
});

it('conectar Instagram no deja un aviso falso por los campos de Messenger; Messenger sí avisa si le faltan', function () {
    $api = "/api/w/{$this->ws->publicId()}/channels";
    ($this->in)(fn () => ChannelAccount::query()->whereIn('provider', ['meta_messenger', 'meta_instagram'])->update(['status' => 'disconnected', 'is_default' => false]));
    $this->graphHandler = function (HttpRequest $r) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/subscribed_apps')) {
            if ($r->method() === 'GET') {
                return Http::response(['data' => []]);
            }

            // Sin `pages_messaging` Meta no deja suscribir `messages`; `feed` y `leadgen` sí.
            return str_contains($r->body(), 'messages')
                ? Http::response(['error' => ['message' => '(#200) To subscribe to the messages field, one of these permissions is needed: pages_messaging', 'code' => 200]], 400)
                : Http::response(['success' => true]);
        }

        return str_ends_with($path, '/600123')
            ? Http::response(['id' => '600123', 'name' => 'Pinturas La 14', 'instagram_business_account' => ['id' => '179012', 'username' => 'pinturasla14']])
            : Http::response(['error' => ['message' => 'No existe', 'code' => 100]], 400);
    };

    $this->actingAs($this->owner)->postJson("{$api}/instagram", ['page_id' => '600123', 'ig_user_id' => '179012', 'page_access_token' => 'EAAP-bueno-0123456789'])
        ->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.last_error', null);
    $this->actingAs($this->owner)->postJson("{$api}/messenger", ['page_id' => '600123', 'page_access_token' => 'EAAP-bueno-0123456789'])
        ->assertCreated()->assertJsonPath('data.last_error', fn (?string $m) => is_string($m) && str_contains($m, 'pages_messaging'));
});

it('el referral guardado es de la cuenta del aviso: el mismo remitente en Instagram no lo hereda', function () {
    smrPost($this, smrEvent('9001', ['referral' => ['source' => 'ADS', 'type' => 'OPEN_THREAD', 'ad_id' => '120200000011']]))->assertOk();
    // El mismo remitente en Instagram es otra persona: el anuncio de Messenger no se le pega.
    smrPost($this, smrText('9001', 'Hola', 'ig_X', '1784', 'instagram'))->assertOk();
    smrPost($this, smrText('9001', 'Hola', 'm_X'))->assertOk();

    $byMid = ($this->in)(fn () => Message::query()->whereIn('provider_message_id', ['ig_X', 'm_X'])->get()->keyBy('provider_message_id'));
    expect($byMid['ig_X']->payload)->not->toHaveKey('referral_source')
        ->and($byMid['m_X']->payload)->toMatchArray(['referral_source' => 'ads', 'referral_id' => '120200000011'])
        ->and(($this->in)(fn () => ContactIdentity::query()->whereIn('type', ['messenger_psid', 'instagram_igsid'])->distinct()->count('contact_id')))->toBe(2);
});
