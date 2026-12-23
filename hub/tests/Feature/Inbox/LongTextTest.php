<?php

use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Models\ScheduledInboxMessage;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\TrackedLink;
use App\Domain\Messaging\Sending\DefaultMessageDispatcher;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Un texto largo llega completo (0.84.0). WhatsApp deja 1.024 letras en el pie de una foto o un PDF (se cortaba ahí sin decirlo),
 * Instagram 999 bytes por mensaje y Messenger 2.000 letras (no salía nada). Lo que no cabe sale en varios mensajes seguidos, cada
 * uno con su estado, y si se corta a la mitad, reintentar manda solo lo que falta. Lo que escribe una persona sale en 5 mensajes
 * como mucho (0.85.0): dónde se corta y cuántos son están en `tests/Unit/Messaging/LongTextTest.php`.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    URL::forceScheme('https');
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    [$this->messenger, $this->instagram] = ($this->in)(fn () => array_map(fn (array $a) => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'status' => 'active', 'is_default' => true, 'display_name' => 'Centro Vida', 'identity' => 'Centro Vida',
        'config' => ['page_id' => '5551', 'ig_user_id' => '1784', 'page_access_token' => 'token'], ...$a]), [
            ['channel' => 'messenger', 'provider' => 'meta_messenger', 'external_id' => '5551'],
            ['channel' => 'instagram', 'provider' => 'meta_instagram', 'external_id' => '1784'],
        ]));
    // Lo que recibió Meta, en orden: el texto, el pie o el tipo de archivo. `$this->rejects`: cuáles rechaza (por su texto).
    $this->sent = [];
    $this->rejects = fn (string $text): bool => false;
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $b = json_decode($r->body(), true) ?? [];
        $text = $b['text']['body'] ?? $b['message']['text'] ?? null;
        $file = isset($b['message']['attachment']) ? $b['message']['attachment']['type'] : (in_array($b['type'] ?? '', ['image', 'document', 'audio'], true) ? $b['type'] : null);
        if ($r->method() !== 'POST' || ($text === null && $file === null)) {
            return Http::response(['success' => true]);
        }
        if ($text !== null && ($this->rejects)($text)) {
            return Http::response(['error' => ['message' => '(#131026) Message undeliverable', 'code' => 131026]], 400);
        }
        $this->sent[] = $file !== null ? [$file, $b[$file]['caption'] ?? null] : $text;
        $id = 'mid.OUT'.count($this->sent);

        return Http::response(['messages' => [['id' => $id]], 'recipient_id' => '9002', 'message_id' => $id]);
    }]);
    $this->whatsApp = function (string $text) {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();

        return ($this->in)(fn () => Conversation::query()->where('channel_account_id', $this->wa->id)->sole());
    };
    $this->social = function (ChannelAccount $account, string $text) {
        $body = json_encode(['object' => $account->channel->value === 'instagram' ? 'instagram' : 'page', 'entry' => [['id' => $account->external_id, 'time' => now()->getTimestampMs(), 'messaging' => [
            ['sender' => ['id' => '9002'], 'recipient' => ['id' => $account->external_id], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_IN'.Str::random(8), 'text' => $text]],
        ]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();

        return ($this->in)(fn () => Conversation::query()->where('channel_account_id', $account->id)->sole());
    };
    $this->write = fn (Conversation $c, array $body, ?string $clientId = null) => $this->actingAs($this->owner)
        ->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'text', 'client_id' => $clientId ?? (string) Str::uuid(), ...$body]);
    $this->pdf = fn (Conversation $c): string => $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments",
        ['file' => UploadedFile::fake()->createWithContent('Lista de precios.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n")])->assertCreated()->json('id');
    $this->outs = fn (Conversation $c) => ($this->in)(fn () => Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->orderBy('id')->get());
    $this->shown = fn (Conversation $c) => collect($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk()->json('messages'))->where('direction', 'out')->values();
    // 1.080 bytes: no cabe en un mensaje de Instagram.
    $this->long = trim(str_repeat('La limpieza facial profunda incluye extracción, alta frecuencia, mascarilla e hidratación según tu piel. ', 10));
    $this->plain = fn (array $parts): string => (string) preg_replace('/\s+/u', ' ', implode(' ', $parts));
    // El segundo mensaje de un envío recibe lo que diga `$answer` (null: sale); los demás salen como siempre.
    $this->secondStops = fn (Closure $answer) => app()->instance(MessageDispatcher::class, new class(app(DefaultMessageDispatcher::class), $answer) implements MessageDispatcher
    {
        public function __construct(private readonly MessageDispatcher $real, private readonly Closure $answer) {}

        public function dispatch(OutboundMessage $message): DispatchResult
        {
            return (str_ends_with((string) $message->idempotencyKey, ':2') ? ($this->answer)() : null) ?? $this->real->dispatch($message);
        }
    });
});

it('un PDF con más texto del que cabe en el pie: el archivo solo y el texto completo después', function () {
    $c = ($this->whatsApp)('Información por favor');
    $text = str_repeat('El tratamiento incluye valoración y limpieza. ', 40).'IMPORTANTE: el valor final es de 850.000 pesos.';
    ($this->write)($c, ['type' => 'media', 'upload_id' => ($this->pdf)($c), 'text' => $text])->assertCreated();

    expect($this->sent)->toBe([['document', null], $text]);
    $shown = ($this->shown)($c);
    expect($shown)->toHaveCount(2)->and($shown[0]['attachments'])->toHaveCount(1)->and($shown[0]['text'])->toBeEmpty()
        ->and($shown[1]['text'])->toBe($text)->and($shown->pluck('author.kind')->all())->toBe(['user', 'user'])->and($shown->pluck('status')->all())->toBe(['sent', 'sent']);

    // Con un texto que sí cabe va como pie, en el mismo mensaje.
    $this->sent = [];
    ($this->write)($c, ['type' => 'media', 'upload_id' => ($this->pdf)($c), 'text' => 'Te comparto la lista'])->assertCreated();
    expect($this->sent)->toBe([['document', 'Te comparto la lista']]);
});

it('Instagram: un texto de más de 999 bytes sale en dos mensajes, en orden y completo', function () {
    $c = ($this->social)($this->instagram, '¿Qué incluye?');
    ($this->write)($c, ['text' => $this->long])->assertCreated();

    expect($this->sent)->toHaveCount(2)->and(max(array_map('strlen', $this->sent)))->toBeLessThanOrEqual(999)
        ->and(($this->plain)($this->sent))->toBe($this->long);
    $chat = $c->fresh();
    expect(($this->shown)($c)->pluck('text')->all())->toBe($this->sent)->and($chat->awaiting_since)->toBeNull();
});

it('Messenger e Instagram no juntan archivo y texto: cada uno queda con su estado', function () {
    $c = ($this->social)($this->messenger, '¿Tienen catálogo?');
    $this->rejects = fn (string $text): bool => str_contains($text, 'lista');
    ($this->write)($c, ['type' => 'media', 'upload_id' => ($this->pdf)($c), 'text' => 'Te comparto la lista'])->assertCreated();

    // Antes decía «enviado» con el texto que nunca salió.
    $shown = ($this->shown)($c);
    expect($shown->pluck('status')->all())->toBe(['sent', 'failed'])->and($shown[1]['problem']['retry'])->toBeTrue()
        ->and($c->fresh()->awaiting_since)->not->toBeNull();
    // Volver a enviar manda solo lo que faltó, sin repetir el archivo.
    $this->rejects = fn (string $text): bool => false;
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages/{$shown[1]['id']}/retry")->assertCreated();
    expect($this->sent)->toBe([['file', null], 'Te comparto la lista'])->and($c->fresh()->awaiting_since)->toBeNull();
});

it('si se corta después de la primera parte, reintentar el mismo envío manda solo lo que falta', function () {
    $c = ($this->social)($this->instagram, '¿Qué incluye?');
    $id = (string) Str::uuid();
    // El servidor se cae al pedir la segunda.
    ($this->secondStops)(fn () => throw new RuntimeException('corte'));
    ($this->write)($c, ['text' => $this->long], $id)->assertServerError();
    expect($this->sent)->toHaveCount(1);

    app()->forgetInstance(MessageDispatcher::class);
    ($this->write)($c, ['text' => $this->long], $id)->assertOk();
    expect(($this->plain)($this->sent))->toBe($this->long)->and($this->sent)->toHaveCount(2);
    // Y otra vez no manda nada.
    ($this->write)($c, ['text' => $this->long], $id)->assertOk();
    expect($this->sent)->toHaveCount(2)->and(($this->outs)($c))->toHaveCount(2);
});

it('la IA también: por Instagram su respuesta larga sale completa, como de la IA', function () {
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'personality' => ['length' => 'detailed'],
        'profile' => ['about' => 'Centro de estética.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    FakeAiGateway::install()->reply($this->long);
    $c = ($this->social)($this->instagram, '¿Qué incluye la limpieza facial?');
    $in = ($this->in)(fn () => Message::query()->where('direction', 'in')->sole());
    if (($this->in)(fn () => AgentTurn::query()->count()) === 0) {
        ($this->in)(fn () => (new RunConversationAgent($this->ws->id, $c->id, $in->id))->handle(app(ConversationAgent::class)));
    }

    expect($this->sent)->toHaveCount(2)->and(($this->plain)($this->sent))->toBe($this->long)
        ->and(($this->in)(fn () => AgentTurn::query()->sole()->status))->toBe('replied')
        ->and(($this->shown)($c)->pluck('author.kind')->all())->toBe(['ai', 'ai'])
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->where('actor', 'ai')->count()))->toBe(2);

    // Lo que la IA manda sin pasar por el modelo (la espera del revisor, una confirmación).
    $this->sent = [];
    ($this->in)(fn () => app(AiServiceMessage::class)->send($c->fresh(), $this->long, 'agent:prueba'));
    expect($this->sent)->toHaveCount(2)->and(($this->plain)($this->sent))->toBe($this->long);
});

it('la pantalla sabe cuánto deja cada canal', function () {
    $limits = fn (Conversation $c) => array_intersect_key($this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}")->json('account'), array_flip(['max_text', 'text_bytes', 'max_caption']));
    expect($limits(($this->whatsApp)('Hola')))->toBe(['max_text' => 4096, 'text_bytes' => false, 'max_caption' => 1024])
        ->and($limits(($this->social)($this->instagram, 'Hola')))->toBe(['max_text' => 999, 'text_bytes' => true, 'max_caption' => 0])
        ->and($limits(($this->social)($this->messenger, 'Hola')))->toBe(['max_text' => 2000, 'text_bytes' => false, 'max_caption' => 0]);
});

it('en WhatsApp un texto de más de 4.096 letras sale en varios, y el chat dice de qué envío es cada uno (0.85.0)', function () {
    $c = ($this->whatsApp)('¿Me cuentas todo?');
    $text = trim(str_repeat("El tratamiento incluye valoración, limpieza y control.\n", 110)); // 6.049 letras
    $id = (string) Str::uuid();
    Event::fake([InboxUpdated::class]);
    ($this->write)($c, ['text' => $text], $id)->assertCreated();

    expect($this->sent)->toHaveCount(2)->and(max(array_map('mb_strlen', $this->sent)))->toBeLessThanOrEqual(4096)->and(implode("\n", $this->sent))->toBe($text)
        ->and(($this->shown)($c)->pluck('client_id')->all())->toBe([$id, $id.':2']);
    // El aviso del primero sale antes de que exista el segundo: al final va otro, y el chat y la lista vuelven a pedirse.
    expect(Event::dispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->reason === 'outbound'))->toHaveCount(2);
});

it('de más de cinco mensajes no sale ninguno y dice cuántas letras sobran; la API y la IA siguen con su tope (0.85.0)', function () {
    $c = ($this->whatsApp)('¿Me cuentas todo?');
    ($this->write)($c, ['text' => str_repeat('a', 4096 * 5 + 1200)])->assertUnprocessable()
        ->assertJsonPath('message', 'Es muy largo: sobran 1.200 letras. Salen 5 mensajes seguidos como mucho.');
    // Con un archivo que no lleva el texto, son el archivo y cuatro más.
    $m = ($this->social)($this->messenger, '¿Tienen catálogo?');
    $file = ($this->pdf)($m);
    ($this->write)($m, ['type' => 'media', 'upload_id' => $file, 'text' => str_repeat('a', 2000 * 4 + 1)])->assertUnprocessable()
        ->assertJsonPath('message', 'Es muy largo: sobra 1 letra. Salen 5 mensajes seguidos como mucho.');
    expect($this->sent)->toBe([])->and(($this->outs)($c))->toHaveCount(0)->and(($this->outs)($m))->toHaveCount(0);
    // El archivo sigue ahí para enviarlo con el texto recortado.
    ($this->write)($m, ['type' => 'media', 'upload_id' => $file, 'text' => str_repeat('a', 2000 * 4)])->assertCreated();
    expect($this->sent)->toHaveCount(5);

    $this->sent = [];
    $i = ($this->social)($this->instagram, '¿Me cuentas todo?');
    ($this->in)(fn () => app(SendInboxMessage::class)->handle($i, ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => str_repeat('ñ', 3000)], SendInboxMessage::API));
    expect($this->sent)->toHaveCount(7);
});

it('si uno no puede salir, dice qué texto faltó: lo que ya llegó no se vuelve a enviar (0.85.0)', function () {
    $c = ($this->social)($this->instagram, '¿Qué incluye?');
    // La cuenta queda en pausa después del primero.
    ($this->secondStops)(fn () => DispatchResult::denied('channel_unavailable'));
    $text = $this->long."\n\n".$this->long; // tres mensajes
    $result = ($this->write)($c, ['text' => $text])->assertUnprocessable()->json();
    expect($this->sent)->toHaveCount(1)->and($result['message_id'])->not->toBeNull()->and($result['message'])->toContain('en pausa')
        ->and($text)->toBe($this->sent[0].' '.$result['rest']);

    // Un archivo que salió y su texto no.
    $this->sent = [];
    $m = ($this->social)($this->messenger, '¿Tienen catálogo?');
    ($this->write)($m, ['type' => 'media', 'upload_id' => ($this->pdf)($m), 'text' => 'Te comparto la lista'])->assertUnprocessable()->assertJsonPath('rest', 'Te comparto la lista');
    expect($this->sent)->toBe([['file', null]]);
    // El que no sale desde el primero no trae `rest`: falta todo.
    ($this->in)(fn () => $this->messenger->forceFill(['status' => 'paused'])->save());
    expect(($this->write)($m, ['text' => 'Hola'])->assertUnprocessable()->json())->not->toHaveKey('rest');
});

it('«Enviar más tarde» y «Editar» admiten lo mismo que el editor, y sale en varios a su hora (0.85.0)', function () {
    $c = ($this->social)($this->instagram, '¿Qué incluye?');
    $later = fn (array $body) => $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/scheduled", ['type' => 'text', 'at' => '2026-11-18T15:00', ...$body]);
    $refused = 'Es muy largo: sobran 5 letras. Salen 5 mensajes seguidos como mucho.';
    $later(['text' => str_repeat('ñ', 499 * 5 + 5)])->assertUnprocessable()->assertJsonPath('reason', 'invalid')->assertJsonPath('message', $refused);
    $photo = $this->actingAs($this->owner)->post("{$this->api}/conversations/{$c->publicId()}/attachments", ['file' => UploadedFile::fake()->image('sala.jpg', 20, 20)])->assertCreated()->json('id');
    $later(['type' => 'media', 'upload_id' => $photo, 'text' => str_repeat('ñ', 499 * 4 + 5)])->assertUnprocessable()->assertJsonPath('message', $refused);

    $id = $later(['text' => 'Te cuento a las 3'])->assertCreated()->json('data.id');
    $edit = fn (string $text) => $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$c->publicId()}/scheduled/{$id}", ['text' => $text]);
    $edit(str_repeat('ñ', 499 * 5 + 5))->assertUnprocessable()->assertJsonPath('message', $refused);
    $edit($this->long)->assertOk();

    $this->travelTo(CarbonImmutable::parse('2026-11-18 15:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect($this->sent)->toHaveCount(2)->and(($this->plain)($this->sent))->toBe($this->long);
});

it('cinco mensajes llenos de emojis también se pueden programar (0.85.0)', function () {
    $w = ($this->whatsApp)('Hola');
    $text = str_repeat('😀 ', 2048 * 5 - 1).'😀';
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$w->publicId()}/scheduled", ['type' => 'text', 'text' => $text, 'at' => '2026-11-18T15:00'])->assertCreated();
    expect(($this->in)(fn () => ScheduledInboxMessage::query()->sole()->payload['text']))->toBe($text);
});

it('un mensaje programado que salió a medias lo dice, y el archivo que ya salió no se borra (0.85.0)', function () {
    $c = ($this->social)($this->messenger, '¿Tienen catálogo?');
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/scheduled", ['type' => 'media', 'upload_id' => ($this->pdf)($c), 'text' => 'Te comparto la lista', 'at' => '2026-11-18T15:00'])->assertCreated();
    ($this->secondStops)(fn () => DispatchResult::denied('channel_unavailable'));
    $this->travelTo(CarbonImmutable::parse('2026-11-18 15:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();

    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'conversation.scheduled_failed')->sole());
    expect($this->sent)->toBe([['file', null]])->and($notice->title)->toStartWith('Salió solo una parte de tu mensaje programado para')
        ->and($notice->body)->toContain('Faltó: «Te comparto la lista»');
    $path = ($this->in)(fn () => MessageAttachment::query()->sole()->getAttribute('disk_path'));
    Storage::disk(InboxMedia::DISK)->assertExists($path);
});

it('si queda para después a medias, lo programado es lo que falta: editarlo o cancelarlo no toca lo que ya llegó (0.85.0)', function (string $then, array $sent) {
    $c = ($this->social)($this->messenger, '¿Tienen catálogo?');
    $at = "{$this->api}/conversations/{$c->publicId()}/scheduled";
    $this->actingAs($this->owner)->postJson($at, ['type' => 'media', 'upload_id' => ($this->pdf)($c), 'text' => 'Te comparto la lista', 'at' => '2026-11-18T15:00'])->assertCreated();
    // El número llega a su tope después del archivo y sigue a las 4.
    $until = CarbonImmutable::parse('2026-11-18 16:00:00', 'America/Bogota')->utc();
    ($this->secondStops)(fn () => now()->lt($until) ? DispatchResult::deferred($until, 'provider_limit') : null);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 15:00:30', 'America/Bogota'));
    $this->artisan('igr:inbox:later')->assertSuccessful();

    $left = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}/later")->assertOk()->json('data.scheduled');
    expect($this->sent)->toBe([['file', null]])->and($left)->toHaveCount(1)
        ->and($left[0])->toMatchArray(['text' => 'Te comparto la lista', 'file' => null, 'type' => 'text', 'local' => '2026-11-18T16:00']);
    match ($then) {
        'espera' => null,
        'edita' => $this->actingAs($this->owner)->patchJson("{$at}/{$left[0]['id']}", ['text' => 'Te comparto la lista de este mes'])->assertOk(),
        'cancela' => $this->actingAs($this->owner)->deleteJson("{$at}/{$left[0]['id']}")->assertOk(),
    };
    $this->travelTo($until->addSeconds(30));
    $this->artisan('igr:inbox:later')->assertSuccessful();

    expect($this->sent)->toBe([['file', null], ...$sent]);
    // El archivo ya es del mensaje que salió.
    Storage::disk(InboxMedia::DISK)->assertExists(($this->in)(fn () => MessageAttachment::query()->sole()->getAttribute('disk_path')));
})->with([
    'sale lo que falta' => ['espera', ['Te comparto la lista']],
    'sale lo editado' => ['edita', ['Te comparto la lista de este mes']],
    'no sale nada más' => ['cancela', []],
]);

it('un enlace corto rastreado no pasa el mensaje del tope: sale con el enlace original (0.85.0)', function () {
    $c = ($this->social)($this->instagram, '¿Me pasas el enlace?');
    $link = 'https://a.co/x';
    $tight = str_repeat('a', 999 - strlen($link) - 1).' '.$link; // 999 bytes justos: con el enlace rastreado serían más
    ($this->write)($c, ['text' => $tight])->assertCreated();
    expect($this->sent)->toBe([$tight])->and(($this->in)(fn () => TrackedLink::query()->count()))->toBe(0);

    // Con espacio de sobra, se rastrea como siempre.
    $this->sent = [];
    ($this->write)($c, ['text' => 'Míralo aquí: '.$link])->assertCreated();
    expect($this->sent[0])->toContain('/c/')->not->toContain($link)->and(($this->in)(fn () => TrackedLink::query()->count()))->toBe(1);

    // El pie de una foto en WhatsApp, igual: antes salía cortado.
    $this->sent = [];
    $w = ($this->whatsApp)('Hola');
    $caption = str_repeat('a', 1024 - strlen($link) - 1).' '.$link;
    ($this->write)($w, ['type' => 'media', 'upload_id' => ($this->pdf)($w), 'text' => $caption])->assertCreated();
    expect($this->sent)->toBe([['document', $caption]]);
});
