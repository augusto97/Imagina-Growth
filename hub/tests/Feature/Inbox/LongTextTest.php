<?php

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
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
use App\Domain\Messaging\Sending\DefaultMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Un texto largo llega completo (0.84.0). WhatsApp deja 1.024 letras en el pie de una foto o un PDF (se cortaba ahí sin decirlo),
 * Instagram 999 bytes por mensaje y Messenger 2.000 letras (no salía nada). Lo que no cabe sale en varios mensajes seguidos, cada
 * uno con su estado, y si se corta a la mitad, reintentar manda solo lo que falta.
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
    app()->instance(MessageDispatcher::class, new class(app(DefaultMessageDispatcher::class)) implements MessageDispatcher
    {
        public function __construct(private readonly MessageDispatcher $real) {}

        public function dispatch(OutboundMessage $message): DispatchResult
        {
            return str_ends_with((string) $message->idempotencyKey, ':2') ? throw new RuntimeException('corte') : $this->real->dispatch($message);
        }
    });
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
