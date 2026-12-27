<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Messaging\Email\MailgunSignature;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\Suppression;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Feature\Messaging\Support\ApiEmailFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.58.0: los avisos de Brevo, Mailgun, Postmark, Resend y SendGrid llegan a `/webhooks/email/{proveedor}/{cuenta}`.
 * Cada uno se verifica con su firma o su credencial (y sin repetir donde el proveedor da hora y token), y se traduce a
 * los estados del hub: entregado, abierto (sin contar Apple MPP), rebote duro (suprime), rebote suave, queja (suprime y
 * da de baja) y fallido. Los clics del proveedor y los fallos temporales no cambian nada.
 */

uses(MessagingFixtures::class, ApiEmailFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->sendGridKeys();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
});

const API_MAIL_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15';

/** El ID que guarda el hub al enviar, por proveedor. */
function apiMailId(string $provider): string
{
    return match ($provider) {
        'brevo' => '202611171000.1234@smtp-relay.mailin.fr',
        'mailgun' => '20261117.1@mg.tienda.co',
        'postmark' => 'b7bc2f4a-e38e-4336-af7d-e6c392c2f817',
        'resend' => '49a3999c-0ce1-4ea6-ab68-afcd6dc2e794',
        'sendgrid' => 'W2i3Fo8VQ5i8wQ1xFz3jXg',
    };
}

/**
 * Un aviso como lo manda cada proveedor (campos de su documentación, ver los drivers).
 *
 * @return array<mixed>
 */
function apiMailEvent(string $provider, string $kind, ?string $id = null): array
{
    $id ??= apiMailId($provider);
    $ts = now()->getTimestamp();
    $iso = now()->toIso8601String();

    return match ($provider) {
        'brevo' => ['email' => 'ana@ejemplo.com', 'id' => 1, 'message-id' => '<'.$id.'>', 'ts_event' => $ts, 'subject' => 'Ana, tu carrito te espera'] + match ($kind) {
            'delivered' => ['event' => 'delivered'],
            'open_mpp' => ['event' => 'proxy_open'],
            'open' => ['event' => 'unique_opened', 'user_agent' => API_MAIL_IPHONE],
            'hard' => ['event' => 'hard_bounce', 'reason' => '550 5.1.1 ana@ejemplo.com: user unknown'],
            'soft' => ['event' => 'soft_bounce', 'reason' => '452 mailbox full'],
            'complaint' => ['event' => 'spam'],
            'failed' => ['event' => 'blocked', 'reason' => 'blocked : due to blacklist user'],
            'click' => ['event' => 'click', 'link' => 'https://go.test/c/abc'],
            'temporary' => ['event' => 'deferred', 'reason' => 'greylisted'],
        },
        'mailgun' => ['event-data' => ['id' => 'mg-evento', 'timestamp' => $ts + 0.25, 'recipient' => 'ana@ejemplo.com', 'message' => ['headers' => ['message-id' => $id]]] + match ($kind) {
            'delivered' => ['event' => 'delivered', 'delivery-status' => ['code' => 250, 'message' => 'OK']],
            'open_mpp' => ['event' => 'opened', 'ip' => '17.58.1.2', 'client-info' => ['user-agent' => 'Mozilla/5.0']],
            'open' => ['event' => 'opened', 'ip' => '190.1.2.3', 'client-info' => ['user-agent' => API_MAIL_IPHONE]],
            'hard' => ['event' => 'failed', 'severity' => 'permanent', 'reason' => 'bounce', 'delivery-status' => ['code' => 550, 'message' => '5.1.1 The email account that you tried to reach does not exist']],
            'soft' => ['event' => 'failed', 'severity' => 'permanent', 'reason' => 'old', 'delivery-status' => ['code' => 421, 'message' => 'Too old']],
            'complaint' => ['event' => 'complained'],
            'failed' => ['event' => 'rejected', 'reject' => ['reason' => 'Sandbox subdomains are for test purposes only']],
            'click' => ['event' => 'clicked', 'url' => 'https://go.test/c/abc'],
            'temporary' => ['event' => 'failed', 'severity' => 'temporary', 'reason' => 'generic', 'delivery-status' => ['code' => 452, 'message' => 'Try later']],
        }],
        'postmark' => ['MessageID' => $id, 'MessageStream' => 'broadcast', 'Recipient' => 'ana@ejemplo.com'] + match ($kind) {
            'delivered' => ['RecordType' => 'Delivery', 'DeliveredAt' => $iso, 'Details' => 'Test delivery webhook details'],
            'open_mpp' => ['RecordType' => 'Open', 'ReceivedAt' => $iso, 'UserAgent' => 'Mozilla/5.0', 'Geo' => ['IP' => '17.58.1.2']],
            'open' => ['RecordType' => 'Open', 'ReceivedAt' => $iso, 'UserAgent' => API_MAIL_IPHONE, 'Geo' => ['IP' => '190.1.2.3'], 'FirstOpen' => true],
            'hard' => ['RecordType' => 'Bounce', 'Type' => 'HardBounce', 'TypeCode' => 1, 'Email' => 'ana@ejemplo.com', 'BouncedAt' => $iso, 'Description' => 'The server was unable to deliver your message (ex: unknown user, mailbox not found).'],
            'soft' => ['RecordType' => 'Bounce', 'Type' => 'SoftBounce', 'TypeCode' => 4096, 'Email' => 'ana@ejemplo.com', 'BouncedAt' => $iso, 'Description' => 'Mailbox full'],
            'complaint' => ['RecordType' => 'SpamComplaint', 'Type' => 'SpamComplaint', 'Email' => 'ana@ejemplo.com', 'BouncedAt' => $iso],
            'failed' => ['RecordType' => 'Bounce', 'Type' => 'Blocked', 'TypeCode' => 100006, 'Email' => 'ana@ejemplo.com', 'BouncedAt' => $iso, 'Description' => 'ISP blocked'],
            'click' => ['RecordType' => 'Click', 'ReceivedAt' => $iso, 'OriginalLink' => 'https://go.test/c/abc'],
            'temporary' => ['RecordType' => 'Bounce', 'Type' => 'Transient', 'TypeCode' => 2, 'Email' => 'ana@ejemplo.com', 'BouncedAt' => $iso, 'Description' => 'Delayed'],
        },
        'resend' => ['created_at' => $iso] + match ($kind) {
            'delivered' => ['type' => 'email.delivered', 'data' => ['email_id' => $id, 'to' => ['ana@ejemplo.com']]],
            'open_mpp', 'open' => ['type' => 'email.opened', 'data' => ['email_id' => $id, 'to' => ['ana@ejemplo.com']]],
            'hard' => ['type' => 'email.bounced', 'data' => ['email_id' => $id, 'to' => ['ana@ejemplo.com'], 'bounce' => ['type' => 'Permanent', 'subType' => 'General', 'message' => 'The recipient ana@ejemplo.com does not exist']]],
            'soft' => ['type' => 'email.bounced', 'data' => ['email_id' => $id, 'to' => ['ana@ejemplo.com'], 'bounce' => ['type' => 'Transient', 'subType' => 'MailboxFull', 'message' => 'Mailbox full']]],
            'complaint' => ['type' => 'email.complained', 'data' => ['email_id' => $id, 'to' => ['ana@ejemplo.com']]],
            'failed' => ['type' => 'email.failed', 'data' => ['email_id' => $id, 'to' => ['ana@ejemplo.com'], 'failed' => ['reason' => 'reached_daily_quota']]],
            'click' => ['type' => 'email.clicked', 'data' => ['email_id' => $id, 'click' => ['link' => 'https://go.test/c/abc']]],
            'temporary' => ['type' => 'email.delivery_delayed', 'data' => ['email_id' => $id]],
        },
        'sendgrid' => [['email' => 'ana@ejemplo.com', 'timestamp' => $ts, 'sg_message_id' => $id.'.filterdrecv-1-1.0', 'sg_event_id' => 'ev-'.$kind, 'igr_message' => 'msg_x'] + match ($kind) {
            'delivered' => ['event' => 'delivered', 'response' => '250 OK'],
            'open_mpp' => ['event' => 'open', 'sg_machine_open' => true, 'useragent' => 'Mozilla/5.0', 'ip' => '17.58.1.2'],
            'open' => ['event' => 'open', 'sg_machine_open' => false, 'useragent' => API_MAIL_IPHONE, 'ip' => '190.1.2.3'],
            'hard' => ['event' => 'bounce', 'type' => 'bounce', 'status' => '5.1.1', 'reason' => '550 5.1.1 ana@ejemplo.com user unknown'],
            'soft' => ['event' => 'bounce', 'type' => 'blocked', 'status' => '4.0.0', 'reason' => 'temporarily blocked'],
            'complaint' => ['event' => 'spamreport'],
            'failed' => ['event' => 'dropped', 'reason' => 'Bounced Address'],
            'click' => ['event' => 'click', 'url' => 'https://go.test/c/abc'],
            'temporary' => ['event' => 'deferred', 'response' => '400 try again later'],
        }],
    };
}

dataset('apiMailProviders', ['brevo', 'mailgun', 'postmark', 'resend', 'sendgrid']);

it('entregado, abierto sin contar Apple MPP, clic ignorado, rebote duro que suprime y queja que da de baja', function (string $provider) {
    $account = $this->apiAccount($provider);
    $message = $this->apiSent($account, apiMailId($provider));
    $fresh = fn () => Message::withoutWorkspaceScope()->findOrFail($message->id);

    $this->apiHook($account, apiMailEvent($provider, 'delivered'))->assertOk();
    expect($fresh()->status)->toBe('delivered')->and($fresh()->delivered_at)->not->toBeNull();

    if ($provider !== 'resend') { // Resend no manda la IP ni el navegador de la apertura
        $this->apiHook($account, apiMailEvent($provider, 'open_mpp'))->assertOk();
        expect($fresh()->opened_at)->toBeNull()->and($fresh()->payload['mpp_open'] ?? null)->toBeTrue();
    }
    $this->apiHook($account, apiMailEvent($provider, 'open'))->assertOk();
    expect($fresh()->opened_at)->not->toBeNull();

    $this->apiHook($account, apiMailEvent($provider, 'click'))->assertOk();
    $this->apiHook($account, apiMailEvent($provider, 'temporary'))->assertOk();
    expect($fresh()->status)->toBe('delivered');

    $this->apiHook($account, apiMailEvent($provider, 'hard'))->assertOk();
    expect($fresh()->status)->toBe('bounced')->and($fresh()->failed_reason)->not->toContain('ana@ejemplo.com');
    $this->apiHook($account, apiMailEvent($provider, 'complaint'))->assertOk();
    app(CurrentWorkspace::class)->run($this->ws, function () {
        expect(Suppression::query()->where('channel', 'email')->where('value_bidx', BlindIndex::email($this->ws->id, 'ana@ejemplo.com'))->pluck('reason')->all())->toBe(['complaint']) // una queja le gana al rebote, que se perdona si vuelve a escribir (0.96.0)
            ->and(ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'email')->value('status'))->toBe('revoked');
    });
})->with('apiMailProviders');

it('la queja sola también suprime la dirección', function (string $provider) {
    $account = $this->apiAccount($provider);
    $this->apiSent($account, apiMailId($provider));
    $this->apiHook($account, apiMailEvent($provider, 'complaint'))->assertOk();
    app(CurrentWorkspace::class)->run($this->ws, fn () => expect(Suppression::query()->where('value_bidx', BlindIndex::email($this->ws->id, 'ana@ejemplo.com'))->pluck('reason')->all())->toBe(['complaint']));
})->with('apiMailProviders');

it('el rebote suave no suprime y lo bloqueado o rechazado queda fallido con su motivo', function (string $provider) {
    $account = $this->apiAccount($provider);
    $soft = $this->apiSent($account, apiMailId($provider));
    $this->apiHook($account, apiMailEvent($provider, 'soft'))->assertOk();
    expect(Message::withoutWorkspaceScope()->findOrFail($soft->id)->status)->toBe('bounced')
        ->and(Suppression::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(0);

    $failed = $this->apiSent($account, 'otro-'.apiMailId($provider));
    $this->apiHook($account, apiMailEvent($provider, 'failed', 'otro-'.apiMailId($provider)))->assertOk();
    $row = Message::withoutWorkspaceScope()->findOrFail($failed->id);
    expect($row->status)->toBe('failed')->and((string) $row->failed_reason)->not->toBe('')
        ->and(mb_strlen((string) $row->error_code))->toBeLessThanOrEqual(40)
        // «blocked» de Brevo y «Bounced Address» de SendGrid son definitivos (0.80.0): esa dirección ya no se intenta.
        ->and(Suppression::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->pluck('reason')->all())->toBe(in_array($provider, ['brevo', 'sendgrid'], true) ? ['bounce'] : []);
})->with('apiMailProviders');

/** El aviso de un correo que el proveedor no envió porque ya tiene bloqueada la dirección. */
function apiMailBlocked(string $provider, string $reason): array
{
    $event = apiMailEvent($provider, 'failed');
    if ($provider === 'resend') {
        // https://resend.com/docs/webhooks/emails/suppressed
        $event['type'] = 'email.suppressed';
        $event['data'] = ['email_id' => apiMailId('resend'), 'to' => ['ana@ejemplo.com'], 'suppressed' => ['message' => 'Resend has suppressed sending to this address because it is on the account-level suppression list.', 'type' => $reason]];
    } elseif ($provider === 'sendgrid') {
        $event[0]['reason'] = $reason;
    } elseif ($provider === 'mailgun') {
        $event['event-data'] = ['event' => 'failed', 'severity' => 'permanent', 'reason' => $reason, 'delivery-status' => ['code' => 605, 'message' => 'Not delivering']] + $event['event-data'];
    } else {
        $event['event'] = $reason;
        unset($event['reason']);
    }

    return $event;
}

it('lo que el proveedor ya bloqueó para siempre no se intenta en la próxima campaña y se ve en la persona (0.80.0)', function (string $provider, string $reason, string $suppressed) {
    $account = $this->apiAccount($provider);
    $message = $this->apiSent($account, apiMailId($provider));
    $this->apiHook($account, apiMailBlocked($provider, $reason))->assertOk();
    $row = Message::withoutWorkspaceScope()->findOrFail($message->id);
    // Fallido, no rebotado: el correo nunca salió y no cuenta en la tasa de rebotes.
    expect($row->status)->toBe('failed');
    $blocked = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/contacts/{$this->contact->publicId()}/privacy")->assertOk()->json('blocked');
    expect($blocked)->toHaveCount(1)->and($blocked[0])->toMatchArray(['channel' => 'email', 'reason' => $suppressed])
        ->and($blocked[0]['detail'])->toBe($suppressed === 'bounce' ? $row->failed_reason : null);
})->with([
    'Resend' => ['resend', 'OnAccountSuppressionList', 'bounce'],
    'SendGrid, rebotó antes' => ['sendgrid', 'Bounced Address', 'bounce'],
    'SendGrid, dirección inválida' => ['sendgrid', 'Invalid', 'bounce'],
    'SendGrid, marcó spam' => ['sendgrid', 'Spam Reporting Address', 'complaint'],
    'Brevo, bloqueada' => ['brevo', 'blocked', 'bounce'],
    'Brevo, no existe' => ['brevo', 'invalid_email', 'bounce'],
    'Mailgun, marcó spam' => ['mailgun', 'suppress-complaint', 'complaint'],
]);

it('una falla del correo o de la cuenta no bloquea a la persona (0.80.0)', function (string $provider, string $reason) {
    $account = $this->apiAccount($provider);
    $this->apiSent($account, apiMailId($provider));
    $this->apiHook($account, apiMailBlocked($provider, $reason))->assertOk();
    expect(Suppression::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(0)->and(apiMailConsent($this))->toBe('granted');
})->with([
    'SendGrid, plantilla' => ['sendgrid', 'Template Render Failure'],
    'SendGrid, dominio sin permiso' => ['sendgrid', 'Domain is not allowed'],
    'Brevo, tropiezo' => ['brevo', 'error'],
    'Mailgun, filtro del destino' => ['mailgun', 'espblock'],
]);

it('quien ya se dio de baja en el proveedor pierde el marketing por correo, sin bloquear los avisos de sus compras (0.80.0)', function (string $provider, string $reason) {
    $account = $this->apiAccount($provider);
    $this->apiSent($account, apiMailId($provider));
    $this->apiHook($account, apiMailBlocked($provider, $reason))->assertOk();
    expect(apiMailConsent($this))->toBe('revoked')->and(Suppression::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->whereIn('reason', Suppression::HARD)->count())->toBe(0);
})->with([['sendgrid', 'Unsubscribed Address'], ['mailgun', 'suppress-unsubscribe']]);

it('sin la firma o la credencial correcta responde 401 y no toca nada', function (string $provider) {
    $account = $this->apiAccount($provider);
    $message = $this->apiSent($account, apiMailId($provider));
    $this->apiHook($account, apiMailEvent($provider, 'delivered'), ['bad' => true])->assertStatus(401);
    $this->call('POST', '/webhooks/email/'.$provider.'/'.$account->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(apiMailEvent($provider, 'delivered')))->assertStatus(401);
    expect(Message::withoutWorkspaceScope()->findOrFail($message->id)->status)->toBe('sent');
})->with('apiMailProviders');

it('una firma vencida o una entrega repetida se rechazan donde el proveedor da hora y token', function (string $provider) {
    $account = $this->apiAccount($provider);
    $this->apiSent($account, apiMailId($provider));
    // Mailgun avisa con retraso y no hay que ser estricto con su hora: vence a las 24 h; Resend y SendGrid, a los 5 min.
    $expired = $provider === 'mailgun' ? now()->subHours(25) : now()->subMinutes(6);
    $this->apiHook($account, apiMailEvent($provider, 'delivered'), ['at' => $expired->getTimestamp()])->assertStatus(401);
    $this->apiHook($account, apiMailEvent($provider, 'delivered'), ['at' => now()->addMinutes(6)->getTimestamp()])->assertStatus(401);

    $same = ['at' => now()->getTimestamp(), 'token' => str_repeat('a', 50), 'id' => 'msg_repetido'];
    $this->apiHook($account, apiMailEvent($provider, 'delivered'), $same)->assertOk();
    $this->apiHook($account, apiMailEvent($provider, 'delivered'), $same)->assertStatus(401);
    // Otra entrega (otro token, otro id o un reintento con otra hora) sí pasa.
    $this->apiHook($account, apiMailEvent($provider, 'delivered'), ['at' => now()->getTimestamp() - 1, 'token' => str_repeat('b', 50), 'id' => 'msg_otro'])->assertOk();
})->with(['mailgun', 'resend', 'sendgrid']);

it('Mailgun: un aviso que llega horas tarde se acepta una vez; su token no se puede repetir', function () {
    $account = $this->apiAccount('mailgun');
    $message = $this->apiSent($account, apiMailId('mailgun'));
    $late = ['at' => now()->subHours(3)->getTimestamp(), 'token' => str_repeat('t', 50)];

    $this->apiHook($account, apiMailEvent('mailgun', 'delivered'), $late)->assertOk();
    expect(Message::withoutWorkspaceScope()->findOrFail($message->id)->status)->toBe('delivered');
    $this->apiHook($account, apiMailEvent('mailgun', 'delivered'), $late)->assertStatus(401);

    $sign = fn (int $at) => MailgunSignature::sign('k', 'token', $at);
    $now = now()->getTimestamp();
    expect(MailgunSignature::valid('k', $sign($now - 23 * 3600)['timestamp'], 'token', $sign($now - 23 * 3600)['signature']))->toBeTrue()
        ->and(MailgunSignature::valid('k', $sign($now - 25 * 3600)['timestamp'], 'token', $sign($now - 25 * 3600)['signature']))->toBeFalse()
        ->and(MailgunSignature::valid('k', $sign($now + 600)['timestamp'], 'token', $sign($now + 600)['signature']))->toBeFalse()
        ->and(MailgunSignature::replayTtl())->toBeGreaterThanOrEqual(MailgunSignature::TOLERANCE);
});

it('un aviso que no se procesó por el tope de la cuenta se suelta: el reintento del proveedor pasa', function (string $provider) {
    config(['igr-hooks.per_minute.email' => 1]);
    $account = $this->apiAccount($provider);
    $message = $this->apiSent($account, apiMailId($provider));
    $this->apiHook($account, apiMailEvent($provider, 'delivered'), ['at' => now()->getTimestamp(), 'token' => str_repeat('a', 50), 'id' => 'msg_primero'])->assertOk();

    // El mismo cuerpo, la misma hora y el mismo token o id: lo que reintenta el proveedor después de un 429.
    $open = apiMailEvent($provider, 'open');
    $retry = ['at' => now()->getTimestamp(), 'token' => str_repeat('b', 50), 'id' => 'msg_segundo'];
    $this->apiHook($account, $open, $retry)->assertStatus(429);
    $this->travel(61)->seconds();
    $this->apiHook($account, $open, $retry)->assertOk();
    expect(Message::withoutWorkspaceScope()->findOrFail($message->id)->opened_at)->not->toBeNull();
    // Ya procesado, la misma entrega sí es una repetición.
    $this->travel(61)->seconds();
    $this->apiHook($account, $open, $retry)->assertStatus(401);
})->with(['mailgun', 'resend', 'sendgrid']);

it('un aviso que falló al aplicarse (500) se suelta: el reintento del proveedor pasa', function (string $provider) {
    $account = $this->apiAccount($provider);
    $message = $this->apiSent($account, apiMailId($provider));
    $fail = true;
    Message::saving(function () use (&$fail) {
        if ($fail) {
            $fail = false;
            throw new RuntimeException('La base no respondió');
        }
    });
    $delivered = apiMailEvent($provider, 'delivered');
    $same = ['at' => now()->getTimestamp(), 'token' => str_repeat('c', 50), 'id' => 'msg_caido'];

    $this->apiHook($account, $delivered, $same)->assertStatus(500);
    expect(Message::withoutWorkspaceScope()->findOrFail($message->id)->status)->toBe('sent');
    $this->apiHook($account, $delivered, $same)->assertOk();
    expect(Message::withoutWorkspaceScope()->findOrFail($message->id)->status)->toBe('delivered');
})->with(['mailgun', 'resend', 'sendgrid']);

/**
 * El aviso `SubscriptionChange` de Postmark (https://postmarkapp.com/developer/webhooks/subscription-change-webhook): por
 * defecto, la baja que hizo la persona desde el enlace del correo.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function postmarkSubscription(array $over = []): array
{
    return $over + ['RecordType' => 'SubscriptionChange', 'MessageID' => apiMailId('postmark'), 'ServerID' => 23, 'MessageStream' => 'broadcast',
        'ChangedAt' => now()->toIso8601String(), 'Recipient' => 'ana@ejemplo.com', 'Origin' => 'Recipient', 'SuppressSending' => true,
        'SuppressionReason' => 'ManualSuppression', 'Tag' => 'carrito', 'Metadata' => []];
}

function apiMailConsent($test, string $channel = 'email'): ?string
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ContactConsent::query()->where('contact_id', $test->contact->id)->where('channel', $channel)->value('status'));
}

/** @return list<array<string, mixed>> */
function apiMailUnsubscribed($test): array
{
    return $test->chRows($test->ws, 'SELECT toJSONString(properties) AS p, contact_id FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = {e:String}', ['e' => 'message.unsubscribed']);
}

it('Postmark: la baja de la persona (SubscriptionChange) revoca su marketing por correo una sola vez', function () {
    $account = $this->apiAccount('postmark');
    $message = $this->apiSent($account, apiMailId('postmark'));

    $this->apiHook($account, postmarkSubscription())->assertOk();
    expect(apiMailConsent($this))->toBe('revoked')->and(apiMailConsent($this, 'whatsapp'))->toBe('granted');
    $events = apiMailUnsubscribed($this);
    expect($events)->toHaveCount(1)->and($events[0]['p'])->toContain('"via":"link"')->and($events[0]['p'])->toContain('"scope":"channel"');

    // Postmark reintenta o repite el aviso: nada cambia ni se cuenta otra vez.
    $this->apiHook($account, postmarkSubscription())->assertOk();
    expect(apiMailUnsubscribed($this))->toHaveCount(1)
        ->and(Message::withoutWorkspaceScope()->findOrFail($message->id)->status)->toBe('sent')
        ->and(Suppression::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(0);
});

it('Postmark: una reactivación nunca da consentimiento, y la supresión del negocio, un rebote o una queja no son una baja', function () {
    $account = $this->apiAccount('postmark');
    $this->apiSent($account, apiMailId('postmark'));

    foreach ([
        ['Origin' => 'Customer'],
        ['Origin' => 'Admin'],
        ['SuppressionReason' => 'HardBounce'],
        ['SuppressionReason' => 'SpamComplaint'],
        ['SuppressSending' => 'true'],
    ] as $over) {
        $this->apiHook($account, postmarkSubscription($over))->assertOk();
    }
    expect(apiMailConsent($this))->toBe('granted')->and(apiMailUnsubscribed($this))->toHaveCount(0);

    $this->apiHook($account, postmarkSubscription())->assertOk();
    expect(apiMailConsent($this))->toBe('revoked');
    // La persona (o el negocio) la reactiva en Postmark: Postmark vuelve a enviar, pero el hub no da el permiso por eso.
    $this->apiHook($account, postmarkSubscription(['SuppressSending' => false, 'SuppressionReason' => null]))->assertOk();
    $this->apiHook($account, postmarkSubscription(['SuppressSending' => false, 'SuppressionReason' => null, 'Origin' => 'Customer']))->assertOk();
    expect(apiMailConsent($this))->toBe('revoked');
});

it('Postmark: sin el mensaje, la baja se busca por la dirección en el espacio de trabajo de la cuenta', function () {
    $account = $this->apiAccount('postmark');

    // Una dirección que nadie tiene no hace nada.
    $this->apiHook($account, postmarkSubscription(['MessageID' => null, 'Recipient' => 'nadie@ejemplo.com']))->assertOk();
    expect(apiMailConsent($this))->toBe('granted');

    // El ID de un mensaje que no es de esta cuenta tampoco cuenta: vale la dirección (sin importar mayúsculas).
    $this->apiHook($account, postmarkSubscription(['MessageID' => 'de-otra-cuenta', 'Recipient' => 'Ana@Ejemplo.com']))->assertOk();
    expect(apiMailConsent($this))->toBe('revoked')->and(apiMailUnsubscribed($this))->toHaveCount(0);
});

it('Brevo acepta el token como bearer o en su cabecera; Postmark con su usuario y clave', function () {
    $brevo = $this->apiAccount('brevo');
    $this->apiSent($brevo, apiMailId('brevo'));
    $this->call('POST', '/webhooks/email/brevo/'.$brevo->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_IGR_WEBHOOK_TOKEN' => 'token-brevo-de-prueba-123'],
        (string) json_encode(apiMailEvent('brevo', 'delivered')))->assertOk();
    $this->call('POST', '/webhooks/email/brevo/'.$brevo->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_IGR_WEBHOOK_TOKEN' => 'token-brevo-de-prueba-12'],
        (string) json_encode(apiMailEvent('brevo', 'delivered')))->assertStatus(401);

    $postmark = $this->apiAccount('postmark');
    $this->call('POST', '/webhooks/email/postmark/'.$postmark->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('otro:clave-aviso-postmark')],
        (string) json_encode(apiMailEvent('postmark', 'delivered')))->assertStatus(401);
});

it('una cuenta que no existe, desconectada o de otro proveedor responde 410; un proveedor desconocido, 404', function () {
    $resend = $this->apiAccount('resend');
    $this->apiHook($resend, apiMailEvent('resend', 'delivered'))->assertOk();
    $this->call('POST', '/webhooks/email/brevo/'.$resend->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(410);
    $this->call('POST', '/webhooks/email/resend/cha_01JFNOEXISTE0000000000000', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(410);
    $this->call('POST', '/webhooks/email/resend/basura', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(410);
    $this->call('POST', '/webhooks/email/ses/'.$this->email->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertNotFound();

    $resend->forceFill(['status' => 'disconnected'])->save();
    $this->apiHook($resend, apiMailEvent('resend', 'delivered'))->assertStatus(410);
});

it('el aviso de una cuenta solo toca sus mensajes, aunque otra cuenta tenga el mismo ID del proveedor', function () {
    $one = $this->apiAccount('postmark');
    $two = $this->apiAccount('postmark', ['webhook_user' => 'igr-otro', 'webhook_password' => 'otra-clave-del-aviso']);
    $mine = $this->apiSent($one, 'mismo-id');
    $theirs = $this->apiSent($two, 'mismo-id');
    $this->apiHook($one, apiMailEvent('postmark', 'hard', 'mismo-id'))->assertOk();
    expect(Message::withoutWorkspaceScope()->findOrFail($mine->id)->status)->toBe('bounced')
        ->and(Message::withoutWorkspaceScope()->findOrFail($theirs->id)->status)->toBe('sent');
});

it('SendGrid: un lote con varios eventos y un rebote sin sg_message_id se busca por el mensaje del hub, solo en esa cuenta', function () {
    $account = $this->apiAccount('sendgrid');
    $first = $this->apiSent($account, 'sg-uno');
    $second = $this->apiSent($account, 'sg-dos');
    $events = [
        apiMailEvent('sendgrid', 'delivered', 'sg-uno')[0],
        ['email' => 'ana@ejemplo.com', 'timestamp' => now()->getTimestamp(), 'event' => 'bounce', 'type' => 'bounce', 'reason' => 'user unknown', 'igr_message' => $second->publicId()],
    ];
    $this->apiHook($account, $events)->assertOk();
    expect(Message::withoutWorkspaceScope()->findOrFail($first->id)->status)->toBe('delivered')
        ->and(Message::withoutWorkspaceScope()->findOrFail($second->id)->status)->toBe('bounced');

    // El mensaje de otra cuenta no se encuentra por su ID público.
    $other = $this->apiAccount('sendgrid');
    $foreign = $this->apiSent($other, 'sg-tres');
    $this->apiHook($account, [['email' => 'ana@ejemplo.com', 'timestamp' => now()->getTimestamp(), 'event' => 'bounce', 'type' => 'bounce', 'igr_message' => $foreign->publicId()]])->assertOk();
    expect(Message::withoutWorkspaceScope()->findOrFail($foreign->id)->status)->toBe('sent');
});
