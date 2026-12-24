<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Http\Webhooks\ImaginaWhatsWebhookController;
use App\Domain\Messaging\Jobs\SyncImaginaWhatsReplies;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Imagina Whats (M07, cumplimiento.md §5.2): conexión con la clave de API, webhook firmado, envío de texto con
 * idempotencia, estados, entrantes, bajas y los límites del WhatsApp no oficial. Todo con Http::fake.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test']);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->iw = new ArrayObject(['abilities' => ['account.view', 'wa.send', 'wa.read', 'wa.accounts.view', 'webhooks.view', 'webhooks.manage'],
        'numbers' => [['id' => 7, 'phone' => '+573105550000', 'label' => 'Ventas', 'status' => 'connected', 'is_enabled' => true],
            ['id' => 8, 'phone' => '+573105551111', 'display_name' => 'Soporte', 'status' => 'logged_out', 'is_enabled' => true]],
        'webhooks' => [], 'send' => null]);
    $iw = $this->iw;
    Http::fake(['whats.test/*' => function (HttpRequest $r) use ($iw) {
        $path = parse_url($r->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/api/v1/me' && isset($iw['me_error']) => $iw['me_error'],
            $path === '/api/v1/me' => Http::response(['data' => ['workspace' => ['name' => 'Clínica en Imagina Whats'], 'credits' => ['balance' => 120], 'token' => ['abilities' => $iw['abilities']]]]),
            $path === '/api/v1/whatsapp/accounts' => Http::response(['data' => $iw['numbers'], 'meta' => ['next_cursor' => null]]),
            $path === '/api/v1/whatsapp/accounts/7' => Http::response(['data' => $iw['numbers'][0]]),
            $path === '/api/v1/webhooks' && $r->method() === 'GET' => $iw['list'] ?? Http::response(['data' => $iw['webhooks']]),
            $path === '/api/v1/webhooks' && $r->method() === 'POST' => $iw['create'] ?? Http::response(['data' => ['id' => 31, 'secret' => 'sec-nuevo', 'url' => $r['url'], 'events' => $r['events']]], 201),
            preg_match('#^/api/v1/webhooks/(\d+)/rotate-secret$#', (string) $path, $m) === 1 => ($iw['rotate'] ?? [])[(int) $m[1]] ?? Http::response(['data' => ['id' => (int) $m[1], 'secret' => 'sec-rotado']]),
            preg_match('#^/api/v1/webhooks/(\d+)#', (string) $path, $m) === 1 => Http::response($r->method() === 'DELETE' ? null : ['data' => ['id' => (int) $m[1]]], $r->method() === 'DELETE' ? 204 : 200),
            $path === '/api/v1/messages/whatsapp' => $iw['send'] ?? Http::response(['data' => ['id' => 501, 'status' => 'queued', 'reference' => $r['reference']]], 202),
            $path === '/api/v1/messages' => $iw['messages_error'] ?? Http::response(['data' => $iw['messages'] ?? [], 'meta' => ['next_cursor' => null]]),
            default => Http::response(['error' => ['code' => 'not_found', 'message' => 'No existe']], 404),
        };
    }]);
});

function iwRequests(string $path = '', ?string $method = null): array
{
    return array_values(array_map(fn (array $pair) => $pair[0], Http::recorded(fn (HttpRequest $r) => parse_url($r->url(), PHP_URL_PATH) === '/api/v1'.$path && ($method === null || $r->method() === $method))->all()));
}

/** Una cuenta de Imagina Whats ya conectada (con su webhook). */
function iwAccount($test, string $status = 'active'): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => $status,
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw'],
    ]));
}

function iwPost($test, ChannelAccount $account, array $envelope, ?string $secret = 'sec-iw', ?string $delivery = null)
{
    $body = json_encode($envelope + ['id' => $delivery ?? (string) Str::uuid(), 'sent_at' => now()->toIso8601String()]);

    return $test->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_WEBHOOK_SIGNATURE' => $secret !== null ? ImaginaWhatsSignature::sign($body, $secret) : null,
        'HTTP_X_WEBHOOK_DELIVERY_ID' => $delivery,
    ]), $body);
}

function iwSend($test, ChannelAccount $account, MessageKind $kind = MessageKind::Utility, array $context = ['text' => 'Tu cita es mañana a las 9:00.']): DispatchResult
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $test->ws->id, $test->contact->id, Channel::WhatsApp, $kind, 'system', channelAccountId: $account->id, context: $context,
    )));
}

it('revisa la clave: los permisos que faltan y los números con su estado, sin guardar nada', function () {
    $this->iw['abilities'] = ['account.view', 'wa.send', 'wa.accounts.view'];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['api_key' => 'iw-clave-de-prueba'])->assertOk();
    expect($res->json('data.workspace'))->toBe('Clínica en Imagina Whats')
        ->and($res->json('data.missing'))->toBe(['wa.read', 'webhooks.view', 'webhooks.manage'])
        ->and($res->json('data.numbers.0'))->toMatchArray(['id' => 7, 'phone' => '+573105550000', 'name' => 'Ventas', 'status' => 'connected'])
        ->and($res->json('data.numbers.1'))->toMatchArray(['id' => 8, 'name' => 'Soporte', 'status' => 'logged_out']);
    expect(iwRequests('/me')[0]->header('Authorization')[0])->toBe('Bearer iw-clave-de-prueba');
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->where('provider', 'imagina_whats')->count()))->toBe(0);

    // Una clave revocada se explica en palabras.
    $this->iw['me_error'] = Http::response(['error' => ['code' => 'unauthenticated', 'message' => 'Unauthenticated.']], 401);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['api_key' => 'iw-clave-vieja-x'])
        ->assertUnprocessable()->assertJsonPath('errors.api_key.0', fn (string $m) => str_contains($m, 'no es válida'));
});

it('solo el dueño la conecta, aceptando el riesgo, con un número conectado; registra el webhook firmado sin devolver secretos', function () {
    $body = ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => 7];
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin)->postJson("{$this->api}/channels/whatsapp/imagina-whats", $body + ['accept_risk' => true])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", $body)->assertUnprocessable()->assertJsonValidationErrors('accept_risk');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", ['wa_account_id' => 8] + $body + ['accept_risk' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('wa_account_id');

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", $body + ['accept_risk' => true])->assertCreated();
    expect($res->json('data'))->toMatchArray(['provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active', 'is_default' => false, 'last_error' => null])
        ->and($res->json('data.caps'))->toBe(['hourly' => 30, 'daily' => 200])
        ->and($res->json('webhook_problem'))->toBeNull()
        ->and(json_encode($res->json()))->not->toContain('sec-nuevo')->not->toContain('iw-clave-de-prueba');
    $account = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->where('provider', 'imagina_whats')->sole());
    expect($account->external_id)->toBe('7')->and($account->identity)->toBe('+573105550000')
        ->and($account->credential('webhook_secret'))->toBe('sec-nuevo')->and($account->credential('webhook_id'))->toBe('31')
        ->and($account->risk_accepted_at)->not->toBeNull();
    $created = iwRequests('/webhooks', 'POST')[0];
    expect($created['url'])->toBe('https://go.test/webhooks/imagina-whats/'.$account->publicId())
        ->and($created['events'])->toContain('wa.message.received', 'wa.message.delivered', 'contact.unsubscribed')
        ->and($created->header('Idempotency-Key')[0])->toStartWith('igr-webhook-')
        ->and(iwRequests('/webhooks/31/test', 'POST'))->toHaveCount(1)
        ->and(DB::table('audit_logs')->where('action', 'channel.imagina_whats_risk_accepted')->exists())->toBeTrue();

    // Conectar otra vez el mismo número: la misma cuenta y el mismo webhook, con un secreto nuevo.
    $this->iw['webhooks'] = [['id' => 31, 'url' => 'https://go.test/webhooks/imagina-whats/'.$account->publicId(), 'is_active' => true]];
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", $body + ['accept_risk' => true])->assertCreated();
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->where('provider', 'imagina_whats')->count()))->toBe(1)
        ->and($account->refresh()->credential('webhook_secret'))->toBe('sec-rotado')
        ->and(iwRequests('/webhooks', 'POST'))->toHaveCount(1);
});

it('desconectar y volver a conectar el mismo número es la misma cuenta; otro teléfono con ese ID es una nueva (0.77.0)', function () {
    $connect = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => 7, 'accept_risk' => true])->assertCreated()->json('data.id');
    $id = $connect();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$id}")->assertOk();
    expect($connect())->toBe($id);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$id}")->assertOk();
    $this->iw['numbers'] = [['phone' => '+573109998888'] + $this->iw['numbers'][0]];
    expect($connect())->not->toBe($id);
});

it('envía texto con el número elegido, referencia e Idempotency-Key estables; la plantilla va compuesta y el marketing nunca', function () {
    $account = iwAccount($this);
    expect(iwSend($this, $account)->status)->toBe(DispatchResult::QUEUED);
    $sent = iwRequests('/messages/whatsapp');
    $message = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('provider', 'imagina_whats')->sole());
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->data())->toBe(['type' => 'text', 'to' => '+573001234567', 'body' => 'Tu cita es mañana a las 9:00.', 'wa_account_id' => 7, 'reference' => $message->publicId()])
        ->and($sent[0]->header('Idempotency-Key')[0])->toBe('igr-'.$message->publicId())
        ->and($message->status)->toBe('sent')->and($message->provider_message_id)->toBe('501')->and((float) $message->cost_estimated)->toBe(0.0);

    // Marketing por la conexión no oficial: nunca.
    expect(iwSend($this, $account, MessageKind::Marketing)->reason)->toBe('unofficial_marketing');
});

it('«no tiene WhatsApp» falla sin reintentar; el tope diario de calentamiento aplaza hasta mañana', function () {
    $account = iwAccount($this);
    $this->iw['send'] = Http::response(['error' => ['code' => 'not_on_whatsapp', 'message' => 'Not on WhatsApp']], 422);
    iwSend($this, $account);
    $failed = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('provider', 'imagina_whats')->sole());
    expect($failed->status)->toBe('failed')->and($failed->error_code)->toBe('not_on_whatsapp')->and($failed->failed_reason)->toBe('Ese número no tiene WhatsApp.')
        ->and(iwRequests('/messages/whatsapp'))->toHaveCount(1);

    $failed->delete();
    Redis::connection()->del('ws:'.$this->ws->id.':send:'.$account->id); // una por segundo por cuenta: la prueba no espera
    $this->iw['send'] = Http::response(['error' => ['code' => 'rate_limited', 'message' => 'Warm-up', 'details' => ['reason' => 'wa_warmup_cap_reached', 'reset_at' => '2026-11-18T00:00:00-05:00']]], 429, ['Retry-After' => '50400']);
    iwSend($this, $account, context: ['text' => 'Recordatorio']);
    $deferred = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('provider', 'imagina_whats')->sole());
    expect($deferred->status)->toBe('deferred')->and($deferred->policy_reason)->toBe('provider_cap')
        ->and($deferred->deferred_until->toIso8601String())->toBe(CarbonImmutable::parse('2026-11-18T05:00:00Z')->toIso8601String());
});

it('el webhook exige la firma, aplica entrantes y estados una sola vez y responde 410 si la cuenta ya no está', function () {
    $account = iwAccount($this);
    $inbound = ['event' => 'wa.message.received', 'payload' => ['id' => 9001, 'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000',
        'body' => 'Hola, ¿tienen cita el jueves?', 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => '2026-11-17T09:58:00-05:00']];
    iwPost($this, $account, $inbound, 'otro-secreto')->assertStatus(401);
    iwPost($this, $account, $inbound, null)->assertStatus(401);
    iwPost($this, $account, $inbound, delivery: 'd-1')->assertOk();
    iwPost($this, $account, $inbound, delivery: 'd-1')->assertOk(); // el reintento de la misma entrega no repite nada
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $in = Message::query()->where('provider', 'imagina_whats')->where('direction', 'in')->get();
        expect($in)->toHaveCount(1)->and($in[0]->contact_id)->toBe($this->contact->id)->and($in[0]->provider_message_id)->toBe('9001')
            ->and(Conversation::query()->where('contact_id', $this->contact->id)->whereNotNull('window_expires_at')->exists())->toBeTrue();
    });

    // Un grupo no es una persona: no entra.
    iwPost($this, $account, ['event' => 'wa.message.received', 'payload' => ['id' => 9002, 'direction' => 'in', 'from' => '120363-555@g.us', 'body' => 'Hola grupo']])->assertOk();

    // Estados del saliente: solo avanzan.
    iwSend($this, $account);
    iwPost($this, $account, ['event' => 'wa.message.read', 'payload' => ['id' => 501, 'direction' => 'out', 'status' => 'read', 'read_at' => '2026-11-17T10:05:00-05:00']])->assertOk();
    iwPost($this, $account, ['event' => 'wa.message.delivered', 'payload' => ['id' => 501, 'direction' => 'out', 'status' => 'delivered', 'delivered_at' => '2026-11-17T10:01:00-05:00']])->assertOk();
    $out = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('provider', 'imagina_whats')->where('direction', 'out')->sole());
    expect($out->status)->toBe('read')->and($out->read_at)->not->toBeNull()->and($out->delivered_at)->not->toBeNull()
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('provider', 'imagina_whats')->where('direction', 'in')->count()))->toBe(1);

    iwPost($this, $account, ['event' => 'webhook.test', 'payload' => ['webhook_id' => 31, 'message' => 'Prueba']])->assertOk();
    $account->forceFill(['status' => 'disconnected'])->save();
    iwPost($this, $account, $inbound)->assertStatus(410);
    $this->call('POST', '/webhooks/imagina-whats/cha_01NOEXISTE000000000000000', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(410);
});

it('una entrega se reconoce por lo que va firmado, no por la cabecera que la acompaña (0.42.0)', function () {
    $account = iwAccount($this);
    $inbound = ['event' => 'wa.message.received', 'payload' => ['id' => 9100, 'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000',
        'body' => 'Hola', 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => '2026-11-17T09:58:00-05:00']];
    $body = json_encode($inbound + ['id' => 'entrega-1', 'sent_at' => now()->toIso8601String()]);
    $post = fn (string $header) => $this->call('POST', '/webhooks/imagina-whats/'.$account->publicId(), [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw'), 'HTTP_X_WEBHOOK_DELIVERY_ID' => $header,
    ], $body);

    $post('cabecera-a')->assertOk();
    expect(Cache::has('igr:iw:delivery:'.$account->id.':entrega-1'))->toBeTrue()
        ->and(Cache::has('igr:iw:delivery:'.$account->id.':cabecera-a'))->toBeFalse();
    // Repetir el mismo cuerpo firmado con otra cabecera no lo procesa otra vez (sin el mensaje guardado, se vería).
    $in = fn (string $op) => app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('provider', 'imagina_whats')->where('provider_message_id', '9100')->{$op}());
    expect($in('count'))->toBe(1);
    $in('delete');
    $post('cabecera-b')->assertOk();
    expect($in('count'))->toBe(0);

    // Sin `id` en el cuerpo, la entrega es el cuerpo entero.
    expect(ImaginaWhatsWebhookController::deliveryKey(5, null, '{"a":1}'))->toBe('igr:iw:delivery:5:b:'.hash('sha256', '{"a":1}'))
        ->and(ImaginaWhatsWebhookController::deliveryKey(5, '', '{"a":1}'))->toBe(ImaginaWhatsWebhookController::deliveryKey(5, null, '{"a":1}'))
        ->and(ImaginaWhatsWebhookController::deliveryKey(5, 'x', '{"a":1}'))->toBe('igr:iw:delivery:5:x');
});

it('una baja en Imagina Whats revoca el marketing de WhatsApp del contacto con ese número', function () {
    $account = iwAccount($this);
    iwCustomerSays($this, $account, 400, 'Hola', now()->toIso8601String());
    iwPost($this, $account, ['event' => 'contact.unsubscribed', 'payload' => ['id' => 44, 'phone' => '+573001234567']])->assertOk();
    app(CurrentWorkspace::class)->run($this->ws, function () {
        expect(ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->value('status'))->toBe('revoked')
            ->and(ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'email')->value('status'))->toBe('granted');
    });
});

it('una baja de Imagina Whats no toca a otro negocio del mismo Imagina Whats: solo cuenta donde ya hablaron, o si hay un solo número', function () {
    $status = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->value('status'));
    $account = iwAccount($this);
    $leave = ['event' => 'contact.unsubscribed', 'payload' => ['id' => 44, 'phone' => '+573001234567']];
    // Dos números en ese Imagina Whats y nadie ha hablado con esta persona por esta conexión: la baja es del otro negocio.
    iwPost($this, $account, $leave)->assertOk();
    expect($status())->toBe('granted');

    // Con un solo número no hay duda de quién es la baja.
    cache()->flush();
    $this->iw['numbers'] = [$this->iw['numbers'][0]];
    iwPost($this, $account, $leave)->assertOk();
    expect($status())->toBe('revoked');
});

it('descarta un mensaje que era para otro número del mismo Imagina Whats y deja pasar el que no dice para quién era', function () {
    $account = iwAccount($this);
    $in = fn (int $id, array $extra) => iwPost($this, $account, ['event' => 'wa.message.received', 'payload' => $extra + ['id' => $id, 'channel' => 'wa', 'direction' => 'in',
        'from' => '+573009998877', 'body' => 'Hola', 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => now()->toIso8601String()]])->assertOk();
    $count = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('direction', 'in')->count());

    $in(410, ['to' => '+573105551111']); // el de Soporte, que es de otra conexión
    expect($count())->toBe(0);
    $in(411, ['to' => '+573105550000']);
    $in(412, []);
    expect($count())->toBe(2);

    // Si lo vincularon con otro celular, el número de hoy es el que vale.
    cache()->flush();
    $this->iw['numbers'] = [['phone' => '+573107770000'] + $this->iw['numbers'][0]];
    $in(413, ['to' => '+573107770000']);
    expect($count())->toBe(3)->and($account->refresh()->identity)->toBe('+573107770000');
});

it('«Comprobar» lee el estado del número y desconectar borra el webhook en Imagina Whats', function () {
    $account = iwAccount($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    $this->iw['numbers'] = [['id' => 7, 'phone' => '+573105550000', 'status' => 'banned', 'is_enabled' => true]];
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()
        ->assertJsonPath('data.last_error', 'WhatsApp bloqueó este número en Imagina Whats.');

    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$account->publicId()}")->assertOk();
    expect(iwRequests('/webhooks/31', 'DELETE'))->toHaveCount(1)
        ->and($account->refresh()->status)->toBe('disconnected')->and($account->credential('api_key'))->toBeNull();
});

/** Una cuenta conectada a la que le quedó sin registrar el aviso de mensajes entrantes (0.43.1). */
function iwAccountWithoutWebhook($test): ChannelAccount
{
    $account = iwAccount($test);
    $account->config = array_diff_key($account->config, ['webhook_id' => true, 'webhook_secret' => true]);
    $account->forceFill(['last_error' => 'Imagina Whats no devolvió el webhook ni su secreto.'])->save();

    return $account->refresh();
}

it('«Comprobar conexión» y «Volver a intentar» registran otra vez el aviso de mensajes entrantes (0.43.1)', function () {
    $account = iwAccountWithoutWebhook($this);
    $rows = collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data'))->keyBy('id');
    expect($rows[$account->publicId()]['webhook_ready'])->toBeFalse()
        ->and($rows[$this->email->publicId()]['webhook_ready'])->toBeNull()
        ->and($rows[$this->wa->publicId()]['webhook_ready'])->toBeNull();

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk();
    expect($res->json('data.last_error'))->toBeNull()->and($res->json('data.webhook_ready'))->toBeTrue()
        ->and($account->refresh()->credential('webhook_id'))->toBe('31')->and($account->credential('webhook_secret'))->toBe('sec-nuevo')
        ->and(iwRequests('/webhooks/31/test', 'POST'))->toHaveCount(1)
        ->and(json_encode($res->json()))->not->toContain('sec-nuevo');

    // Con el webhook ya guardado, revisar le pone un secreto nuevo que el hub sí conoce (el de antes pudo perderse).
    $this->iw['webhooks'] = [['id' => 31, 'url' => 'https://go.test/webhooks/imagina-whats/'.$account->publicId(), 'is_active' => false]];
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    expect($account->refresh()->credential('webhook_secret'))->toBe('sec-rotado')
        ->and(iwRequests('/webhooks/31/toggle', 'POST'))->toHaveCount(1)
        ->and(iwRequests('/webhooks', 'POST'))->toHaveCount(1);

});

it('si no se puede crear solo, el webhook se conecta a mano con el secreto de Imagina Whats y revisar no lo toca (0.43.1)', function () {
    $account = iwAccountWithoutWebhook($this);
    $url = "{$this->api}/channels/{$account->publicId()}/imagina-whats-webhook";
    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data'))->firstWhere('id', $account->publicId());
    expect($row['webhook_url'])->toBe('https://go.test/webhooks/imagina-whats/'.$account->publicId())
        ->and($row['webhook_events'])->toBe(config('igr-messaging.imagina_whats.events'))
        ->and($row['webhook_manual'])->toBeFalse()
        ->and($row['webhook_seen_at'])->toBeNull();

    // Solo quien maneja los mensajes, con un secreto de verdad y en una cuenta de Imagina Whats.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson($url, ['secret' => 'whsec_manual_123'])->assertForbidden();
    $this->actingAs($this->owner)->postJson($url, ['secret' => 'corto'])->assertUnprocessable()->assertJsonValidationErrors('secret');
    $this->actingAs($this->owner)->postJson($url, ['secret' => 'con espacios dentro'])->assertUnprocessable()->assertJsonValidationErrors('secret');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->wa->publicId()}/imagina-whats-webhook", ['secret' => 'whsec_manual_123'])->assertNotFound();

    $res = $this->actingAs($this->owner)->postJson($url, ['secret' => '  whsec_manual_123 '])->assertOk();
    expect($res->json('data.webhook_ready'))->toBeTrue()->and($res->json('data.webhook_manual'))->toBeTrue()
        ->and($res->json('data.last_error'))->toBeNull()
        ->and(json_encode($res->json()))->not->toContain('whsec_manual_123')
        ->and($account->refresh()->credential('webhook_secret'))->toBe('whsec_manual_123')
        ->and(DB::table('audit_logs')->where('action', 'channel.imagina_whats_webhook_manual')->count())->toBe(1);

    // Los avisos firmados con ese secreto entran, y la tarjeta dice cuándo llegó el último.
    iwPost($this, $account, ['event' => 'webhook.test', 'payload' => ['webhook_id' => 77, 'message' => 'Prueba']], 'whsec_manual_123')->assertOk();
    iwPost($this, $account, ['event' => 'webhook.test', 'payload' => []], 'otro-secreto')->assertUnauthorized();
    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data'))->firstWhere('id', $account->publicId());
    expect($row['webhook_seen_at'])->toBe(now()->toIso8601String());

    // Revisar comprueba el número, pero no rota ni borra un webhook que el dueño creó a mano.
    $this->iw['webhooks'] = [['id' => 77, 'url' => 'https://go.test/webhooks/imagina-whats/'.$account->publicId(), 'is_active' => true]];
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    expect(iwRequests('/webhooks', 'GET'))->toHaveCount(0)
        ->and(iwRequests('/webhooks/77/rotate-secret', 'POST'))->toHaveCount(0)
        ->and($account->refresh()->credential('webhook_secret'))->toBe('whsec_manual_123');

    // Al desconectar no hay ID nuestro que borrar: el hub responde 410 y Imagina Whats lo apaga.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$account->publicId()}")->assertOk();
    expect(collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'DELETE')->count())->toBe(0);
    iwPost($this, $account->refresh(), ['event' => 'webhook.test', 'payload' => []], 'whsec_manual_123')->assertStatus(410);
});

it('el último aviso se anota como mucho una vez por minuto y por cuenta (0.43.1)', function () {
    $account = iwAccount($this);
    iwPost($this, $account, ['event' => 'webhook.test', 'payload' => []])->assertOk();
    $first = now()->toIso8601String();
    $this->travel(20)->seconds();
    iwPost($this, $account, ['event' => 'webhook.test', 'payload' => []])->assertOk();
    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data'))->firstWhere('id', $account->publicId());
    expect($row['webhook_seen_at'])->toBe($first);

    $this->travel(2)->minutes();
    iwPost($this, $account, ['event' => 'webhook.test', 'payload' => []])->assertOk();
    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data'))->firstWhere('id', $account->publicId());
    expect($row['webhook_seen_at'])->toBe(now()->toIso8601String());
});

it('el secreto del webhook se lee aunque Imagina Whats no lo envuelva igual (0.43.1)', function () {
    $account = iwAccountWithoutWebhook($this);
    $this->iw['create'] = Http::response(['data' => ['webhook' => ['id' => 44, 'url' => 'x', 'is_active' => true], 'secret' => 'sec-anidado']], 201);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    expect($account->refresh()->credential('webhook_id'))->toBe('44')->and($account->credential('webhook_secret'))->toBe('sec-anidado');

    // Rotar puede responder el secreto suelto, sin `data`.
    $this->iw['webhooks'] = [['id' => 44, 'url' => 'https://go.test/webhooks/imagina-whats/'.$account->publicId(), 'is_active' => true]];
    $this->iw['rotate'] = [44 => Http::response(['secret' => 'sec-suelto'])];
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    expect($account->refresh()->credential('webhook_secret'))->toBe('sec-suelto')->and(iwRequests('/webhooks/44', 'DELETE'))->toBe([]);
});

it('si rotar no devuelve el secreto, borra ese webhook y los repetidos y crea uno nuevo; el log no lleva valores (0.43.1)', function () {
    Log::spy();
    $account = iwAccount($this);
    $url = 'https://go.test/webhooks/imagina-whats/'.$account->publicId();
    $this->iw['webhooks'] = [['id' => 31, 'url' => $url, 'is_active' => true], ['id' => 32, 'url' => $url.'/', 'is_active' => false], ['id' => 50, 'url' => 'https://otra.test/hook', 'is_active' => true]];
    $this->iw['rotate'] = [31 => Http::response(['data' => ['id' => 31, 'name' => 'Imagina Growth']])];
    $this->iw['create'] = Http::response(['data' => ['id' => 33, 'secret' => 'sec-otro']], 201);

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    expect($account->refresh()->credential('webhook_id'))->toBe('33')->and($account->credential('webhook_secret'))->toBe('sec-otro')
        ->and(iwRequests('/webhooks/31', 'DELETE'))->toHaveCount(1)->and(iwRequests('/webhooks/32', 'DELETE'))->toHaveCount(1)
        ->and(iwRequests('/webhooks/50', 'DELETE'))->toBe([]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $event, array $ctx) => $event === 'igr.imagina_whats.webhook_reply'
        && $ctx['step'] === 'rotate' && $ctx['status'] === 200 && $ctx['keys'] === ['data', 'data.id', 'data.name'] && ! str_contains(json_encode($ctx), 'Imagina Growth'))->once();
});

it('cada acción sobre el webhook lleva su propia Idempotency-Key: rotar dos webhooks o revisar dos veces no repite la clave (revisión 2026-12)', function () {
    $account = iwAccount($this);
    $url = 'https://go.test/webhooks/imagina-whats/'.$account->publicId();
    // Rotar el que ya estaba no da el secreto, y el nuevo nace sin secreto: se rota también.
    $this->iw['webhooks'] = [['id' => 31, 'url' => $url, 'is_active' => true]];
    $this->iw['rotate'] = [31 => Http::response(['data' => ['id' => 31]])];
    $this->iw['create'] = Http::response(['data' => ['id' => 33, 'url' => $url]], 201);

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    expect($account->refresh()->credential('webhook_id'))->toBe('33')->and($account->credential('webhook_secret'))->toBe('sec-rotado');
    $old = iwRequests('/webhooks/31/rotate-secret', 'POST')[0]->header('Idempotency-Key')[0];
    $new = iwRequests('/webhooks/33/rotate-secret', 'POST')[0]->header('Idempotency-Key')[0];
    expect($old)->not->toBe($new)->and($old)->toContain('-31-')->and($new)->toContain('-33-');

    // Dos «Comprobar conexión» seguidas: el PATCH de cada una lleva su clave (si no, Imagina Whats devolvería la
    // respuesta guardada sin volver a aplicar los eventos).
    $this->iw['webhooks'] = [['id' => 33, 'url' => $url, 'is_active' => true]];
    $this->iw['rotate'] = [];
    foreach ([1, 2] as $_) {
        $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    }
    $patches = array_map(fn ($r) => $r->header('Idempotency-Key')[0], iwRequests('/webhooks/33', 'PATCH'));
    $rotations = array_map(fn ($r) => $r->header('Idempotency-Key')[0], iwRequests('/webhooks/33/rotate-secret', 'POST'));
    expect($patches)->toHaveCount(2)->and(array_unique($patches))->toHaveCount(2)
        ->and($rotations)->toHaveCount(3)->and(array_unique($rotations))->toHaveCount(3)
        ->and(array_intersect($patches, $rotations))->toBe([]);
});

it('crear sin secreto pide uno nuevo; si tampoco llega, borra lo creado y dice qué llegó (0.43.1)', function () {
    $account = iwAccountWithoutWebhook($this);
    $this->iw['create'] = Http::response(['data' => ['id' => 34, 'url' => 'x']], 201);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()->assertJsonPath('data.last_error', null);
    expect($account->refresh()->credential('webhook_id'))->toBe('34')->and($account->credential('webhook_secret'))->toBe('sec-rotado');

    $this->iw['create'] = Http::response(['data' => ['id' => 35]], 201);
    $this->iw['rotate'] = [35 => Http::response(['data' => ['id' => 35]])];
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk();
    expect($res->json('data.last_error'))->toContain('no devolvió su secreto')->toContain('respuesta 200 con data, data.id')
        ->and(iwRequests('/webhooks/35', 'DELETE'))->toHaveCount(1)
        ->and($account->refresh()->credential('webhook_id'))->toBe('34');

    // Sin el webhook en la respuesta (200 sin datos): lo dice así.
    $this->iw['create'] = Http::response(null, 200);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()
        ->assertJsonPath('data.last_error', fn (string $m) => str_contains($m, 'respuesta 200 sin datos'));
});

it('una redirección o una página no se leen como una respuesta vacía (0.43.1)', function () {
    $account = iwAccountWithoutWebhook($this);
    $this->iw['list'] = Http::response('', 302, ['Location' => 'https://whats.test/login?next=%2Fapi&token=x']);
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk();
    expect($res->json('data.last_error'))->toContain('respondió con una página en lugar de datos de su API (código 302)')
        ->and($res->json('data.webhook_ready'))->toBeFalse()
        ->and(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/login'))->all())->toBe([])
        ->and(iwRequests('/webhooks', 'POST'))->toBe([]);

    $this->iw['list'] = Http::response('<!doctype html><html><body>Planes</body></html>', 200, ['Content-Type' => 'text/html']);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/sync")->assertOk()
        ->assertJsonPath('data.last_error', fn (string $m) => str_contains($m, '(código 200)'));
    expect(iwRequests('/webhooks', 'POST'))->toBe([]);
});

/** Un saliente de Imagina Whats (el `Message` de su API) que nadie mandó desde la plataforma. */
function iwOut(int $id, string $body, string $at, array $extra = []): array
{
    return $extra + ['id' => $id, 'channel' => 'wa', 'direction' => 'out', 'from' => '+573105550000', 'to' => '+573001234567', 'reference' => null,
        'body' => $body, 'type' => 'text', 'status' => 'sent', 'attachments' => [], 'campaign_id' => null, 'sent_at' => $at, 'created_at' => $at];
}

function iwCustomerSays($test, ChannelAccount $account, int $id, string $body, string $at): void
{
    iwPost($test, $account, ['event' => 'wa.message.received', 'payload' => ['id' => $id, 'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567',
        'to' => '+573105550000', 'body' => $body, 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => $at]])->assertOk();
}

it('lo que el equipo responde desde la app de WhatsApp entra al chat como respuesta de una persona y deja de esperar', function () {
    $account = iwAccount($this);
    iwCustomerSays($this, $account, 9001, 'Hola, ¿tienen cita el jueves?', '2026-11-17T10:00:00-05:00');
    $chat = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->where('contact_id', $this->contact->id)->sole());
    expect($chat()->awaiting_since)->not->toBeNull();

    $this->travel(3)->minutes();
    $reply = iwOut(777, 'Sí, el jueves a las 3 pm tenemos espacio.', '2026-11-17T10:03:00-05:00');
    iwPost($this, $account, ['event' => 'wa.message.sent', 'payload' => $reply])->assertOk();
    iwPost($this, $account, ['event' => 'wa.message.delivered', 'payload' => ['status' => 'delivered', 'delivered_at' => '2026-11-17T10:03:05-05:00'] + $reply])->assertOk();

    $c = $chat();
    $out = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('conversation_id', $c->id)->where('direction', 'out')->orderBy('created_at')->get());
    expect($out)->toHaveCount(1)->and($out[0]->source_type)->toBe('business_app')->and($out[0]->provider_message_id)->toBe('777')
        ->and($out[0]->payload['text'])->toBe('Sí, el jueves a las 3 pm tenemos espacio.')
        ->and($c->awaiting_since)->toBeNull()->and($c->unread_count)->toBe(0)->and($c->first_response_seconds)->toBe(180);
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk();
    expect(collect($detail->json('messages'))->last()['author'])->toBe(['kind' => 'phone', 'name' => 'Desde la app de WhatsApp']);

    // Lo que manda la plataforma (con su referencia), una campaña de Imagina Whats, otro número del mismo Imagina Whats o
    // un número sin chat en la bandeja no entran como respuesta del equipo (ni crean contactos).
    iwSend($this, $account);
    $ours = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('provider', 'imagina_whats')->where('source_type', '!=', 'business_app')->where('direction', 'out')->sole());
    iwPost($this, $account, ['event' => 'wa.message.sent', 'payload' => iwOut(501, 'Tu cita es mañana a las 9:00.', '2026-11-17T10:04:00-05:00', ['reference' => $ours->publicId()])])->assertOk();
    iwPost($this, $account, ['event' => 'wa.message.sent', 'payload' => iwOut(778, 'Promo de diciembre', '2026-11-17T10:05:00-05:00', ['campaign_id' => 12])])->assertOk();
    iwPost($this, $account, ['event' => 'wa.message.sent', 'payload' => iwOut(779, 'Hola desde soporte', '2026-11-17T10:05:00-05:00', ['from' => '+573105551111'])])->assertOk();
    iwPost($this, $account, ['event' => 'wa.message.sent', 'payload' => iwOut(780, 'Hola', '2026-11-17T10:05:00-05:00', ['to' => '+573009998877'])])->assertOk();
    // Si Imagina Whats lo avisa como «recibido» pero saliente, también es del equipo.
    iwPost($this, $account, ['event' => 'wa.message.received', 'payload' => iwOut(781, 'Te confirmo mañana.', '2026-11-17T10:06:00-05:00')])->assertOk();
    app(CurrentWorkspace::class)->run($this->ws, function () {
        expect(Message::query()->where('source_type', 'business_app')->orderBy('provider_message_id')->pluck('provider_message_id')->all())->toBe(['777', '781'])
            ->and(Message::query()->where('direction', 'in')->count())->toBe(1)
            ->and(Contact::query()->count())->toBe(1);
    });
});

it('trae de Imagina Whats lo respondido desde la app que no llegó por webhook: al abrir el chat y cada 10 minutos', function () {
    $account = iwAccount($this);
    iwCustomerSays($this, $account, 9001, 'Hola, ¿cuánto vale la limpieza?', '2026-11-17T09:50:00-05:00');
    $chat = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->where('contact_id', $this->contact->id)->sole());
    // Del más nuevo al más viejo, como los devuelve la API: uno de antes del mensaje del cliente y la respuesta.
    $this->iw['messages'] = [iwOut(802, 'La limpieza vale $120.000.', '2026-11-17T09:55:00-05:00'), iwOut(801, 'Hola, ¿en qué te ayudo?', '2026-11-16T18:00:00-05:00')];

    $this->artisan('igr:imagina-whats:sync-replies')->expectsOutputToContain('Chats revisados: 1')->assertSuccessful();
    $request = iwRequests('/messages', 'GET')[0];
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
    expect($query)->toMatchArray(['channel' => 'wa', 'direction' => 'out', 'to' => '+573001234567'])
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('source_type', 'business_app')->orderBy('created_at')->pluck('provider_message_id')->all()))->toBe(['801', '802'])
        ->and($chat()->awaiting_since)->toBeNull();

    // Ya no espera: la vuelta siguiente no lo revisa. Abrir el chat sí (una vez cada 90 s) y no duplica nada.
    $this->artisan('igr:imagina-whats:sync-replies')->expectsOutputToContain('Chats revisados: 0')->assertSuccessful();
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat()->publicId()}")->assertOk();
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat()->publicId()}")->assertOk();
    expect(iwRequests('/messages', 'GET'))->toHaveCount(2)
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('source_type', 'business_app')->count()))->toBe(2);

    // Un mensaje del equipo de antes del último del cliente no lo da por respondido.
    $this->travel(2)->minutes();
    iwCustomerSays($this, $account, 9002, '¿Y la blanqueada?', '2026-11-17T10:02:00-05:00');
    $this->iw['messages'] = [iwOut(803, 'Ya te paso el precio.', '2026-11-17T10:01:00-05:00')];
    $this->artisan('igr:imagina-whats:sync-replies')->assertSuccessful();
    expect($chat()->awaiting_since)->not->toBeNull();

    // Sin permiso de lectura en la clave: no rompe nada, queda para la próxima.
    $this->iw['messages_error'] = Http::response(['error' => ['code' => 'missing_ability', 'message' => 'Falta wa.read', 'details' => ['ability' => 'wa.read']]], 403);
    $this->artisan('igr:imagina-whats:sync-replies')->assertSuccessful();
});

it('lo que alguien contestó desde el celular también se trae en un chat que la IA pasó a una persona y despidió (0.88.0)', function () {
    $account = iwAccount($this);
    iwCustomerSays($this, $account, 9001, '¿Me atiende una persona?', '2026-11-17T09:50:00-05:00');
    $chat = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->where('contact_id', $this->contact->id)->sole());
    // Ella se despidió al pasarlo: nadie le debe un mensaje, pero el cliente sigue esperando a una persona.
    $chat()->forceFill(['ai_mode' => 'off', 'ai_hold' => 'handoff', 'awaiting_since' => null, 'person_since' => now()->subMinutes(9)])->save();
    $this->iw['messages'] = [iwOut(802, 'Hola, soy Laura. Dime.', '2026-11-17T09:55:00-05:00')];

    $this->artisan('igr:imagina-whats:sync-replies')->expectsOutputToContain('Chats revisados: 1')->assertSuccessful();
    expect(WaitingChats::clock($chat()))->toBeNull()->and($chat()->ai_hold)->not->toBe('handoff');
    $this->artisan('igr:imagina-whats:sync-replies')->expectsOutputToContain('Chats revisados: 0')->assertSuccessful();
});

it('con la cola atrasada, la vuelta de cada 10 minutos y abrir el chat no apilan revisiones repetidas del mismo chat', function () {
    $account = iwAccount($this);
    iwCustomerSays($this, $account, 9001, 'Hola, ¿cuánto vale la limpieza?', '2026-11-17T09:50:00-05:00');
    $chat = app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->where('contact_id', $this->contact->id)->sole());

    $real = Queue::getFacadeRoot();
    Queue::fake([SyncImaginaWhatsReplies::class]);
    $this->artisan('igr:imagina-whats:sync-replies')->expectsOutputToContain('Chats revisados: 1')->assertSuccessful();
    $this->artisan('igr:imagina-whats:sync-replies')->assertSuccessful();
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}")->assertOk();
    Queue::assertPushed(SyncImaginaWhatsReplies::class, 1);

    // Otro chat sí entra: el candado es por conversación y lleva el espacio de trabajo.
    $job = new SyncImaginaWhatsReplies($this->ws->id, $chat->id);
    expect($job->uniqueId())->toBe("ws:{$this->ws->id}:iwsync:{$chat->id}")
        ->and((new SyncImaginaWhatsReplies($this->ws->id, 'cnv_otro'))->uniqueId())->not->toBe($job->uniqueId());

    // Cuando la revisión corre, el candado se suelta y la siguiente vuelta lo vuelve a encolar.
    Cache::lock(UniqueLock::getKey($job))->forceRelease();
    $this->artisan('igr:imagina-whats:sync-replies')->assertSuccessful();
    Queue::assertPushed(SyncImaginaWhatsReplies::class, 2);
    Cache::lock(UniqueLock::getKey($job))->forceRelease();
    Queue::swap($real);
    app()->instance('queue', $real);
});

it('una entrega igual que llega mientras la primera sigue no se aplica dos veces, y una que falla se puede reintentar (0.67.0, C10)', function () {
    $account = iwAccount($this);
    $inbound = ['event' => 'wa.message.received', 'payload' => ['id' => 9200, 'channel' => 'wa', 'direction' => 'in', 'from' => '+573001234567', 'to' => '+573105550000',
        'body' => 'Hola', 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => '2026-11-17T09:58:00-05:00']];
    $count = fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('provider', 'imagina_whats')->where('provider_message_id', '9200')->count());

    // La primera entrega ya apartó la clave y sigue en curso: la segunda responde 200 sin aplicar nada.
    Cache::add(ImaginaWhatsWebhookController::deliveryKey($account->id, 'en-curso', ''), 1, now()->addMinute());
    iwPost($this, $account, $inbound, delivery: 'en-curso')->assertOk();
    expect($count())->toBe(0);

    // Si aplicarla falla, la clave se suelta y el reintento del proveedor sí entra.
    $fail = true;
    Event::listen(InboundMessageReceived::class, function () use (&$fail) {
        if ($fail) {
            $fail = false;

            throw new RuntimeException('falla pasajera');
        }
    });
    iwPost($this, $account, $inbound, delivery: 'reintento')->assertServerError();
    expect(Cache::has(ImaginaWhatsWebhookController::deliveryKey($account->id, 'reintento', '')))->toBeFalse();
    iwPost($this, $account, $inbound, delivery: 'reintento')->assertOk();
    expect(Cache::has(ImaginaWhatsWebhookController::deliveryKey($account->id, 'reintento', '')))->toBeTrue()
        ->and($count())->toBe(1);
});
