<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\Drivers\BulkGateSmsDriver;
use App\Domain\Messaging\Channels\Drivers\InfobipSmsDriver;
use App\Domain\Messaging\Channels\Sms\BulkGateApi;
use App\Domain\Messaging\Channels\Sms\InfobipApi;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Domain\Messaging\Support\SmsRates;
use App\Domain\Messaging\Support\WebhookUrlToken;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * SMS por Infobip y BulkGate (0.58.0, modulos.md M07): envío, errores y reintentos, conexión, avisos con el token de
 * la URL, estados, entrantes, bajas por palabra y costo.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    app()->forgetInstance(TemplateRenderer::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->api = "/api/w/{$this->ws->publicId()}";
});

/** Una cuenta de Infobip activa y por defecto del canal SMS. */
function smspInfobip($test, array $config = [], string $status = 'active'): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'sms', 'provider' => 'infobip', 'display_name' => 'SMS (Infobip)', 'status' => $status,
        'is_default' => true, 'external_id' => 'TIENDA', 'identity' => 'TIENDA',
        'config' => $config + ['base_url' => 'https://abc123.api.infobip.com', 'api_key' => 'clave-de-infobip-0123456789abcdef', 'from' => 'TIENDA'],
    ]));
}

/** Una cuenta de BulkGate activa y por defecto del canal SMS. */
function smspBulkGate($test, array $config = [], string $status = 'active'): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'sms', 'provider' => 'bulkgate', 'display_name' => 'SMS (BulkGate)', 'status' => $status,
        'is_default' => true, 'external_id' => '39238', 'identity' => 'Tienda',
        'config' => $config + ['application_id' => '39238', 'application_token' => str_repeat('t', 50), 'sender_id' => 'gText', 'sender_value' => 'Tienda'],
    ]));
}

function smspOut(string $to = '+573001234567', bool $marketing = false, string $text = 'Hola Ana'): OutgoingMessage
{
    return new OutgoingMessage('msg_01ABC', $to, $marketing, text: $text);
}

/** Un SMS ya enviado al contacto por esa cuenta. */
function smspSent($test, ChannelAccount $account, string $providerId, string $status = 'sent'): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $account, $providerId, $status) {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $account->id,
            'channel' => 'sms', 'provider' => $account->provider, 'provider_message_id' => $providerId, 'direction' => 'out', 'kind' => 'transactional',
            'source_type' => 'flow', 'source_id' => 'fl_1', 'status' => $status, 'queued_at' => now()->subMinute(), 'sent_at' => now()->subMinute(), 'payload' => ['to' => 'x'],
        ])->save();

        return $m;
    });
}

function smspSmsConsent($test): ?string
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ContactConsent::query()->where('contact_id', $test->contact->id)->where('channel', 'sms')->value('status'));
}

function smspFresh(Message $message): Message
{
    return Message::withoutWorkspaceScope()->findOrFail($message->id);
}

function smspInfobipAccepted(string $id = 'msg_01ABC'): array
{
    return ['bulkId' => 'b-1', 'messages' => [['messageId' => $id, 'destination' => '573001234567', 'details' => ['messageCount' => 1],
        'status' => ['groupId' => 1, 'groupName' => 'PENDING', 'id' => 26, 'name' => 'PENDING_ACCEPTED', 'description' => 'Message sent to next instance']]]];
}

function smspBulkGateAccepted(string $id = 'idx-1'): array
{
    return ['data' => ['total' => ['price' => 1, 'status' => ['sent' => 0, 'accepted' => 1, 'scheduled' => 0, 'error' => 0]],
        'response' => [['status' => 'accepted', 'message_id' => $id, 'part_id' => [$id], 'number' => '573001234567', 'channel' => 'sms']]]];
}

// ---------------------------------------------------------------- Infobip: envío

it('Infobip: envía con «App» y la clave, el ID del hub en el destino y pide los reportes a la URL con token', function () {
    $account = smspInfobip($this);
    Http::fake(['abc123.api.infobip.com/*' => Http::response(smspInfobipAccepted())]);

    $result = (new InfobipSmsDriver)->send($account, smspOut());

    expect($result->ok)->toBeTrue()->and($result->providerMessageId)->toBe('msg_01ABC');
    $url = WebhookUrlToken::url($account, 'infobip');
    expect($url)->toStartWith('https://go.test/webhooks/infobip/'.$account->publicId().'/')
        ->and(strlen(basename($url)))->toBe(WebhookUrlToken::LENGTH);
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://abc123.api.infobip.com/sms/3/messages' && $r->method() === 'POST'
        && $r->header('Authorization') === ['App clave-de-infobip-0123456789abcdef']
        && $r['messages'][0]['sender'] === 'TIENDA'
        && $r['messages'][0]['destinations'] === [['to' => '573001234567', 'messageId' => 'msg_01ABC']]
        && $r['messages'][0]['content'] === ['text' => 'Hola Ana']
        && $r['messages'][0]['webhooks']['delivery']['url'] === $url
        && $r['messages'][0]['webhooks']['contentType'] === 'application/json');
});

it('Infobip: un remitente numérico sale sin el +', function () {
    $account = smspInfobip($this, ['from' => '+15005550006']);
    Http::fake(['abc123.api.infobip.com/*' => Http::response(smspInfobipAccepted())]);
    (new InfobipSmsDriver)->send($account, smspOut());
    Http::assertSent(fn (HttpRequest $r) => $r['messages'][0]['sender'] === '15005550006');
});

it('Infobip: errores y reintentos (:dataset)', function (int|string $status, array $body, bool $ok, bool $retryable, string $code) {
    $account = smspInfobip($this);
    Http::fake(['abc123.api.infobip.com/*' => $status === 'connection' ? Http::failedConnection() : Http::response($body, $status)]);

    $result = (new InfobipSmsDriver)->send($account, smspOut());

    expect($result->ok)->toBe($ok)->and($result->retryable)->toBe($retryable)->and($result->errorCode)->toBe($code)
        ->and((string) $result->error)->not->toContain('3001234567')->not->toContain('clave-de-infobip');
})->with([
    'clave mala (401)' => [401, ['errorCode' => 'E401', 'description' => 'Unauthorized', 'action' => 'Check the API key'], false, false, 'E401'],
    'sin permiso (403)' => [403, ['errorCode' => 'E403', 'description' => 'Forbidden'], false, false, 'E403'],
    'límite de velocidad (429)' => [429, ['errorCode' => 'E429', 'description' => 'Too many requests'], false, true, 'E429'],
    'caída de Infobip (503)' => [503, [], false, true, '503'],
    'petición mala (400, formato anterior)' => [400, ['requestError' => ['serviceException' => ['messageId' => 'BAD_REQUEST', 'text' => 'Bad request']]], false, false, 'BAD_REQUEST'],
    'sin red' => ['connection', [], false, true, 'connection'],
    'rechazado al recibirlo' => [200, ['messages' => [['messageId' => 'msg_01ABC', 'status' => ['groupName' => 'REJECTED', 'name' => 'REJECTED_DESTINATION', 'description' => 'Destination +573001234567 is not valid']]]], false, false, 'REJECTED_DESTINATION'],
]);

it('Infobip: un número inválido o una cuenta sin datos no llaman a Infobip', function () {
    Http::fake();
    $account = smspInfobip($this);
    $invalid = (new InfobipSmsDriver)->send($account, smspOut('+57'));
    $account->forceFill(['config' => ['base_url' => 'https://abc123.api.infobip.com']])->save();
    $missing = (new InfobipSmsDriver)->send($account, smspOut());

    expect($invalid->ok)->toBeFalse()->and($invalid->retryable)->toBeFalse()->and($invalid->errorCode)->toBe('invalid_number')
        ->and($missing->errorCode)->toBe('not_configured');
    Http::assertNothingSent();
});

it('Infobip y BulkGate: tope de partes, envíos por segundo y tarifa por país con la de Twilio de respaldo', function () {
    config(['igr-messaging.infobip.rate_per_second' => 7]);
    $caps = (new InfobipSmsDriver)->capabilities();
    expect($caps->maxText)->toBe(1600)->and($caps->ratePerSecond)->toBe(7)->and($caps->marketing)->toBeTrue()
        ->and((new BulkGateSmsDriver)->capabilities()->maxText)->toBe(1600)
        ->and((new InfobipSmsDriver)->estimateCost(smspInfobip($this), 'CO', MessageKind::Marketing))->toBe(0.00386)
        ->and((new BulkGateSmsDriver)->estimateCost(smspBulkGate($this), 'mx', MessageKind::Transactional))->toBe(0.00537)
        // Un país sin fila usa la de por defecto del proveedor; un proveedor sin tabla, la de Twilio.
        ->and(SmsRates::usd('infobip', 'AR'))->toBe(0.08052)
        ->and(SmsRates::usd('twilio', 'CO'))->toBe((float) config('igr-messaging.costs.sms_usd.CO'))
        ->and(SmsRates::hasTable('bulkgate'))->toBeTrue()->and(SmsRates::hasTable('twilio'))->toBeFalse();
});

it('el despachador envía por la cuenta de Infobip por defecto y guarda el costo de lista de Infobip', function () {
    smspInfobip($this);
    Http::fake(['abc123.api.infobip.com/*' => function (HttpRequest $r) {
        return Http::response(smspInfobipAccepted((string) $r['messages'][0]['destinations'][0]['messageId']));
    }]);

    $result = app(CurrentWorkspace::class)->run($this->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $this->contact->id, Channel::Sms, MessageKind::Transactional, 'flow', sourceId: 'fl_01', context: ['text' => 'Tu pedido va en camino'],
    )));

    expect($result->status)->toBe(DispatchResult::QUEUED);
    $message = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->sole());
    expect($message->provider)->toBe('infobip')->and($message->status)->toBe('sent')
        ->and($message->provider_message_id)->toBe($message->publicId())
        ->and((float) $message->cost_estimated)->toEqualWithDelta(0.00386, 0.000001);
});

// ---------------------------------------------------------------- BulkGate: envío

it('BulkGate: lo transaccional por la ruta transaccional, el marketing por la promocional, con remitente y unicode', function () {
    $account = smspBulkGate($this);
    Http::fake(['portal.bulkgate.com/*' => Http::sequence()->push(smspBulkGateAccepted('idx-1'))->push(smspBulkGateAccepted('idx-2'))]);

    $transactional = (new BulkGateSmsDriver)->send($account, smspOut());
    $marketing = (new BulkGateSmsDriver)->send($account, smspOut(marketing: true, text: 'Oferta de hoy 🎉'));

    expect($transactional->ok)->toBeTrue()->and($transactional->providerMessageId)->toBe('idx-1')
        ->and($marketing->providerMessageId)->toBe('idx-2');
    $sent = Http::recorded()->map(fn (array $pair) => $pair[0])->values();
    expect($sent[0]->url())->toBe('https://portal.bulkgate.com/api/2.0/advanced/transactional')
        ->and($sent[0]['application_id'])->toBe(39238)->and($sent[0]['application_token'])->toBe(str_repeat('t', 50))
        ->and($sent[0]['number'])->toBe(['573001234567'])->and($sent[0]['text'])->toBe('Hola Ana')
        ->and($sent[0]['channel'])->toBe(['sms' => ['sender_id' => 'gText', 'sender_id_value' => 'Tienda', 'unicode' => false]])
        ->and($sent[1]->url())->toBe('https://portal.bulkgate.com/api/2.0/advanced/promotional')
        ->and($sent[1]['channel']['sms']['unicode'])->toBeTrue();
});

it('BulkGate: errores y reintentos (:dataset)', function (int|string $status, array $body, bool $retryable, string $code) {
    $account = smspBulkGate($this);
    Http::fake(['portal.bulkgate.com/*' => $status === 'connection' ? Http::failedConnection() : Http::response($body, $status)]);

    $result = (new BulkGateSmsDriver)->send($account, smspOut());

    expect($result->ok)->toBeFalse()->and($result->retryable)->toBe($retryable)->and($result->errorCode)->toBe($code)
        ->and($result->retryAt)->toBeNull()
        ->and((string) $result->error)->not->toContain(str_repeat('t', 50));
})->with([
    'token malo (401)' => [401, ['type' => 'unknown_identity', 'code' => 401, 'error' => 'Unknown identity / unauthorized / empty application_id', 'detail' => null], false, 'unknown_identity'],
    'número inválido (400)' => [400, ['type' => 'invalid_phone_number', 'code' => 400, 'error' => 'Invalid phone number', 'detail' => null], false, 'invalid_phone_number'],
    'límite de velocidad (429)' => [429, [], true, '429'],
    'caída de BulkGate (500)' => [500, [], true, '500'],
    'sin red' => ['connection', [], true, 'connection'],
    'destinatario inválido' => [200, ['data' => ['response' => [['status' => 'invalid_number', 'number' => '573001234567', 'channel' => 'sms']]]], false, 'invalid_number'],
    'en la lista negra' => [200, ['data' => ['response' => [['status' => 'blacklisted', 'number' => '573001234567', 'channel' => 'sms']]]], false, 'blacklisted'],
]);

it('BulkGate: el tope por hora de una cuenta nueva aplaza el SMS a la hora siguiente', function () {
    $account = smspBulkGate($this);
    Http::fake(['portal.bulkgate.com/*' => Http::response(['type' => 'an_hourly_transaction_messages_quota_has_been_exhausted', 'code' => 400,
        'error' => 'An hourly transaction messages quota has been exhausted', 'detail' => null], 400)]);

    $result = (new BulkGateSmsDriver)->send($account, smspOut());

    expect($result->ok)->toBeFalse()->and($result->errorCode)->toBe('hourly_quota')
        ->and($result->retryAt?->equalTo(CarbonImmutable::parse('2026-11-17 11:00:00', 'America/Bogota')))->toBeTrue();
});

// ---------------------------------------------------------------- Conexión

it('Infobip: conecta probando la clave, guarda el saldo y responde la URL del aviso con token', function () {
    Http::fake([
        'abc123.api.infobip.com/sms/1/preview' => Http::response(['originalText' => 'Prueba', 'previews' => [['textPreview' => 'Prueba', 'messageCount' => 1]]]),
        'abc123.api.infobip.com/account/1/balance' => Http::response(['balance' => 47.79, 'currency' => 'USD']),
    ]);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/infobip", [
        'base_url' => 'abc123.api.infobip.com', 'api_key' => 'clave-de-infobip-0123456789abcdef', 'from' => '3001112222',
    ])->assertCreated();

    $account = ChannelAccount::withoutWorkspaceScope()->where('provider', 'infobip')->sole();
    expect($res->json('data.provider'))->toBe('infobip')->and($res->json('data.channel'))->toBe('sms')
        ->and($res->json('webhook.needs_manual'))->toBeTrue()
        ->and($res->json('webhook.url'))->toBe(WebhookUrlToken::url($account, 'infobip'))
        ->and($res->json('data.webhook_url'))->toBe($res->json('webhook.url'))
        ->and($res->json('data.webhook_ready'))->toBeFalse()
        ->and($res->json('data.sms_balance.amount'))->toEqualWithDelta(47.79, 0.0001)->and($res->json('data.sms_balance.currency'))->toBe('USD')
        ->and($res->getContent())->not->toContain('clave-de-infobip')
        ->and($account->credential('base_url'))->toBe('https://abc123.api.infobip.com')
        ->and($account->credential('from'))->toBe('+573001112222')
        ->and($account->status)->toBe('active');
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://abc123.api.infobip.com/sms/1/preview' && $r->header('Authorization') === ['App clave-de-infobip-0123456789abcdef']);
    $audit = DB::table('audit_logs')->where('action', 'channel.created')->latest('id')->first();
    expect($audit)->not->toBeNull()->and(json_encode($audit))->toContain('infobip')->not->toContain('clave-de-infobip');
    // El listado no trae la clave.
    expect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->getContent())->not->toContain('clave-de-infobip');
});

it('Infobip: rechaza la URL base, el remitente y la clave malos sin guardar nada', function () {
    Http::fake(['abc123.api.infobip.com/*' => Http::response(['errorCode' => 'E401', 'description' => 'Unauthorized'], 401)]);
    $body = ['base_url' => 'https://abc123.api.infobip.com', 'api_key' => 'clave-de-infobip-0123456789abcdef', 'from' => 'TIENDA'];
    foreach (['https://abc123.infobip.com', 'http://abc123.api.infobip.com', 'https://abc123.api.infobip.com/sms/3/messages',
        'https://abc123.api.infobip.com:8443', 'https://evil.test/?h=abc123.api.infobip.com', 'https://abc123.api.infobip.com.evil.test'] as $bad) {
        $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/infobip", ['base_url' => $bad] + $body)
            ->assertUnprocessable()->assertJsonValidationErrors('base_url');
    }
    foreach (['MI TIENDA', 'AB', 'TIENDAMUYLARGA', '¡Hola!'] as $bad) {
        $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/infobip", ['from' => $bad] + $body)
            ->assertUnprocessable()->assertJsonValidationErrors('from');
    }
    Http::assertNothingSent();

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/infobip", $body)->assertUnprocessable()->assertJsonValidationErrors('api_key');
    expect($res->json('errors.api_key.0'))->toContain('La clave no es válida o no tiene permiso para SMS')
        ->and(ChannelAccount::withoutWorkspaceScope()->where('provider', 'infobip')->exists())->toBeFalse();
});

it('conectar Infobip o BulkGate solo lo hace el dueño o un administrador', function () {
    Http::fake();
    $agent = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($agent)->postJson("{$this->api}/channels/sms/infobip", ['base_url' => 'abc123.api.infobip.com', 'api_key' => str_repeat('k', 30), 'from' => 'TIENDA'])->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/channels/sms/bulkgate", ['application_id' => '1', 'application_token' => str_repeat('k', 30), 'sender_id' => 'gSystem'])->assertForbidden();
    Http::assertNothingSent();
});

it('BulkGate: conecta probando el ID y el token con la consulta del crédito', function () {
    Http::fake(['portal.bulkgate.com/api/2.0/advanced/info' => Http::response(['data' => ['wallet' => 'bg1', 'credit' => 215.8, 'currency' => 'credits', 'free_messages' => [], 'datetime' => '2026-11-17T16:00:00+01:00']])]);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/bulkgate", [
        'application_id' => '39238', 'application_token' => str_repeat('a', 50), 'sender_id' => 'gText', 'sender_value' => 'Tienda',
    ])->assertCreated();

    $account = ChannelAccount::withoutWorkspaceScope()->where('provider', 'bulkgate')->sole();
    expect($res->json('webhook.url'))->toBe(WebhookUrlToken::url($account, 'bulkgate'))->toStartWith('https://go.test/webhooks/bulkgate/'.$account->publicId().'/')
        ->and($res->json('webhook.needs_manual'))->toBeTrue()
        ->and($res->json('data.sms_balance.amount'))->toEqualWithDelta(215.8, 0.0001)->and($res->json('data.sms_balance.currency'))->toBe('credits')
        ->and($res->getContent())->not->toContain(str_repeat('a', 50))
        ->and($account->credential('sender_id'))->toBe('gText')->and($account->credential('sender_value'))->toBe('Tienda');
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://portal.bulkgate.com/api/2.0/advanced/info'
        && $r['application_id'] === 39238 && $r['application_token'] === str_repeat('a', 50));
});

it('BulkGate: rechaza el tipo de remitente, el remitente y el token malos', function () {
    Http::fake(['portal.bulkgate.com/*' => Http::response(['type' => 'unknown_identity', 'code' => 401, 'error' => 'Unknown identity', 'detail' => null], 401)]);
    $body = ['application_id' => '39238', 'application_token' => str_repeat('a', 50), 'sender_id' => 'gText', 'sender_value' => 'Tienda'];
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/bulkgate", ['sender_id' => 'gMobile'] + $body)->assertUnprocessable()->assertJsonValidationErrors('sender_id');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/bulkgate", ['sender_value' => null] + $body)->assertUnprocessable()->assertJsonValidationErrors('sender_value');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/bulkgate", ['sender_value' => 'Un nombre muy largo'] + $body)->assertUnprocessable()->assertJsonValidationErrors('sender_value');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/bulkgate", ['sender_id' => 'gOwn', 'sender_value' => '12'] + $body)->assertUnprocessable()->assertJsonValidationErrors('sender_value');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/bulkgate", ['application_id' => 'abc'] + $body)->assertUnprocessable()->assertJsonValidationErrors('application_id');
    Http::assertNothingSent();

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/bulkgate", $body)->assertUnprocessable()->assertJsonValidationErrors('application_token');
    expect(ChannelAccount::withoutWorkspaceScope()->where('provider', 'bulkgate')->exists())->toBeFalse();
});

it('«Comprobar conexión» vuelve a probar la clave: guarda el saldo o deja el motivo', function () {
    $account = smspInfobip($this);
    Http::fake([
        'abc123.api.infobip.com/sms/1/preview' => Http::sequence()->push(['previews' => []])->push(['errorCode' => 'E401', 'description' => 'Unauthorized'], 401),
        'abc123.api.infobip.com/account/1/balance' => Http::response(['balance' => 12.5, 'currency' => 'EUR']),
    ]);

    $ok = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk();
    expect($ok->json('data.sms_balance.currency'))->toBe('EUR')->and($ok->json('data.last_error'))->toBeNull();

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertUnprocessable()->assertJsonValidationErrors('account');
    expect(ChannelAccount::withoutWorkspaceScope()->find($account->id)->last_error)->toContain('La clave no es válida');
});

// ---------------------------------------------------------------- Avisos (webhooks)

it('Infobip: los reportes de entrega cambian el estado con el token bueno; sin él, 401', function () {
    $account = smspInfobip($this);
    $delivered = smspSent($this, $account, 'msg_01AAA');
    $failed = smspSent($this, $account, 'msg_01BBB');
    $pending = smspSent($this, $account, 'msg_01CCC');
    $duplicate = smspSent($this, $account, 'msg_01DDD');
    $report = ['results' => [
        ['messageId' => 'msg_01AAA', 'to' => '573001234567', 'doneAt' => '2026-11-17T15:00:05.000+0000', 'messageCount' => 1,
            'status' => ['groupId' => 3, 'groupName' => 'DELIVERED', 'id' => 5, 'name' => 'DELIVERED_TO_HANDSET', 'description' => 'Message delivered to handset'],
            'error' => ['groupId' => 0, 'groupName' => 'OK', 'id' => 0, 'name' => 'NO_ERROR', 'description' => 'No Error', 'permanent' => false]],
        ['messageId' => 'msg_01BBB', 'to' => '573001234567', 'doneAt' => '2026-11-17T15:00:06.000+0000',
            'status' => ['groupId' => 2, 'groupName' => 'UNDELIVERABLE', 'id' => 9, 'name' => 'UNDELIVERABLE_NOT_DELIVERED', 'description' => 'Message sent not delivered'],
            'error' => ['groupId' => 1, 'groupName' => 'HANDSET_ERRORS', 'id' => 27, 'name' => 'EC_ABSENT_SUBSCRIBER', 'description' => 'Absent Subscriber', 'permanent' => false]],
        ['messageId' => 'msg_01CCC', 'status' => ['groupId' => 1, 'groupName' => 'PENDING', 'id' => 3, 'name' => 'PENDING_WAITING_DELIVERY']],
        ['messageId' => 'msg_01DDD', 'status' => ['groupId' => 5, 'groupName' => 'REJECTED', 'id' => 0, 'name' => 'REJECTED_DUPLICATE_MESSAGE_ID']],
    ]];
    $url = '/webhooks/infobip/'.$account->publicId();

    $this->postJson($url.'/'.str_repeat('0', 40), $report)->assertUnauthorized();
    $this->postJson($url.'/corto', $report)->assertUnauthorized();
    expect(smspFresh($delivered)->status)->toBe('sent');

    $this->postJson($url.'/'.WebhookUrlToken::for($account), $report)->assertOk();
    $failedNow = smspFresh($failed);
    expect(smspFresh($delivered)->status)->toBe('delivered')
        ->and(smspFresh($delivered)->delivered_at?->equalTo(CarbonImmutable::parse('2026-11-17T15:00:05Z')))->toBeTrue()
        ->and($failedNow->status)->toBe('failed')->and($failedNow->error_code)->toBe('EC_ABSENT_SUBSCRIBER')
        ->and($failedNow->failed_reason)->toContain('Absent Subscriber')
        ->and(smspFresh($pending)->status)->toBe('sent')
        ->and(smspFresh($duplicate)->status)->toBe('sent');
});

it('Infobip: una respuesta STOP revoca el SMS, confirma por Infobip y marca el aviso como listo; repetida no entra dos veces', function () {
    $account = smspInfobip($this);
    Http::fake(['abc123.api.infobip.com/*' => fn (HttpRequest $r) => Http::response(smspInfobipAccepted((string) $r['messages'][0]['destinations'][0]['messageId']))]);
    $inbound = ['results' => [['messageId' => 'ib-mo-1', 'from' => '573001234567', 'to' => '447491163443', 'text' => 'STOP', 'cleanText' => '',
        'keyword' => 'STOP', 'receivedAt' => '2026-11-17T15:00:00.000+0000', 'smsCount' => 1, 'price' => ['pricePerMessage' => 0, 'currency' => 'EUR']]],
        'messageCount' => 1, 'pendingMessageCount' => 0];
    $url = '/webhooks/infobip/'.$account->publicId().'/'.WebhookUrlToken::for($account);

    $list = fn () => collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->json('data'))->firstWhere('provider', 'infobip');
    expect($list()['webhook_ready'])->toBeFalse();

    $this->postJson($url, $inbound)->assertOk();
    $this->postJson($url, $inbound)->assertOk();

    $in = Message::withoutWorkspaceScope()->where('provider', 'infobip')->where('direction', 'in')->get();
    expect($in)->toHaveCount(1)->and($in->first()->provider_message_id)->toBe('ib-mo-1')->and($in->first()->contact_id)->toBe($this->contact->id)
        ->and(smspSmsConsent($this))->toBe('revoked')
        ->and($list()['webhook_ready'])->toBeTrue()->and($list()['webhook_seen_at'])->not->toBeNull();
    // La confirmación de la baja salió por la misma cuenta de Infobip.
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sms/3/messages') && $r['messages'][0]['destinations'][0]['to'] === '573001234567');
});

it('BulkGate: los reportes llegan uno por GET, en lote por POST con JSON o por POST de formulario; los no finales no cambian nada', function () {
    $account = smspBulkGate($this);
    $one = smspSent($this, $account, 'idx-1');
    $two = smspSent($this, $account, 'idx-2');
    $three = smspSent($this, $account, 'idx-3');
    $four = smspSent($this, $account, 'idx-4');
    $url = '/webhooks/bulkgate/'.$account->publicId().'/'.WebhookUrlToken::for($account);

    $this->get($url.'?'.http_build_query(['status' => 1, 'smsID' => 'idx-1', 'price' => 0.6, 'channel' => 'sms', 'date' => '2611171600;2611171601']))->assertOk();
    $this->postJson($url, [
        ['status' => 3, 'smsID' => 'idx-2_1', 'price' => 0.6, 'channel' => 'sms', 'date' => '2611171600;2611171602'],
        ['status' => 2, 'smsID' => 'idx-3', 'price' => 0.6, 'channel' => 'sms', 'date' => '2611171600;2611171602'],
    ])->assertOk();
    // Y uno solo por POST de formulario.
    $this->post($url, ['status' => 1, 'smsID' => 'idx-4', 'channel' => 'sms', 'date' => '2611171600;2611171603'])->assertOk();

    expect(smspFresh($one)->status)->toBe('delivered')
        ->and(smspFresh($four)->status)->toBe('delivered')
        // `date` va en hora de Europa Central: 16:01 en Praga (UTC+1 en noviembre) son las 15:01 UTC.
        ->and(smspFresh($one)->delivered_at?->equalTo(CarbonImmutable::parse('2026-11-17T15:01:00Z')))->toBeTrue()
        ->and(smspFresh($two)->status)->toBe('failed')->and(smspFresh($two)->error_code)->toBe('3')
        ->and(smspFresh($three)->status)->toBe('sent');
});

it('BulkGate: con un token malo, 401; la cuenta desconectada, 410; la prueba del portal marca el aviso como listo', function () {
    $account = smspBulkGate($this);
    $sent = smspSent($this, $account, 'idx-1');
    $base = '/webhooks/bulkgate/'.$account->publicId();

    $this->get($base.'/'.str_repeat('a', 40).'?status=1&smsID=idx-1')->assertUnauthorized();
    // El token de otra cuenta tampoco sirve.
    $other = smspInfobip($this);
    $this->get($base.'/'.WebhookUrlToken::for($other).'?status=1&smsID=idx-1')->assertUnauthorized();
    $this->get('/webhooks/bulkgate/no-es-un-id/'.WebhookUrlToken::for($account))->assertUnauthorized();
    expect(smspFresh($sent)->status)->toBe('sent');

    // Un token bueno de una cuenta borrada o de otro proveedor: 410.
    $ghost = smspBulkGate($this);
    $ghostUrl = '/webhooks/bulkgate/'.$ghost->publicId().'/'.WebhookUrlToken::for($ghost);
    DB::table('channel_accounts')->where('id', $ghost->id)->delete();
    $this->get($ghostUrl)->assertGone();
    $this->get('/webhooks/bulkgate/'.$other->publicId().'/'.WebhookUrlToken::for($other))->assertGone();

    $this->get($base.'/'.WebhookUrlToken::for($account))->assertOk();
    expect(collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->json('data'))->firstWhere('provider', 'bulkgate')['webhook_ready'])->toBeTrue();

    $account->forceFill(['status' => 'disconnected'])->save();
    $this->get($base.'/'.WebhookUrlToken::for($account).'?status=1&smsID=idx-1')->assertGone();
    expect(smspFresh($sent)->status)->toBe('sent');
});

it('BulkGate: una respuesta STOP revoca el SMS y confirma por BulkGate; repetida en el mismo minuto no entra dos veces', function () {
    $account = smspBulkGate($this);
    Http::fake(['portal.bulkgate.com/*' => Http::response(smspBulkGateAccepted('idx-c'))]);
    $url = '/webhooks/bulkgate/'.$account->publicId().'/'.WebhookUrlToken::for($account)
        .'?'.http_build_query(['status' => 10, 'from' => '573001234567', 'to' => '447700900000', 'message' => 'STOP', 'channel' => 'sms']);

    $this->get($url)->assertOk();
    $this->get($url)->assertOk();

    $in = Message::withoutWorkspaceScope()->where('provider', 'bulkgate')->where('direction', 'in')->get();
    expect($in)->toHaveCount(1)->and($in->first()->contact_id)->toBe($this->contact->id)
        ->and(smspSmsConsent($this))->toBe('revoked');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/2.0/advanced/transactional') && $r['number'] === ['573001234567']);
});

it('los avisos: el token malo cuenta por red y los buenos por cuenta, cada una con su cupo (0.67.0, auditoría C2/C3)', function () {
    config(['igr-hooks.per_minute.sms' => 3, 'igr-hooks.bad_per_minute' => 5]);
    $account = smspBulkGate($this);
    $other = smspInfobip($this);
    $url = '/webhooks/bulkgate/'.$account->publicId().'/'.WebhookUrlToken::for($account);
    $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    // Tokens malos desde una red: 401 hasta el tope, luego 429; no gastan el cupo de la cuenta.
    for ($i = 0; $i < 5; $i++) {
        $from('203.0.113.5')->get('/webhooks/bulkgate/'.$account->publicId().'/'.str_repeat('x', 40))->assertUnauthorized();
    }
    $from('203.0.113.5')->get('/webhooks/bulkgate/'.$account->publicId().'/'.str_repeat('x', 40))->assertStatus(429)->assertHeader('Retry-After');
    // Los buenos, aun desde esa red, pasan hasta el tope de su cuenta.
    for ($i = 0; $i < 3; $i++) {
        $from('203.0.113.5')->get($url)->assertOk();
    }
    $this->get($url)->assertStatus(429)->assertHeader('Retry-After');
    // Otra cuenta, desde la misma IP, tiene su propio cupo.
    $from('203.0.113.5')->postJson('/webhooks/infobip/'.$other->publicId().'/'.WebhookUrlToken::for($other), ['results' => []])->assertOk();
});

it('regenerar la URL del aviso: la anterior deja de servir, queda en la auditoría y solo lo hace quien administra (0.67.0, C4/D2)', function () {
    $account = smspBulkGate($this);
    $old = WebhookUrlToken::for($account);
    $this->get('/webhooks/bulkgate/'.$account->publicId().'/'.$old)->assertOk();

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->postJson("{$this->api}/channels/{$account->publicId()}/webhook-token")->assertForbidden();
    $agentList = $this->actingAs($agent)->getJson("{$this->api}/channels")->assertOk();
    expect(collect($agentList->json('data'))->firstWhere('provider', 'bulkgate')['webhook_url'])->toBeNull()
        ->and($agentList->getContent())->not->toContain($old);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/webhook-token")->assertOk();
    $new = basename((string) $res->json('webhook.url'));
    expect($new)->not->toBe($old)->toHaveLength(WebhookUrlToken::LENGTH)
        ->and($res->json('data.webhook_url'))->toBe($res->json('webhook.url'));
    $this->get('/webhooks/bulkgate/'.$account->publicId().'/'.$old)->assertUnauthorized();
    $this->get('/webhooks/bulkgate/'.$account->publicId().'/'.$new)->assertOk();
    expect(DB::table('audit_logs')->where('action', 'channel.webhook_token_rotated')->count())->toBe(1)
        ->and((string) DB::table('audit_logs')->where('action', 'channel.webhook_token_rotated')->value('changes'))->not->toContain($new)
        ->and((string) DB::table('channel_accounts')->where('id', $account->id)->value('config'))->not->toContain($new);

    // Una cuenta que no es de SMS con token: 404.
    $meta = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'ses', 'display_name' => 'Correo', 'status' => 'active', 'config' => [],
    ]));
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$meta->publicId()}/webhook-token")->assertNotFound();
});

// ---------------------------------------------------------------- 0.69.9: región, permisos, duplicados y avisos

it('Infobip: conecta con la URL de su región (fuera de la UE) y acepta la clave aunque la vista previa diga 403', function () {
    Http::fake([
        'abc123.api-us.infobip.com/sms/1/preview' => Http::response(['errorCode' => 'E403', 'description' => 'Forbidden'], 403),
        'abc123.api-us.infobip.com/account/1/balance' => Http::response(['balance' => 5.5, 'currency' => 'USD']),
    ]);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/infobip", [
        'base_url' => 'abc123.api-us.infobip.com/', 'api_key' => 'clave-de-infobip-0123456789abcdef', 'from' => 'TIENDA',
    ])->assertCreated();

    $account = ChannelAccount::withoutWorkspaceScope()->where('provider', 'infobip')->sole();
    expect($account->credential('base_url'))->toBe('https://abc123.api-us.infobip.com')
        ->and($res->json('data.sms_balance.amount'))->toEqualWithDelta(5.5, 0.0001);
    // La región no abre la puerta a otros hosts, puertos, rutas ni http.
    foreach (['https://abc123.api-us.infobip.com.evil.test', 'https://abc123.api-.infobip.com', 'https://abc123.api-us.infobip.com:8443',
        'http://abc123.api-us.infobip.com', 'https://abc123.api-us.infobip.com/sms/3/messages', 'https://abc123.apius.infobip.com'] as $bad) {
        expect(InfobipApi::normalizeBaseUrl($bad))->toBeNull();
    }
});

it('Infobip: si se perdió la respuesta del envío, el reintento pregunta al registro de Infobip y no lo manda dos veces', function () {
    $account = smspInfobip($this);
    // Una respuesta por llamada: si saliera otro envío, la secuencia vacía rompería la prueba.
    Http::fake(['abc123.api.infobip.com/*' => Http::sequence()
        ->pushFailedConnection()
        ->push(['results' => [['messageId' => 'msg_01ABC', 'to' => '573001234567', 'status' => ['groupName' => 'PENDING', 'name' => 'PENDING_ENROUTE']]]])]);

    $first = (new InfobipSmsDriver)->send($account, smspOut());
    $second = (new InfobipSmsDriver)->send($account, smspOut());

    expect($first->ok)->toBeFalse()->and($first->retryable)->toBeTrue()->and($first->errorCode)->toBe('connection')
        ->and($second->ok)->toBeTrue()->and($second->providerMessageId)->toBe('msg_01ABC');
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'GET' && str_starts_with($r->url(), 'https://abc123.api.infobip.com/sms/3/logs?')
        && str_contains($r->url(), 'messageId=msg_01ABC') && $r->header('Authorization') === ['App clave-de-infobip-0123456789abcdef']);
});

it('Infobip: si el registro no lo tiene (o la clave no puede leerlo), el reintento sí lo manda', function () {
    $account = smspInfobip($this);
    Http::fake(['abc123.api.infobip.com/*' => Http::sequence()
        ->pushFailedConnection()
        ->push(['results' => []])
        ->push(smspInfobipAccepted())
        ->pushFailedConnection()
        ->push(['errorCode' => 'E403', 'description' => 'Forbidden'], 403)
        ->push(smspInfobipAccepted())]);

    (new InfobipSmsDriver)->send($account, smspOut());
    $notFound = (new InfobipSmsDriver)->send($account, smspOut());
    (new InfobipSmsDriver)->send($account, smspOut());
    $noScope = (new InfobipSmsDriver)->send($account, smspOut());

    expect($notFound->ok)->toBeTrue()->and($noScope->ok)->toBeTrue();
    // Un envío que respondió ya no pregunta en el siguiente intento.
    $logs = collect(Http::recorded())->filter(fn (array $pair) => str_contains($pair[0]->url(), '/sms/3/logs'))->count();
    expect($logs)->toBe(2);
});

it('Infobip: el reporte que llega antes que la respuesta del envío encuentra el mensaje y la respuesta no lo pisa', function () {
    $account = smspInfobip($this);
    Http::fake(['abc123.api.infobip.com/*' => function (HttpRequest $r) use ($account) {
        $id = (string) $r['messages'][0]['destinations'][0]['messageId'];
        // Infobip lo entregó y avisó mientras el hub esperaba la respuesta del envío.
        $batch = new WebhookBatch;
        $batch->statuses[] = ['account' => $account->external_id, 'update' => new StatusUpdate($id, 'delivered', CarbonImmutable::now())];
        app(WebhookProcessor::class)->apply($batch, ['infobip'], $account);

        return Http::response(smspInfobipAccepted($id));
    }]);

    app(CurrentWorkspace::class)->run($this->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $this->contact->id, Channel::Sms, MessageKind::Transactional, 'flow', sourceId: 'fl_01', context: ['text' => 'Tu pedido va en camino'],
    )));

    $message = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->sole());
    expect($message->status)->toBe('delivered')->and($message->provider_message_id)->toBe($message->publicId())
        ->and($message->sent_at)->not->toBeNull()->and($message->delivered_at)->not->toBeNull();
    $events = array_column($this->chRows($this->ws, "SELECT event FROM events WHERE workspace_id = {workspace_id:UInt32} AND event LIKE 'message.%' ORDER BY event"), 'event');
    expect($events)->toBe(['message.delivered', 'message.queued', 'message.sent']);
});

it('Infobip: entregado mientras el SMS esperaba su reintento lo da por enviado y el reintento ya no sale', function () {
    Queue::fake();
    $account = smspInfobip($this);
    Http::fake(['abc123.api.infobip.com/*' => Http::sequence()->pushFailedConnection()]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $this->contact->id, Channel::Sms, MessageKind::Transactional, 'flow', sourceId: 'fl_01', context: ['text' => 'Tu pedido va en camino'],
    )));
    $message = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->sole());
    $run = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => app()->call([new SendMessageJob($this->ws->id, (string) $message->id), 'handle']));

    $run();
    expect(smspFresh($message)->status)->toBe('queued')->and(smspFresh($message)->provider_message_id)->toBe($message->publicId());

    $this->postJson('/webhooks/infobip/'.$account->publicId().'/'.WebhookUrlToken::for($account), ['results' => [[
        'messageId' => $message->publicId(), 'doneAt' => '2026-11-17T15:00:05.000+0000',
        'status' => ['groupId' => 3, 'groupName' => 'DELIVERED', 'id' => 5, 'name' => 'DELIVERED_TO_HANDSET'],
    ]]])->assertOk();
    $run();

    $fresh = smspFresh($message);
    expect($fresh->status)->toBe('delivered')->and($fresh->sent_at)->not->toBeNull()
        ->and(collect(Http::recorded())->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/sms/3/messages'))->count())->toBeLessThanOrEqual(1);
});

it('BulkGate: cada envío lleva el ID del mensaje como Idempotency-Key y «todavía en curso» (409) se reintenta con la misma', function () {
    $account = smspBulkGate($this);
    Http::fake(['portal.bulkgate.com/*' => Http::sequence()
        ->push(['type' => BulkGateApi::IN_PROGRESS, 'code' => 409, 'error' => 'Request is in progress', 'detail' => null], 409)
        ->push(smspBulkGateAccepted('idx-1'))]);

    $first = (new BulkGateSmsDriver)->send($account, smspOut());
    $second = (new BulkGateSmsDriver)->send($account, smspOut());

    expect($first->ok)->toBeFalse()->and($first->retryable)->toBeTrue()->and($first->errorCode)->toBe(BulkGateApi::IN_PROGRESS)
        ->and((string) $first->error)->toContain('misma clave')
        ->and($second->ok)->toBeTrue()->and($second->providerMessageId)->toBe('idx-1');
    $keys = collect(Http::recorded())->map(fn (array $pair) => $pair[0]->header(BulkGateApi::IDEMPOTENCY_HEADER))->values()->all();
    expect($keys)->toBe([['msg_01ABC'], ['msg_01ABC']]);
});

it('BulkGate: la consulta del crédito no lleva Idempotency-Key (devolvería un saldo guardado)', function () {
    Http::fake(['portal.bulkgate.com/*' => Http::response(['data' => ['credit' => 10, 'currency' => 'credits']])]);
    BulkGateApi::post(BulkGateApi::INFO_PATH, BulkGateApi::credentials('39238', str_repeat('t', 50)));
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), BulkGateApi::INFO_PATH) && ! $r->hasHeader(BulkGateApi::IDEMPOTENCY_HEADER));
});

it('BulkGate: un SMS retenido por el límite diario de la API (:dataset) no cuenta como enviado ni se reintenta', function (string $state, string $words) {
    $account = smspBulkGate($this);
    Http::fake(['portal.bulkgate.com/*' => Http::response(['data' => ['response' => [
        ['status' => $state, 'message_id' => 'idx-9', 'part_id' => ['idx-9'], 'number' => '573001234567', 'channel' => 'sms'],
    ]]])]);

    $result = (new BulkGateSmsDriver)->send($account, smspOut());

    expect($result->ok)->toBeFalse()->and($result->retryable)->toBeFalse()->and($result->retryAt)->toBeNull()
        ->and($result->errorCode)->toBe(BulkGateSmsDriver::OVER_LIMIT_CODE)
        ->and((string) $result->error)->toContain($words)->toContain('«API limits»');
})->with([
    'en su bandeja de salida' => ['paused_in_outbox', 'bandeja de salida'],
    'para mañana' => ['scheduled_to_next_day', 'para mañana'],
]);

it('BulkGate: la misma respuesta con su hora de recibido (smsdetails) entra una vez aunque se repita minutos después; otra hora es otra', function () {
    $account = smspBulkGate($this);
    Http::fake();
    $base = '/webhooks/bulkgate/'.$account->publicId().'/'.WebhookUrlToken::for($account).'?';
    $reply = ['status' => 10, 'from' => '573001234567', 'to' => '447700900000', 'message' => '¿Tienen envío a Manizales?', 'channel' => 'sms',
        'smsdetails' => 'SMPP; 2026-11-17 16:00:05'];

    $this->get($base.http_build_query($reply))->assertOk();
    $this->travel(3)->minutes();
    $this->get($base.http_build_query($reply))->assertOk();
    $this->get($base.http_build_query(['smsdetails' => 'SMPP; 2026-11-17 16:09:40'] + $reply))->assertOk();

    expect(Message::withoutWorkspaceScope()->where('provider', 'bulkgate')->where('direction', 'in')->count())->toBe(2);
});

it('BulkGate: sin smsdetails (avisos en lote), el mismo número y texto dentro de dos minutos es el mismo aviso aunque cambie el minuto', function () {
    $account = smspBulkGate($this);
    Http::fake();
    $url = '/webhooks/bulkgate/'.$account->publicId().'/'.WebhookUrlToken::for($account);
    $bulk = [['status' => 10, 'from' => '573001234567', 'to' => '447700900000', 'message' => 'Hola, ¿siguen abiertos?', 'channel' => 'sms']];
    $count = fn () => Message::withoutWorkspaceScope()->where('provider', 'bulkgate')->where('direction', 'in')->count();

    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:50', 'America/Bogota'));
    $this->postJson($url, $bulk)->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:01:20', 'America/Bogota'));
    $this->postJson($url, $bulk)->assertOk();
    expect($count())->toBe(1);

    // Pasado ese rato, el mismo texto es otra respuesta.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:01:20', 'America/Bogota')->addSeconds(BulkGateSmsDriver::INBOUND_REPEAT_SECONDS + 1));
    $this->postJson($url, $bulk)->assertOk();
    expect($count())->toBe(2);
});

it('Infobip: al regenerar la URL, la de antes sirve 48 horas solo para los reportes de lo ya enviado', function () {
    $account = smspInfobip($this);
    $first = smspSent($this, $account, 'msg_01AAA');
    $second = smspSent($this, $account, 'msg_01BBB');
    $old = WebhookUrlToken::for($account);
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/webhook-token")->assertOk();
    $new = basename((string) $res->json('webhook.url'));
    $base = '/webhooks/infobip/'.$account->publicId().'/';
    $report = fn (string $id) => ['results' => [['messageId' => $id, 'doneAt' => '2026-11-17T15:00:05.000+0000',
        'status' => ['groupId' => 3, 'groupName' => 'DELIVERED', 'id' => 5, 'name' => 'DELIVERED_TO_HANDSET']]]];
    $inbound = ['results' => [['messageId' => 'ib-mo-9', 'from' => '573001234567', 'to' => '447491163443', 'text' => 'Hola', 'cleanText' => 'Hola',
        'receivedAt' => '2026-11-17T15:00:00.000+0000', 'smsCount' => 1]], 'messageCount' => 1, 'pendingMessageCount' => 0];

    expect($new)->not->toBe($old);
    $this->postJson($base.$old, $report('msg_01AAA'))->assertOk();
    // Un entrante por la URL vieja no entra: las respuestas llegan por la nueva.
    $this->postJson($base.$old, $inbound)->assertOk();
    expect(smspFresh($first)->status)->toBe('delivered')
        ->and(Message::withoutWorkspaceScope()->where('provider', 'infobip')->where('direction', 'in')->exists())->toBeFalse();

    $this->travel(WebhookUrlToken::PREVIOUS_HOURS + 1)->hours();
    $this->postJson($base.$old, $report('msg_01BBB'))->assertUnauthorized();
    expect(smspFresh($second)->status)->toBe('sent');
    $this->postJson($base.$new, $report('msg_01BBB'))->assertOk();
    expect(smspFresh($second)->status)->toBe('delivered');
});
