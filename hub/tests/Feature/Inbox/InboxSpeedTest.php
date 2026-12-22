<?php

use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Inbox\Queries\ChatSpeed;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Realtime\NoticeCreated;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Bandeja 0.10.3: los avisos en tiempo real salen en el momento, los cambios de estado se ven en vivo, las respuestas
 * del chat van por su propia cola y no cuentan para los topes del número no oficial, el chat dice por qué un mensaje
 * quedó aplazado y la revisión de la instalación mide la velocidad de los chats.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr.webhooks.allow_private_urls' => true]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    Http::fake([
        'whats.test/*' => Http::response(['data' => ['id' => random_int(1000, 9999), 'status' => 'queued']], 202),
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]),
    ]);
    $this->iw = ($this->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
});

/** Un mensaje del cliente por el número de Imagina Whats, hace `$minutes` minutos, con su conversación. */
function speedInbound($test, int $minutes = 5): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $minutes) {
        $c = Conversation::query()->firstOrCreate(['channel_account_id' => $test->iw->id, 'contact_id' => $test->contact->id], ['workspace_id' => $test->ws->id, 'status' => 'open']);
        $m = new Message;
        $m->forceFill(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'conversation_id' => $c->id, 'channel_account_id' => $test->iw->id,
            'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => 'Hola'], 'queued_at' => now()->subMinutes($minutes), 'created_at' => now()->subMinutes($minutes)])->save();

        return $c;
    });
}

function speedSend($test, string $source, ?Conversation $c = null, string $text = 'Listo'): DispatchResult
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $test->ws->id, $test->contact->id, Channel::WhatsApp, MessageKind::Service, $source, sourceId: $c?->id,
        context: ['text' => $text], idempotencyKey: (string) Str::uuid(), channelAccountId: $test->iw->id,
    )));
}

/** Suelta el límite de un envío por segundo de la cuenta (Redis con el reloj real, no el de la prueba). */
function speedUnthrottle($test): void
{
    Redis::connection()->del('ws:'.$test->ws->id.':send:'.$test->iw->id);
}

function speedMessage($test, ?string $id): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Message::query()->findOrFail($id));
}

it('los avisos de la bandeja y de la campana salen en el momento y un fallo de Reverb no tumba el webhook', function () {
    expect(new InboxUpdated($this->ws->id, 'cnv_x', 'inbound'))->toBeInstanceOf(ShouldBroadcastNow::class)->toBeInstanceOf(ShouldRescue::class)
        ->and(new NoticeCreated($this->ws->id, 'u1', 'n1'))->toBeInstanceOf(ShouldBroadcastNow::class)->toBeInstanceOf(ShouldRescue::class)
        ->and(config('broadcasting.connections.reverb.client_options'))->toMatchArray(['connect_timeout' => 1, 'timeout' => 2]);

    // Reverb caído: el mensaje entra igual y el webhook responde bien.
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'k', 'broadcasting.connections.reverb.secret' => 's',
        'broadcasting.connections.reverb.app_id' => '1', 'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => 9, 'scheme' => 'http', 'useTLS' => false]]);
    Queue::fake();
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['id' => 'wamid.RT1', 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Hola']]],
    ]]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)
        ->assertOk();
    expect(($this->in)(fn () => Message::query()->where('provider_message_id', 'wamid.RT1')->exists()))->toBeTrue();
});

it('las respuestas del chat van por la cola messages:live; lo automático, por la del canal', function () {
    Queue::fake();
    $c = speedInbound($this);
    speedSend($this, 'inbox', $c);
    speedSend($this, 'flow');
    Queue::assertPushedOn('messages:live', SendMessageJob::class);
    Queue::assertPushedOn('messages:whatsapp', SendMessageJob::class);
    expect(SendMessageJob::queueFor('whatsapp', 'inbox'))->toBe('messages:live')
        ->and(SendMessageJob::queueFor('email', 'flow'))->toBe('messages:email')
        // Las campañas, en la suya (0.75.0): un aviso automático no espera detrás de miles de correos.
        ->and(SendMessageJob::queueFor('email', 'campaign'))->toBe('messages:campaign')
        // Con su propio supervisor desde la 0.72.0: lo automático nunca la deja esperando (HorizonProfileTest lo revisa por perfil).
        ->and(config('horizon.defaults.supervisor-messages-live.queue') ?? config('horizon.defaults.supervisor-small-live.queue'))->toContain('messages:live');
});

it('el chat se entera en vivo cuando su mensaje sale, se entrega o se lee; las campañas no llenan el canal', function () {
    $c = speedInbound($this);
    Event::fake([InboxUpdated::class]);
    $sent = speedSend($this, 'inbox', $c);
    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->reason === 'delivery' && $e->conversationId === $c->publicId());
    $reply = speedMessage($this, $sent->messageId);
    expect($reply->status)->toBe('sent');

    // Entregado y leído por el webhook de Imagina Whats.
    Event::fake([InboxUpdated::class]);
    $status = function (string $event, string $providerId) {
        $body = json_encode(['event' => $event, 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'payload' => [
            'id' => (int) $providerId, 'channel' => 'wa', 'direction' => 'out', 'to' => '+573001234567', 'status' => str_replace('wa.message.', '', $event),
            'delivered_at' => now()->toIso8601String(), 'read_at' => $event === 'wa.message.read' ? now()->toIso8601String() : null, 'created_at' => now()->toIso8601String(),
        ]]);

        return $this->call('POST', '/webhooks/imagina-whats/'.$this->iw->publicId(), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw'),
        ], $body);
    };
    $status('wa.message.delivered', (string) $reply->provider_message_id)->assertOk();
    expect(speedMessage($this, $reply->id)->delivered_at)->not->toBeNull();
    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->reason === 'delivery');

    // Un mensaje de un flujo cambia de estado sin avisar a la bandeja.
    Event::fake([InboxUpdated::class]);
    speedSend($this, 'flow');
    Event::assertNotDispatched(InboxUpdated::class);
});

it('las respuestas a quien escribió en las últimas 24 h no cuentan para el tope del número no oficial', function () {
    config(['igr-messaging.imagina_whats.hourly_cap' => 1]);
    $c = speedInbound($this, 30);
    speedUnthrottle($this);
    expect(speedMessage($this, speedSend($this, 'system')->messageId)->status)->toBe('sent');
    // El tope de la hora ya se usó: lo automático queda aplazado y dice por qué…
    $deferred = speedMessage($this, speedSend($this, 'system')->messageId);
    expect($deferred->status)->toBe('deferred')->and($deferred->policy_reason)->toBe('account_cap');
    // …pero las respuestas del chat salen, varias seguidas, sin gastar el tope (se suelta el límite de uno por segundo
    // del número no oficial, que corre con el reloj real).
    foreach (['Claro', 'Te mando el catálogo', '¿Algo más?'] as $text) {
        speedUnthrottle($this);
        expect(speedMessage($this, speedSend($this, 'inbox', $c, $text)->messageId)->status)->toBe('sent');
    }
    $hour = 'ws:'.$this->ws->id.':cap:'.$this->iw->id.':h:'.now()->format('YmdH');
    expect((int) Redis::connection()->get($hour))->toBe(1);

    // El chat muestra a qué hora sale lo aplazado y por qué.
    ($this->in)(fn () => $deferred->forceFill(['conversation_id' => $c->id])->save());
    $detail = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}")->assertOk();
    $row = collect($detail->json('messages'))->firstWhere('status', 'deferred');
    expect($row['deferred_reason'])->toBe('account_cap')->and($row['deferred_until'])->toBe(now()->addHour()->startOfHour()->toIso8601String());

    // Sin un mensaje del cliente en las últimas 24 h, la respuesta sí cuenta.
    $this->travel(2)->days();
    speedUnthrottle($this);
    expect(speedMessage($this, speedSend($this, 'system')->messageId)->status)->toBe('sent');
    speedUnthrottle($this);
    expect(speedMessage($this, speedSend($this, 'inbox', $c, 'Hola de nuevo')->messageId)->status)->toBe('deferred');
});

it('mide la velocidad de los chats por proveedor y la revisión de la instalación dice dónde está la demora', function () {
    $c = speedInbound($this, 1);
    // Llegada: Imagina Whats avisó 4 s después; salida: el servidor tardó 2 s; entrega: Imagina Whats tardó 2 minutos.
    ($this->in)(function () use ($c) {
        Message::query()->where('direction', 'in')->update(['queued_at' => now()->subSeconds(64), 'created_at' => now()->subSeconds(60)]);
        $m = new Message;
        $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'conversation_id' => $c->id, 'channel_account_id' => $this->iw->id,
            'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'delivered',
            'payload' => ['type' => 'text', 'text' => 'Hola'], 'created_at' => now()->subSeconds(50), 'queued_at' => now()->subSeconds(50),
            'sent_at' => now()->subSeconds(48), 'delivered_at' => now()->subSeconds(48)->addMinutes(2)])->save();
    });
    // Un mensaje de hace dos días no cuenta.
    ($this->in)(fn () => (new Message)->forceFill(['id' => substr(ChatSpeed::ulidFloor(CarbonImmutable::now()->subDays(2)), 0, 25).'Z', 'workspace_id' => $this->ws->id,
        'contact_id' => $this->contact->id, 'channel_account_id' => $this->iw->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'direction' => 'in',
        'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text'], 'queued_at' => now()->subDays(2), 'created_at' => now()])->save());

    $speed = app(ChatSpeed::class)->lastDay();
    expect($speed['imagina_whats'])->toBe([
        'arrival' => ['p50' => 4, 'p90' => 4, 'n' => 1],
        'queue' => ['p50' => 2, 'p90' => 2, 'n' => 1],
        'delivery' => ['p50' => 120, 'p90' => 120, 'n' => 1],
    ]);

    $checks = collect(app(InstallationDoctor::class)->run())->keyBy('key');
    $iw = $checks['whatsapp.speed.imagina_whats'];
    expect($iw->status)->toBe('warning')->and($iw->detail)->toContain('ritmo humanizado')
        ->and(implode(' ', $iw->items))->toContain('4 s')->toContain('2 min');
    // En las pruebas no hay Reverb: la bandeja revisa cada 5 segundos.
    expect($checks['services.realtime']->status)->toBe('warning');
});
