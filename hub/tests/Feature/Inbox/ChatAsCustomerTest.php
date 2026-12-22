<?php

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * 0.27.0, C2 «El chat como lo ve el cliente»: el mensaje citado arriba de la burbuja (lo que citó el cliente y lo que
 * citamos nosotros), «Responder a este mensaje» con la cita del proveedor que la permite (Meta Cloud: `context.message_id`;
 * Imagina Whats: `reply_to_message_id`; los demás, sin cita y sin error), las tarjetas de producto en la bandeja y la cita
 * en el contexto del agente (nunca en el system).
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test', 'igr-messaging.meta.graph_version' => 'v99.0', 'igr.webhooks.allow_private_urls' => true]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    Http::fake([
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]], 'recipient_id' => '1', 'message_id' => 'm_'.Str::random(6)]),
        'whats.test/*' => Http::response(['data' => ['id' => 601, 'status' => 'queued']], 202),
    ]);
});

function c2MetaInbound($test, array $message)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [$message + ['from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function c2Chat($test, ?string $accountId = null): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)
        ->when($accountId !== null, fn ($q) => $q->where('channel_account_id', $accountId))->latest('created_at')->firstOrFail());
}

function c2Message($test, string $providerId): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Message::query()->where('provider_message_id', $providerId)->firstOrFail());
}

function c2Send($test, Conversation $c, array $body)
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/conversations/{$c->publicId()}/messages", $body + ['type' => 'text', 'client_id' => (string) Str::uuid()]);
}

function c2Detail($test, Conversation $c): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/conversations/{$c->publicId()}")->assertOk()->json();
}

/** El último envío al proveedor que pasa el filtro de URL. */
function c2Sent(string $needle): array
{
    $hits = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => $r->method() === 'POST' && str_contains($r->url(), $needle));

    return $hits->isEmpty() ? [] : $hits->last()->data();
}

it('Meta Cloud: «Responder a este mensaje» manda context.message_id y la bandeja muestra la cita arriba de la respuesta', function () {
    c2MetaInbound($this, ['id' => 'wamid.Q1', 'type' => 'text', 'text' => ['body' => '¿Tienen la camisa azul en talla M?']])->assertOk();
    $c = c2Chat($this);
    $quoted = c2Message($this, 'wamid.Q1');

    c2Send($this, $c, ['text' => 'Sí, nos queda una.', 'reply_to' => $quoted->publicId()])->assertCreated();
    $body = c2Sent('graph.test');
    expect($body['context'] ?? null)->toBe(['message_id' => 'wamid.Q1'])->and($body['type'])->toBe('text');

    $reply = ($this->in)(fn () => Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->latest('id')->firstOrFail());
    expect($reply->payload['reply_to'])->toBe($quoted->publicId())->and($reply->payload['context_id'])->toBe('wamid.Q1');

    $detail = c2Detail($this, $c);
    $row = collect($detail['messages'])->firstWhere('id', $reply->publicId());
    expect($row['quoted'])->toBe(['id' => $quoted->publicId(), 'direction' => 'in', 'type' => 'text', 'text' => '¿Tienen la camisa azul en talla M?', 'image' => null])
        ->and(collect($detail['messages'])->firstWhere('id', $quoted->publicId())['quoted'])->toBeNull()
        ->and($detail['account']['replies'])->toBeTrue();
});

it('lo que cita el cliente sale arriba de su burbuja: nuestro mensaje, uno suyo o «un mensaje anterior» si ya no está', function () {
    c2MetaInbound($this, ['id' => 'wamid.A1', 'type' => 'text', 'text' => ['body' => 'Hola']])->assertOk();
    $c = c2Chat($this);
    $ours = ($this->in)(function () use ($c) {
        $m = Message::query()->create([
            'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.BIZ1', 'direction' => 'out', 'kind' => MessageKind::Service, 'source_type' => 'inbox', 'status' => 'sent',
            'payload' => ['type' => 'text', 'text' => 'La camisa azul vale $89.000'], 'queued_at' => now(),
        ]);
        $m->forceFill(['conversation_id' => $c->id])->save();

        return $m;
    });

    c2MetaInbound($this, ['id' => 'wamid.A2', 'type' => 'text', 'text' => ['body' => '¿Y esa tiene envío?'], 'context' => ['from' => '1111', 'id' => 'wamid.BIZ1']])->assertOk();
    c2MetaInbound($this, ['id' => 'wamid.A3', 'type' => 'text', 'text' => ['body' => 'Eso que dije'], 'context' => ['from' => '573001234567', 'id' => 'wamid.A1']])->assertOk();
    c2MetaInbound($this, ['id' => 'wamid.A4', 'type' => 'text', 'text' => ['body' => '¿Y esto?'], 'context' => ['from' => '1111', 'id' => 'wamid.VIEJO']])->assertOk();

    $rows = collect(c2Detail($this, $c)['messages'])->keyBy('id');
    expect($rows[c2Message($this, 'wamid.A2')->publicId()]['quoted'])->toBe(['id' => $ours->publicId(), 'direction' => 'out', 'type' => 'text', 'text' => 'La camisa azul vale $89.000', 'image' => null])
        ->and($rows[c2Message($this, 'wamid.A3')->publicId()]['quoted']['direction'])->toBe('in')
        ->and($rows[c2Message($this, 'wamid.A3')->publicId()]['quoted']['text'])->toBe('Hola')
        ->and($rows[c2Message($this, 'wamid.A4')->publicId()]['quoted'])->toBe(['id' => null, 'direction' => null, 'type' => null, 'text' => null, 'image' => null]);

    // Un estado de WhatsApp o un mensaje de antes de conectar el número (0.79.0): no está, pero se sabe de quién era.
    c2MetaInbound($this, ['id' => 'wamid.A5', 'type' => 'text', 'text' => ['body' => 'Precio?'], 'context' => ['from' => '573000000000', 'id' => 'wamid.ESTADO']])->assertOk();
    c2MetaInbound($this, ['id' => 'wamid.A6', 'type' => 'text', 'text' => ['body' => 'Esto'], 'context' => ['from' => '573001234567', 'id' => 'wamid.SUYO']])->assertOk();
    // «Enviar mensaje» en un producto del catálogo manda un contexto que no es una cita.
    c2MetaInbound($this, ['id' => 'wamid.A7', 'type' => 'text', 'text' => ['body' => '¿Está disponible?'],
        'context' => ['from' => '573000000000', 'id' => 'wamid.HBgLMTY1MDM4Nzk0MzkVAgARGA9wcm9kdWN0X2lucXVpcnkA', 'referred_product' => ['catalog_id' => '1', 'product_retailer_id' => '2']]])->assertOk();
    $rows = collect(c2Detail($this, $c)['messages'])->keyBy('id');
    expect($rows[c2Message($this, 'wamid.A5')->publicId()]['quoted'])->toBe(['id' => null, 'direction' => 'out', 'type' => null, 'text' => null, 'image' => null])
        ->and($rows[c2Message($this, 'wamid.A6')->publicId()]['quoted']['direction'])->toBe('in')
        ->and($rows[c2Message($this, 'wamid.A7')->publicId()]['quoted'])->toBeNull();
});

it('no deja citar un mensaje de otro chat y sin cita el envío sale igual que antes', function () {
    c2MetaInbound($this, ['id' => 'wamid.B1', 'type' => 'text', 'text' => ['body' => 'Hola']])->assertOk();
    $c = c2Chat($this);
    $other = ($this->in)(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.OTRO', 'direction' => 'in', 'kind' => MessageKind::Service, 'source_type' => 'inbox', 'status' => 'received',
        'payload' => ['type' => 'text', 'text' => 'De otro chat'],
    ]));

    c2Send($this, $c, ['text' => 'Hola', 'reply_to' => $other->publicId()])->assertStatus(422);
    c2Send($this, $c, ['text' => 'Hola', 'reply_to' => 'msg_no-existe'])->assertStatus(422);
    expect(c2Sent('graph.test'))->toBe([]);

    c2Send($this, $c, ['text' => 'Hola, ¿en qué te ayudo?'])->assertCreated();
    expect(c2Sent('graph.test'))->not->toHaveKey('context');
});

it('Imagina Whats manda reply_to_message_id con el ID numérico del mensaje citado', function () {
    $account = ($this->in)(fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
    $body = json_encode(['event' => 'wa.message.received', 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String(), 'payload' => [
        'id' => 9301, 'type' => 'text', 'body' => '¿Cuánto vale el envío?', 'attachments' => [],
        'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000', 'status' => 'received', 'created_at' => now()->toIso8601String(),
    ]]);
    $this->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw'),
    ], $body)->assertOk();
    $c = c2Chat($this, $account->id);

    c2Send($this, $c, ['text' => 'Es gratis desde $150.000', 'reply_to' => c2Message($this, '9301')->publicId()])->assertCreated();
    expect(c2Sent('whats.test')['reply_to_message_id'] ?? null)->toBe(9301);
    expect(app(DriverRegistry::class)->capabilitiesOf($account)->replies)->toBeTrue();
});

it('Messenger no cita: la respuesta sale sin contexto y sin error', function () {
    $messenger = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
        'display_name' => 'Pinturas La 14', 'status' => 'active', 'is_default' => true, 'external_id' => '5551', 'identity' => 'Pinturas La 14',
        'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token-de-la-pagina']]));
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '5551', 'time' => now()->getTimestampMs(), 'messaging' => [
        ['sender' => ['id' => '9001'], 'recipient' => ['id' => '5551'], 'timestamp' => now()->getTimestampMs(), 'message' => ['mid' => 'm_IN1', 'text' => 'Hola']],
    ]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body)->assertOk();
    $c = ($this->in)(fn () => Conversation::query()->where('channel_account_id', $messenger->id)->sole());

    c2Send($this, $c, ['text' => 'Hola, ¿en qué te ayudo?', 'reply_to' => c2Message($this, 'm_IN1')->publicId()])->assertCreated();
    $sent = c2Sent('graph.test');
    expect($sent)->not->toBe([])->not->toHaveKey('context')->not->toHaveKey('reply_to')
        ->and(app(DriverRegistry::class)->capabilitiesOf($messenger)->replies)->toBeFalse()
        ->and(c2Detail($this, $c)['account']['replies'])->toBeFalse();
});

it('un producto del catálogo que el equipo manda por el chat sale como tarjeta en la bandeja', function () {
    [$site] = $this->connectedSite($this->ws);
    ($this->in)(fn () => DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => 'p-1',
        'type' => 'simple', 'name' => 'Camisa de lino', 'permalink' => 'https://tienda.co/producto/camisa-lino/', 'image_url' => 'https://tienda.co/img/camisa.jpg',
        'price' => '89000', 'regular_price' => '120000', 'sale_price' => '89000', 'currency' => 'COP', 'stock_status' => 'instock', 'status' => 'publish',
        'content_hash' => md5('camisa'), 'created_at' => now(), 'updated_at' => now()]));
    c2MetaInbound($this, ['id' => 'wamid.C1', 'type' => 'text', 'text' => ['body' => '¿Tienen camisas de lino?']])->assertOk();
    $c = c2Chat($this);

    c2Send($this, $c, ['text' => 'Sí, mírala: https://tienda.co/producto/camisa-lino/'])->assertCreated();
    $reply = ($this->in)(fn () => Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->latest('id')->firstOrFail());
    $row = collect(c2Detail($this, $c)['messages'])->firstWhere('id', $reply->publicId());

    expect($row['cards'])->toHaveCount(1)
        ->and($row['cards'][0])->toMatchArray(['kind' => 'product', 'title' => 'Camisa de lino', 'image' => 'https://tienda.co/img/camisa.jpg'])
        ->and($row['cards'][0]['url'])->toStartWith('https://go.test/c/')
        // La tarjeta lleva el mismo enlace rastreado del texto.
        ->and($row['text'])->toContain($row['cards'][0]['url']);
});

it('el agente recibe lo que el cliente citó en el contexto del turno, nunca en el system', function () {
    c2MetaInbound($this, ['id' => 'wamid.D1', 'type' => 'text', 'text' => ['body' => 'Hola']])->assertOk();
    $c = c2Chat($this);
    ($this->in)(function () use ($c) {
        $m = Message::query()->create([
            'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.BIZ2', 'direction' => 'out', 'kind' => MessageKind::Service, 'source_type' => 'inbox', 'status' => 'sent',
            'payload' => ['type' => 'text', 'text' => 'Tenemos la camisa de lino y la de algodón'], 'queued_at' => now(),
        ]);
        $m->forceFill(['conversation_id' => $c->id])->save();
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
            'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);
    });
    FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $ai = FakeAiGateway::install()->reply('¡Listo! ¿La de lino o la de algodón?');
    c2MetaInbound($this, ['id' => 'wamid.D2', 'type' => 'text', 'text' => ['body' => 'Quiero esa'], 'context' => ['from' => '1111', 'id' => 'wamid.BIZ2']])->assertOk();
    if ($ai->requests === []) {
        // Si el webhook no corrió el turno (la calma del agente), se corre como lo hace la cola.
        ($this->in)(fn () => app(ConversationAgent::class)->onInbound($c->fresh(), c2Message($this, 'wamid.D2')));
    }

    $request = $ai->requests[0]['request'];
    $messages = $request->messages;
    $last = $messages[count($messages) - 1];
    expect($last['content'][0]['text'])->toContain('citando este mensaje que le envió el negocio: «Tenemos la camisa de lino y la de algodón»')
        ->and($last['content'][1]['text'])->toBe('Quiero esa')
        ->and(json_encode($request->system))->not->toContain('citando');
});
