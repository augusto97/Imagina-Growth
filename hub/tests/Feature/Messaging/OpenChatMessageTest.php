<?php

use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\OpenChatMessage;
use App\Domain\Templates\Contracts\TemplateRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Campaigns\CampaignFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Con el chat abierto, como mensaje del chat» (0.94.0, docs/diseno/reglas-y-ritmo.md §7): el WhatsApp de una automatización que tiene la
 * opción sale con el mismo texto y los mismos botones como un mensaje del chat si el cliente escribió en las últimas 24 horas. Se mira al salir
 * de la fila; si el chat se cerró o algo no cabe, sale la plantilla. El consentimiento, el horario, la frecuencia y los enlaces no cambian.
 */
uses(MessagingFixtures::class, CampaignFixtures::class);

const OPEN_BODY = ['type' => 'BODY', 'text' => 'Hola {{1}}, dejaste productos en tu carrito. Termina cuando quieras.'];
const OPEN_LINK = ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Terminar mi compra', 'url' => 'https://tienda.co/carrito/{{1}}', 'example' => ['https://tienda.co/carrito/abc']]]];
const OPEN_REPLIES = ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí, confirmo'], ['type' => 'QUICK_REPLY', 'text' => 'No por ahora']]];

beforeEach(function () {
    $this->setUpMessaging();
    app()->forgetInstance(TemplateRenderer::class); // el de verdad
    WaRateCard::seed();
    Cache::flush();
    // Martes 17 de noviembre de 2026, 10:00 en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->meta = null;
    Http::fake(['graph.test/*' => fn () => $this->meta !== null ? array_shift($this->meta) : Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]])]);
    Queue::fake([SendMessageJob::class]);
});

/** Una plantilla aprobada en ese número con esos componentes; `$data` es de dónde sale cada dato. */
function openTemplate(object $test, array $components, array $data = ['body' => ['1' => '{{ contacto.nombre }}'], 'buttons' => ['0' => 'c_8f2a9d']], string $category = 'MARKETING'): string
{
    $wa = strtoupper((string) Str::ulid());
    DB::table('wa_templates')->insert(['id' => $wa, 'workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'name' => 'aviso_'.strtolower(Str::random(6)), 'language' => 'es_CO',
        'category' => $category, 'status' => 'APPROVED', 'components' => json_encode($components), 'created_at' => now(), 'updated_at' => now()]);
    $id = strtoupper((string) Str::ulid());
    DB::table('templates')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'name' => 'Aviso', 'category' => 'marketing', 'status' => 'ready',
        'wa_template_id' => $wa, 'variables' => json_encode($data), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** El cliente escribió hace esas horas: el chat queda abierto 24 h desde ahí (y una promoción espera 12, `ChatGuard`). */
function openWrote(object $test, float $hoursAgo): Conversation
{
    $at = now()->subMinutes((int) round($hoursAgo * 60));

    return $test->inWs(fn () => Conversation::query()->updateOrCreate(['workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'contact_id' => $test->contact->id],
        ['status' => 'open', 'last_inbound_at' => $at, 'last_message_at' => $at, 'window_expires_at' => $at->copy()->addHours(24)]), $test->ws->fresh());
}

function openSend(object $test, string $template, bool $chat = true, MessageKind $kind = MessageKind::Marketing, bool $isTest = false): Message
{
    $result = $test->inWs(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $test->ws->id, $test->contact->id, Channel::WhatsApp, $kind, 'flow', sourceId: 'fl_01', templateId: $template, flowId: strtoupper((string) Str::ulid()),
        to: $isTest ? '+573009998877' : null, isTest: $isTest, chatWhenOpen: $chat,
    )), $test->ws->fresh());
    expect($result->status.($result->reason !== null ? ': '.$result->reason.$result->detail : ''))->toBe(DispatchResult::QUEUED);

    return openMessage($test, (string) $result->messageId);
}

function openMessage(object $test, string $id): Message
{
    return $test->inWs(fn () => Message::query()->findOrFail($id), $test->ws->fresh());
}

/** La fila lo atiende ahora. */
function openGo(object $test, Message $message): Message
{
    $test->inWs(fn () => app()->call([new SendMessageJob($test->ws->id, $message->id), 'handle']), $test->ws->fresh());

    return openMessage($test, $message->id);
}

/** @return list<array{path: string, body: array<string, mixed>}> lo que llegó a Meta */
function openSentToMeta(): array
{
    return Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'graph.test'))->map(fn (array $pair): array => ['path' => basename((string) parse_url($pair[0]->url(), PHP_URL_PATH)), 'body' => $pair[0]->data()])->values()->all();
}

it('con el chat abierto sale el mismo texto como mensaje del chat, con su botón y su enlace medido, y cuesta lo de un mensaje del chat', function () {
    openWrote($this, 14);
    $message = openGo($this, openSend($this, openTemplate($this, [['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Tu carrito te espera'], OPEN_BODY, ['type' => 'FOOTER', 'text' => 'Responde BAJA para no recibir más'], OPEN_LINK])));

    [$sent] = openSentToMeta();
    expect($sent['path'])->toBe('messages')
        ->and($sent['body']['type'])->toBe('interactive')
        ->and($sent['body']['interactive']['type'])->toBe('cta_url')
        ->and($sent['body']['interactive']['header'])->toBe(['type' => 'text', 'text' => 'Tu carrito te espera'])
        ->and($sent['body']['interactive']['body']['text'])->toBe('Hola Ana, dejaste productos en tu carrito. Termina cuando quieras.')
        ->and($sent['body']['interactive']['footer']['text'])->toBe('Responde BAJA para no recibir más')
        ->and($sent['body']['interactive']['action']['name'])->toBe('cta_url')
        ->and($sent['body']['interactive']['action']['parameters']['display_text'])->toBe('Terminar mi compra')
        ->and($sent['body']['interactive']['action']['parameters']['url'])->toMatch('#^https://go\.test/c/[A-Za-z0-9]{8}$#');
    $link = DB::table('tracked_links')->where('message_id', $message->id)->sole();
    expect($link->url)->toBe('https://tienda.co/carrito/c_8f2a9d');

    // Sigue siendo una promoción (consentimiento, frecuencia, resultados de la automatización), con la tarifa del chat: gratis hasta 1.000.
    expect($message->status)->toBe('sent')
        ->and($message->kind)->toBe(MessageKind::Marketing)
        ->and($message->as_chat)->toBeTrue()
        ->and($message->billedAs())->toBe(MessageKind::Service)
        ->and((float) $message->cost_estimated)->toBe(0.0);
    // En el chat queda lo que recibió la persona, no el nombre de una plantilla.
    expect($message->payload['wa'])->toBeNull()
        ->and($message->payload['text'])->toBe("Tu carrito te espera\n\nHola Ana, dejaste productos en tu carrito. Termina cuando quieras.\n\nResponde BAJA para no recibir más\n\nTerminar mi compra: ".$sent['body']['interactive']['action']['parameters']['url']);
});

it('sin la opción, con el chat cerrado o a punto de cerrarse sale la plantilla de siempre', function () {
    $template = openTemplate($this, [OPEN_BODY, OPEN_LINK]);
    openWrote($this, 14);
    $off = openGo($this, openSend($this, $template, chat: false));
    DB::table('messages')->update(['kind' => 'utility']); // para que el tope de una al día no estorbe
    openWrote($this, 30);
    $closed = openGo($this, openSend($this, $template, kind: MessageKind::Utility));
    // Le quedan 4 minutos: Meta podría recibirlo ya cerrado.
    openWrote($this, 24 - 4 / 60);
    $closing = openGo($this, openSend($this, $template, kind: MessageKind::Utility));

    expect(array_column(array_column(openSentToMeta(), 'body'), 'type'))->toBe(['template', 'template', 'template'])
        ->and([$off->as_chat, $closed->as_chat, $closing->as_chat])->toBe([false, false, false])
        ->and((float) $off->cost_estimated)->toBe(0.0125)
        ->and($off->payload['wa']['name'])->toStartWith('aviso_')
        ->and(OpenChatMessage::MARGIN_MINUTES)->toBeGreaterThan(4);
});

it('se decide al salir de la fila: si el chat se cerró mientras esperaba sale la plantilla, y si se abrió, el mensaje del chat', function () {
    $template = openTemplate($this, [OPEN_BODY, OPEN_LINK]);
    openWrote($this, 20);
    $late = openSend($this, $template);
    $this->travel(5)->hours();
    expect(openGo($this, $late)->as_chat)->toBeFalse();

    $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00:00', 'America/Bogota'));
    $opened = openSend($this, $template);
    openWrote($this, 0);
    $this->travel(20)->minutes();
    expect(openGo($this, $opened)->as_chat)->toBeTrue()
        ->and(array_column(array_column(openSentToMeta(), 'body'), 'type'))->toBe(['template', 'interactive']);
});

it('el consentimiento, el domingo y una promoción al día valen igual', function () {
    $template = openTemplate($this, [OPEN_BODY]);
    openWrote($this, 14);
    openGo($this, openSend($this, $template));
    $again = fn () => $this->inWs(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Marketing, 'flow', sourceId: 'fl_01', templateId: $template, chatWhenOpen: true)), $this->ws->fresh());
    expect($again()->reason)->toBe('frequency_day');

    $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'America/Bogota')); // domingo
    openWrote($this, 14);
    expect($again()->reason)->toBe('sunday');

    $this->travelTo(CarbonImmutable::parse('2026-11-24 10:00:00', 'America/Bogota'));
    openWrote($this, 14);
    DB::table('contact_consents')->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->update(['status' => 'revoked']);
    expect($again()->reason)->toBe('no_consent');
});

it('los botones de respuesta salen de verdad y su toque vuelve con el mismo dato que el de la plantilla', function () {
    openWrote($this, 14);
    $message = openGo($this, openSend($this, openTemplate($this, [OPEN_BODY, OPEN_REPLIES], ['body' => ['1' => '{{ contacto.nombre }}'], 'buttons' => ['0' => 'cod_confirm']])));
    [$sent] = openSentToMeta();
    expect($sent['body']['interactive'])->toBe([
        'type' => 'button',
        'body' => ['text' => 'Hola Ana, dejaste productos en tu carrito. Termina cuando quieras.'],
        'action' => ['buttons' => [
            ['type' => 'reply', 'reply' => ['id' => 'cod_confirm', 'title' => 'Sí, confirmo']],
            ['type' => 'reply', 'reply' => ['id' => 'no_por_ahora', 'title' => 'No por ahora']],
        ]],
    ])->and($message->payload['text'])->toEndWith("• Sí, confirmo\n• No por ahora");
});

it('sin botones sale como texto, con el título en negrita; con foto, la foto con su texto', function () {
    openWrote($this, 14);
    $plain = openTemplate($this, [['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Novedades'], ['type' => 'BODY', 'text' => 'Mira lo nuevo en https://tienda.co/nuevo']], []);
    $text = openGo($this, openSend($this, $plain));
    DB::table('messages')->update(['kind' => 'utility']);
    $photo = openTemplate($this, [['type' => 'HEADER', 'format' => 'IMAGE'], OPEN_BODY], ['header_media' => 'https://tienda.co/foto.jpg', 'body' => ['1' => '{{ contacto.nombre }}']]);
    $image = openGo($this, openSend($this, $photo, kind: MessageKind::Utility));
    $both = openTemplate($this, [['type' => 'HEADER', 'format' => 'IMAGE'], OPEN_BODY, OPEN_LINK], ['header_media' => 'https://tienda.co/foto.jpg', 'body' => ['1' => '{{ contacto.nombre }}'], 'buttons' => ['0' => 'abc']]);
    openGo($this, openSend($this, $both, kind: MessageKind::Utility));

    $bodies = array_column(openSentToMeta(), 'body');
    expect(array_column($bodies, 'type'))->toBe(['text', 'image', 'interactive'])
        ->and($bodies[0]['text']['body'])->toMatch('#^\*Novedades\*\n\nMira lo nuevo en https://go\.test/c/[A-Za-z0-9]{8}$#')
        ->and($text->payload['text'])->toBe($bodies[0]['text']['body'])
        ->and($bodies[1]['image'])->toBe(['link' => 'https://tienda.co/foto.jpg', 'caption' => 'Hola Ana, dejaste productos en tu carrito. Termina cuando quieras.'])
        ->and($image->payload['media'])->toBe(['type' => 'image', 'url' => 'https://tienda.co/foto.jpg'])
        ->and($bodies[2]['interactive']['header'])->toBe(['type' => 'image', 'image' => ['link' => 'https://tienda.co/foto.jpg']]);
});

it('lo que no cabe en un mensaje del chat sale como plantilla', function (array $buttons) {
    openWrote($this, 14);
    $data = ['body' => ['1' => '{{ contacto.nombre }}'], 'buttons' => array_fill_keys(array_map('strval', array_keys($buttons)), 'abc')];
    $message = openGo($this, openSend($this, openTemplate($this, [OPEN_BODY, ['type' => 'BUTTONS', 'buttons' => $buttons]], $data)));
    expect($message->as_chat)->toBeFalse()->and($message->status)->toBe('sent')
        ->and(openSentToMeta()[0]['body']['type'])->toBe('template')
        ->and((float) $message->cost_estimated)->toBe(0.0125)
        ->and(DB::table('tracked_links')->count())->toBe(0);
})->with([
    'cuatro respuestas' => [array_map(fn (int $n): array => ['type' => 'QUICK_REPLY', 'text' => 'Opción '.$n], [1, 2, 3, 4])],
    'un botón largo' => [[['type' => 'QUICK_REPLY', 'text' => 'Quiero hablar con alguien']]],
    'llamar' => [[['type' => 'PHONE_NUMBER', 'text' => 'Llamar', 'phone_number' => '+576011234567']]],
    'copiar el código' => [[['type' => 'COPY_CODE', 'example' => 'ANA10']]],
    'un enlace y una respuesta' => [[['type' => 'URL', 'text' => 'Ver', 'url' => 'https://tienda.co'], ['type' => 'QUICK_REPLY', 'text' => 'No por ahora']]],
    'dos enlaces' => [[['type' => 'URL', 'text' => 'Ver', 'url' => 'https://tienda.co'], ['type' => 'URL', 'text' => 'Otra', 'url' => 'https://tienda.co/otra']]],
]);

it('después de los 1.000 mensajes gratis del número se cuenta la tarifa del chat en el país de la persona, con la de 2027', function () {
    openWrote($this, 14);
    Cache::put('ws:'.$this->ws->id.':wa_service:'.$this->wa->id.':202611', WaRateCard::FREE_SERVICE_PER_NUMBER, 86400);
    $template = openTemplate($this, [OPEN_BODY]);
    expect((float) openGo($this, openSend($this, $template))->cost_estimated)->toBe(0.0008);

    $this->travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', 'America/Bogota'));
    Cache::put('ws:'.$this->ws->id.':wa_service:'.$this->wa->id.':202701', WaRateCard::FREE_SERVICE_PER_NUMBER, 7 * 86400);
    openWrote($this, 14);
    expect((float) openGo($this, openSend($this, $template))->cost_estimated)->toBe(0.002);

    $this->travelTo(CarbonImmutable::parse('2027-01-14 10:00:00', 'America/Bogota'));
    $this->contact->forceFill(['country' => 'MX'])->save();
    openWrote($this, 14);
    expect((float) openGo($this, openSend($this, $template, kind: MessageKind::Utility))->cost_estimated)->toBe(0.0085);
});

it('si Meta falla por un momento y el chat se cierra antes del siguiente intento, sale la plantilla: una sola vez', function () {
    openWrote($this, 23.5);
    $this->meta = [Http::response(['error' => ['code' => 1, 'message' => 'Temporal']], 500), Http::response(['messages' => [['id' => 'wamid.DOS']]])];
    $message = openGo($this, openSend($this, openTemplate($this, [OPEN_BODY, OPEN_LINK])));
    expect($message->status)->toBe('queued')->and($message->as_chat)->toBeTrue();

    $this->travel(40)->minutes();
    $message = openGo($this, $message);
    expect($message->status)->toBe('sent')->and($message->as_chat)->toBeFalse()
        ->and((float) $message->cost_estimated)->toBe(0.0125)
        ->and($message->payload['wa']['name'])->toStartWith('aviso_')
        ->and($message->payload['text'])->toBeNull()
        ->and($message->payload)->not->toHaveKeys(['as_template', 'interactive', 'media'])
        ->and(array_column(array_column(openSentToMeta(), 'body'), 'type'))->toBe(['interactive', 'template']);
});

it('si Meta no lo recibe como mensaje del chat vuelve a salir como plantilla, sin repetirse ni volver a intentarlo como chat', function () {
    openWrote($this, 14);
    $this->meta = [Http::response(['error' => ['code' => 131009, 'message' => 'Parameter value is not valid']], 400), Http::response(['messages' => [['id' => 'wamid.DOS']]])];
    $message = openGo($this, openSend($this, openTemplate($this, [OPEN_BODY, OPEN_LINK])));
    expect($message->status)->toBe('queued')->and($message->as_chat)->toBeFalse()->and($message->payload['chat_when_open'])->toBeFalse();
    $message = openGo($this, $message);
    expect($message->status)->toBe('sent')
        ->and(array_column(array_column(openSentToMeta(), 'body'), 'type'))->toBe(['interactive', 'template']);

    // La plantilla que también falla se cierra con su motivo.
    DB::table('messages')->update(['kind' => 'utility']);
    $this->meta = [Http::response(['error' => ['code' => 131026, 'message' => 'Undeliverable']], 400), Http::response(['error' => ['code' => 131026, 'message' => 'Undeliverable']], 400)];
    $lost = openGo($this, openGo($this, openSend($this, openTemplate($this, [OPEN_BODY]), kind: MessageKind::Utility)));
    expect($lost->status)->toBe('failed')->and($lost->error_code)->toBe('131026');
});

it('si Meta avisa después que el chat ya se había cerrado, sale la plantilla; un aviso repetido no la manda otra vez', function () {
    openWrote($this, 14);
    $this->meta = [Http::response(['messages' => [['id' => 'wamid.CHAT']]]), Http::response(['messages' => [['id' => 'wamid.PLANTILLA']]])];
    $message = openGo($this, openSend($this, openTemplate($this, [OPEN_BODY, OPEN_LINK])));
    expect($message->provider_message_id)->toBe('wamid.CHAT');
    $failed = function () {
        $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
            'statuses' => [['id' => 'wamid.CHAT', 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567', 'errors' => [['code' => 131047, 'title' => 'Re-engagement message']]]]]]]]]]);

        return $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body);
    };
    Queue::assertPushed(SendMessageJob::class, 1);
    $failed()->assertOk();
    Queue::assertPushed(SendMessageJob::class, 2);
    $message = openGo($this, openMessage($this, $message->id));
    expect($message->status)->toBe('sent')->and($message->provider_message_id)->toBe('wamid.PLANTILLA')->and($message->as_chat)->toBeFalse();
    $failed()->assertOk();
    Queue::assertPushed(SendMessageJob::class, 2);
    expect(openMessage($this, $message->id)->status)->toBe('sent')
        ->and(array_column(array_column(openSentToMeta(), 'body'), 'type'))->toBe(['interactive', 'template']);
});

it('una prueba sale como plantilla y en la ventana gratis de un anuncio no cuesta', function () {
    openWrote($this, 14);
    $template = openTemplate($this, [OPEN_BODY]);
    expect(openGo($this, openSend($this, $template, isTest: true))->as_chat)->toBeFalse();
    openWrote($this, 14)->forceFill(['ad_entry_at' => now()->subHours(14), 'ad_free_until' => now()->addDays(3)])->save();
    $free = openGo($this, openSend($this, $template));
    expect($free->as_chat)->toBeTrue()->and((float) $free->cost_estimated)->toBe(0.0)->and($free->payload['free_entry'])->toBeTrue();
});

it('en el perfil se ve lo que recibió la persona, y no el nombre de una plantilla', function () {
    openWrote($this, 14);
    openGo($this, openSend($this, openTemplate($this, [OPEN_BODY, OPEN_REPLIES])));
    $row = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/contacts/{$this->contact->publicId()}/messages")->assertOk()->json('data.0');
    expect($row['preview'])->toStartWith('Hola Ana, dejaste productos')->and($row['kind'])->toBe('marketing')->and((float) $row['cost_estimated'])->toBe(0.0);
});

it('Consumo lo cuenta entre los mensajes del chat, con lo que cuesta', function () {
    Cache::put('ws:'.$this->ws->id.':wa_service:'.$this->wa->id.':202611', WaRateCard::FREE_SERVICE_PER_NUMBER, 7 * 86400);
    $template = openTemplate($this, [OPEN_BODY]);
    openWrote($this, 14);
    openGo($this, openSend($this, $template));
    $this->travel(1)->days();
    openGo($this, openSend($this, $template)); // el chat ya se cerró: plantilla
    DB::table('messages')->update(['status' => 'delivered', 'delivered_at' => now()]);
    $kinds = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/consumption")->assertOk()->json('whatsapp.by_kind'))->keyBy('kind');
    expect($kinds->map(fn (array $k): array => [$k['messages'], $k['cost_usd']])->all())->toBe(['marketing' => [1, 0.0125], 'service' => [1, 0.0008]]);
});
