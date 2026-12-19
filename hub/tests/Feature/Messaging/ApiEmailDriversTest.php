<?php

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\BrevoDriver;
use App\Domain\Messaging\Channels\Drivers\MailgunDriver;
use App\Domain\Messaging\Channels\Drivers\PostmarkDriver;
use App\Domain\Messaging\Channels\Drivers\ResendDriver;
use App\Domain\Messaging\Channels\Drivers\SendGridDriver;
use App\Domain\Messaging\Email\ApiEmail;
use App\Domain\Messaging\Email\ApiEmailDriver;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Support\EmailBuilder;
use App\Domain\Messaging\Support\SendCaps;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\ApiEmailFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.58.0: el correo sale por la cuenta del cliente en Brevo, Mailgun, Postmark, Resend o SendGrid. Cada driver traduce
 * el mismo correo de `EmailBuilder` (HTML, texto, «Responder a», la baja de un clic y los adjuntos), apaga el rastreo de
 * clics del proveedor y clasifica los errores: la clave mala y el dominio sin verificar no se reintentan; el límite,
 * los 5xx y la red sí.
 */

uses(MessagingFixtures::class, ApiEmailFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->sendGridKeys();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
});

/** @return list<Request> */
function apiMailRequests(): array
{
    return array_map(fn (array $pair) => $pair[0], Http::recorded()->all());
}

it('registra los cinco drivers de correo con las capacidades de SES, sin costo ni plantillas', function () {
    $registry = app(DriverRegistry::class);
    foreach (['brevo' => BrevoDriver::class, 'mailgun' => MailgunDriver::class, 'postmark' => PostmarkDriver::class, 'resend' => ResendDriver::class, 'sendgrid' => SendGridDriver::class] as $provider => $class) {
        $driver = $registry->for($provider);
        $account = $this->apiAccount($provider);
        $caps = $driver->capabilities();
        expect($driver)->toBeInstanceOf($class)->toBeInstanceOf(ApiEmailDriver::class)
            ->and(DriverRegistry::CHANNEL[$provider])->toBe('email')
            ->and($caps->marketing)->toBeTrue()
            ->and($caps->media)->toBe(['image', 'document'])
            ->and($caps->ratePerSecond)->toBe($provider === 'resend' ? 5 : 10)
            ->and($driver->estimateCost($account, 'CO', MessageKind::Marketing))->toBeNull()
            ->and($driver->syncTemplates($account))->toBe(0)
            // El calentamiento es solo de SES: el proveedor cuida su reputación.
            ->and(SendCaps::warmup($account))->toBeNull();
    }
});

it('Brevo: envía por /smtp/email con su clave, la baja de un clic y el ID que devuelve', function () {
    Http::fake(['api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<202611171000.1234@smtp-relay.mailin.fr>'], 201)]);
    $account = $this->apiAccount('brevo');
    $result = app(BrevoDriver::class)->send($account, $this->apiOutgoing());

    expect($result->ok)->toBeTrue()->and($result->providerMessageId)->toBe('202611171000.1234@smtp-relay.mailin.fr');
    $r = apiMailRequests()[0];
    expect($r->method())->toBe('POST')->and($r->url())->toBe('https://api.brevo.com/v3/smtp/email')
        ->and($r->header('api-key'))->toBe(['xkeysib-clave-de-prueba'])
        ->and($r['sender'])->toBe(['email' => 'hola@tienda.co', 'name' => 'Pinturas La 14'])
        ->and($r['to'])->toBe([['email' => 'ana@ejemplo.com']])
        ->and($r['subject'])->toBe('Ana, tu carrito te espera')
        ->and($r['htmlContent'])->toBe('<p>Hola Ana</p>')
        ->and($r['textContent'])->toBe('Hola Ana')
        ->and($r['replyTo'])->toBe(['email' => 'ventas@tienda.co'])
        ->and($r['headers']['List-Unsubscribe'])->toBe('<https://go.test/u/abc>')
        ->and($r['headers']['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click')
        ->and($r['headers']['X-IGR-Message'])->toBe('msg_01JFPRUEBA0000000000000000')
        ->and($r['headers'])->not->toHaveKey('Message-ID');
});

it('Mailgun: envía el MIME entero a messages.mime del dominio de envío, sin rastreo de clics', function () {
    Http::fake(['api.mailgun.net/v3/mg.tienda.co/messages.mime' => Http::response(['id' => '<20261117.1@mg.tienda.co>', 'message' => 'Queued. Thank you.'])]);
    $account = $this->apiAccount('mailgun');
    $result = app(MailgunDriver::class)->send($account, $this->apiOutgoing());

    expect($result->ok)->toBeTrue()->and($result->providerMessageId)->toBe('20261117.1@mg.tienda.co');
    $r = apiMailRequests()[0];
    $parts = collect($r->data())->keyBy('name');
    expect($r->url())->toBe('https://api.mailgun.net/v3/mg.tienda.co/messages.mime')
        ->and($r->isMultipart())->toBeTrue()
        ->and($r->header('Authorization'))->toBe(['Basic '.base64_encode('api:clave-mailgun-de-prueba')])
        ->and($parts['to']['contents'])->toBe('ana@ejemplo.com')
        ->and($parts['o:tracking-clicks']['contents'])->toBe('no')
        ->and($parts['o:tracking-opens']['contents'])->toBe('yes')
        ->and($parts['v:igr-message']['contents'])->toBe('msg_01JFPRUEBA0000000000000000')
        ->and((string) $parts['message']['contents'])->toContain('List-Unsubscribe: <https://go.test/u/abc>')
        ->and((string) $parts['message']['contents'])->toContain('Reply-To: ventas@tienda.co')
        ->and((string) $parts['message']['contents'])->toContain('Message-ID: <msg_01jfprueba0000000000000000@tienda.co>');

    // La región de la UE va a api.eu.mailgun.net.
    Http::fake(['api.eu.mailgun.net/*' => Http::response(['id' => '<eu.1@mg.tienda.co>'])]);
    $eu = $this->apiAccount('mailgun', ['region' => 'eu']);
    expect(app(MailgunDriver::class)->send($eu, $this->apiOutgoing())->providerMessageId)->toBe('eu.1@mg.tienda.co');
});

it('Postmark: el marketing va por el stream de Broadcast y lo transaccional por outbound, con TrackLinks None', function () {
    Http::fake(['api.postmarkapp.com/email' => Http::response(['ErrorCode' => 0, 'Message' => 'OK', 'MessageID' => 'b7bc2f4a-e38e-4336-af7d-e6c392c2f817', 'To' => 'ana@ejemplo.com'])]);
    $account = $this->apiAccount('postmark');
    $driver = app(PostmarkDriver::class);
    expect($driver->send($account, $this->apiOutgoing())->providerMessageId)->toBe('b7bc2f4a-e38e-4336-af7d-e6c392c2f817');
    $driver->send($account, $this->apiOutgoing(false));

    [$marketing, $transactional] = apiMailRequests();
    expect($marketing->url())->toBe('https://api.postmarkapp.com/email')
        ->and($marketing->header('X-Postmark-Server-Token'))->toBe(['token-servidor-postmark'])
        ->and($marketing['From'])->toBe('Pinturas La 14 <hola@tienda.co>')
        ->and($marketing['To'])->toBe('ana@ejemplo.com')
        ->and($marketing['HtmlBody'])->toBe('<p>Hola Ana</p>')
        ->and($marketing['TextBody'])->toBe('Hola Ana')
        ->and($marketing['ReplyTo'])->toBe('ventas@tienda.co')
        ->and($marketing['TrackLinks'])->toBe('None')
        ->and($marketing['TrackOpens'])->toBeTrue()
        ->and($marketing['MessageStream'])->toBe('broadcast')
        ->and($marketing['Metadata'])->toBe(['igr_message' => 'msg_01JFPRUEBA0000000000000000'])
        ->and(collect($marketing['Headers'])->firstWhere('Name', 'List-Unsubscribe'))->toBe(['Name' => 'List-Unsubscribe', 'Value' => '<https://go.test/u/abc>'])
        ->and($transactional['MessageStream'])->toBe('outbound');

    // Sin stream de Broadcast, el marketing no sale (y no se reintenta): lo dice en palabras.
    $none = $this->apiAccount('postmark', ['marketing_stream' => null]);
    $result = $driver->send($none, $this->apiOutgoing());
    expect($result->ok)->toBeFalse()->and($result->retryable)->toBeFalse()->and($result->errorCode)->toBe('postmark_no_broadcast')
        ->and($result->error)->toContain('Broadcast');
    expect(apiMailRequests())->toHaveCount(2);
});

it('Resend: envía con la clave de idempotencia del mensaje y la etiqueta del hub', function () {
    Http::fake(['api.resend.com/emails' => Http::response(['id' => '49a3999c-0ce1-4ea6-ab68-afcd6dc2e794'])]);
    $account = $this->apiAccount('resend');
    expect(app(ResendDriver::class)->send($account, $this->apiOutgoing())->providerMessageId)->toBe('49a3999c-0ce1-4ea6-ab68-afcd6dc2e794');

    $r = apiMailRequests()[0];
    expect($r->url())->toBe('https://api.resend.com/emails')
        ->and($r->header('Authorization'))->toBe(['Bearer re_clave_de_prueba'])
        ->and($r->header('Idempotency-Key'))->toBe(['msg_01JFPRUEBA0000000000000000'])
        ->and($r['from'])->toBe('Pinturas La 14 <hola@tienda.co>')
        ->and($r['to'])->toBe(['ana@ejemplo.com'])
        ->and($r['html'])->toBe('<p>Hola Ana</p>')
        ->and($r['text'])->toBe('Hola Ana')
        ->and($r['reply_to'])->toBe('ventas@tienda.co')
        ->and($r['headers']['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click')
        ->and($r['tags'])->toBe([['name' => 'igr_message', 'value' => 'msg_01JFPRUEBA0000000000000000']]);
});

it('SendGrid: envía por /v3/mail/send con clics y suscripción apagados y toma el X-Message-Id', function () {
    Http::fake(['api.sendgrid.com/v3/mail/send' => Http::response('', 202, ['X-Message-Id' => 'W2i3Fo8VQ5i8wQ1xFz3jXg'])]);
    $account = $this->apiAccount('sendgrid');
    expect(app(SendGridDriver::class)->send($account, $this->apiOutgoing())->providerMessageId)->toBe('W2i3Fo8VQ5i8wQ1xFz3jXg');

    $r = apiMailRequests()[0];
    expect($r->url())->toBe('https://api.sendgrid.com/v3/mail/send')
        ->and($r->header('Authorization'))->toBe(['Bearer SG.clave-de-prueba'])
        ->and($r['personalizations'])->toBe([['to' => [['email' => 'ana@ejemplo.com']]]])
        ->and($r['from'])->toBe(['email' => 'hola@tienda.co', 'name' => 'Pinturas La 14'])
        ->and($r['reply_to'])->toBe(['email' => 'ventas@tienda.co'])
        ->and($r['content'])->toBe([['type' => 'text/plain', 'value' => 'Hola Ana'], ['type' => 'text/html', 'value' => '<p>Hola Ana</p>']])
        ->and($r['headers']['List-Unsubscribe'])->toBe('<https://go.test/u/abc>')
        ->and($r['custom_args'])->toBe(['igr_message' => 'msg_01JFPRUEBA0000000000000000'])
        ->and($r['tracking_settings']['click_tracking'])->toBe(['enable' => false, 'enable_text' => false])
        ->and($r['tracking_settings']['subscription_tracking'])->toBe(['enable' => false])
        ->and($r['tracking_settings']['open_tracking'])->toBe(['enable' => true]);
});

it('con provider_opens apagado ningún proveedor rastrea aperturas', function () {
    config(['igr-messaging.email_api.provider_opens' => false]);
    Http::fake([
        'api.mailgun.net/*' => Http::response(['id' => '<1@mg.tienda.co>']),
        'api.postmarkapp.com/*' => Http::response(['ErrorCode' => 0, 'MessageID' => 'pm-1']),
        'api.sendgrid.com/*' => Http::response('', 202, ['X-Message-Id' => 'sg-1']),
    ]);
    app(MailgunDriver::class)->send($this->apiAccount('mailgun'), $this->apiOutgoing());
    app(PostmarkDriver::class)->send($this->apiAccount('postmark'), $this->apiOutgoing());
    app(SendGridDriver::class)->send($this->apiAccount('sendgrid'), $this->apiOutgoing());
    [$mailgun, $postmark, $sendgrid] = apiMailRequests();
    expect(collect($mailgun->data())->firstWhere('name', 'o:tracking-opens')['contents'])->toBe('no')
        ->and($postmark['TrackOpens'])->toBeFalse()
        ->and($sendgrid['tracking_settings']['open_tracking'])->toBe(['enable' => false]);
});

it('los adjuntos salen en base64 con su nombre y tipo en las cinco API', function () {
    Http::fake([
        'api.brevo.com/*' => Http::response(['messageId' => '<b@x>'], 201),
        'api.mailgun.net/*' => Http::response(['id' => '<m@x>']),
        'api.postmarkapp.com/*' => Http::response(['ErrorCode' => 0, 'MessageID' => 'p']),
        'api.resend.com/*' => Http::response(['id' => 'r']),
        'api.sendgrid.com/*' => Http::response('', 202, ['X-Message-Id' => 's']),
    ]);
    $pdf = base64_encode('%PDF-1.4 factura');
    foreach (['brevo' => BrevoDriver::class, 'mailgun' => MailgunDriver::class, 'postmark' => PostmarkDriver::class, 'resend' => ResendDriver::class, 'sendgrid' => SendGridDriver::class] as $provider => $class) {
        $account = $this->apiAccount($provider);
        $out = $this->apiOutgoing(false);
        $email = ApiEmail::fromEmail(EmailBuilder::build($account, $out)->attach('%PDF-1.4 factura', 'factura.pdf', 'application/pdf'));
        expect(app($class)->sendEmail($account, $out, $email)->ok)->toBeTrue();
    }
    [$brevo, $mailgun, $postmark, $resend, $sendgrid] = apiMailRequests();
    expect($brevo['attachment'])->toBe([['content' => $pdf, 'name' => 'factura.pdf']])
        ->and((string) collect($mailgun->data())->firstWhere('name', 'message')['contents'])->toContain('filename=factura.pdf')
        ->and($postmark['Attachments'])->toBe([['Name' => 'factura.pdf', 'Content' => $pdf, 'ContentType' => 'application/pdf']])
        ->and($resend['attachments'])->toBe([['filename' => 'factura.pdf', 'content' => $pdf, 'content_type' => 'application/pdf']])
        ->and($sendgrid['attachments'])->toBe([['content' => $pdf, 'filename' => 'factura.pdf', 'type' => 'application/pdf', 'disposition' => 'attachment']]);
});

dataset('apiMailUrls', [
    'brevo' => ['brevo', 'api.brevo.com/*'],
    'mailgun' => ['mailgun', 'api.mailgun.net/*'],
    'postmark' => ['postmark', 'api.postmarkapp.com/*'],
    'resend' => ['resend', 'api.resend.com/*'],
    'sendgrid' => ['sendgrid', 'api.sendgrid.com/*'],
]);

it('la clave mala no se reintenta y lo dice en palabras', function (string $provider, string $url) {
    Http::fake([$url => Http::response(['message' => 'Key not found', 'Message' => 'Bad token', 'errors' => [['message' => 'Unauthorized']]], 401)]);
    $result = app(DriverRegistry::class)->for($provider)->send($this->apiAccount($provider), $this->apiOutgoing());
    expect($result->ok)->toBeFalse()->and($result->retryable)->toBeFalse()
        ->and($result->error)->toStartWith('La clave ya no sirve o no tiene permiso para enviar.');
})->with('apiMailUrls');

it('el límite de velocidad, un 5xx y la red caída se reintentan', function (string $provider, string $url) {
    $driver = app(DriverRegistry::class)->for($provider);
    $account = $this->apiAccount($provider);
    Http::fake([$url => Http::sequence()->push(['message' => 'Too many requests'], 429)->push(['message' => 'Internal error'], 503)->pushFailedConnection()]);
    foreach ([429, 503, 'red'] as $case) {
        $result = $driver->send($account, $this->apiOutgoing());
        expect($result->ok)->toBeFalse()->and($result->retryable)->toBeTrue($provider.' '.$case);
    }
    expect($result->errorCode)->toBe('connection');
})->with('apiMailUrls');

it('el remitente o el dominio sin verificar no se reintenta y dice qué hacer', function (string $provider, int $status, array $body) {
    Http::fake(['*' => Http::response($body, $status)]);
    $result = app(DriverRegistry::class)->for($provider)->send($this->apiAccount($provider), $this->apiOutgoing());
    expect($result->ok)->toBeFalse()->and($result->retryable)->toBeFalse()
        ->and($result->errorCode)->toStartWith('domain_not_verified')
        ->and(mb_strlen((string) $result->errorCode))->toBeLessThanOrEqual(40)
        ->and($result->error)->toContain('no está verificado')
        // El detalle del proveedor va, pero sin el correo en claro.
        ->and($result->error)->not->toContain('hola@tienda.co');
})->with([
    'brevo' => ['brevo', 400, ['code' => 'invalid_parameter', 'message' => 'Sending has been rejected because the sender you used hola@tienda.co is not valid. Validate your sender or authenticate your domain']],
    'mailgun' => ['mailgun', 404, ['message' => 'Domain not found: mg.tienda.co']],
    'postmark' => ['postmark', 422, ['ErrorCode' => 400, 'Message' => "The 'From' address you supplied (hola@tienda.co) is not a Sender Signature on your account."]],
    'resend' => ['resend', 403, ['statusCode' => 403, 'name' => 'validation_error', 'message' => 'The tienda.co domain is not verified. Please, add and verify your domain on https://resend.com/domains']],
    'sendgrid' => ['sendgrid', 403, ['errors' => [['message' => 'The from address does not match a verified Sender Identity. Mail cannot be sent until this error is resolved.', 'field' => 'from']]]],
]);

it('un dato que el proveedor rechaza no se reintenta y deja su motivo y su código', function () {
    Http::fake(['api.postmarkapp.com/*' => Http::response(['ErrorCode' => 300, 'Message' => 'Invalid email request'], 422)]);
    $result = app(PostmarkDriver::class)->send($this->apiAccount('postmark'), $this->apiOutgoing());
    expect($result->retryable)->toBeFalse()->and($result->errorCode)->toBe('300')->and($result->error)->toBe('Invalid email request');

    // Resend con la misma clave de idempotencia aún procesando: se reintenta.
    Http::fake(['api.resend.com/*' => Http::response(['name' => 'concurrent_idempotent_requests', 'message' => 'Same idempotency key'], 409)]);
    expect(app(ResendDriver::class)->send($this->apiAccount('resend'), $this->apiOutgoing())->retryable)->toBeTrue();
});

it('Resend: la misma clave con otro contenido (409 invalid_idempotent_request) no se reintenta', function () {
    Http::fake(['api.resend.com/*' => Http::response(['statusCode' => 409, 'name' => 'invalid_idempotent_request', 'message' => 'Same idempotency key used with a different request payload'], 409)]);
    $result = app(ResendDriver::class)->send($this->apiAccount('resend'), $this->apiOutgoing());
    expect($result->ok)->toBeFalse()->and($result->retryable)->toBeFalse()->and($result->retryAt)->toBeNull()
        ->and($result->errorCode)->toBe('invalid_idempotent_request')
        ->and($result->error)->toContain('otro contenido');
});

it('Resend: el tope del día espera a la medianoche UTC, el del mes no se reintenta y el de velocidad sí', function () {
    Http::fake(['api.resend.com/*' => Http::sequence()
        ->push(['statusCode' => 429, 'name' => 'daily_quota_exceeded', 'message' => 'You have reached your daily email sending quota.'], 429)
        ->push(['statusCode' => 429, 'name' => 'monthly_quota_exceeded', 'message' => 'You have reached your monthly email sending quota.'], 429)
        ->push(['statusCode' => 429, 'name' => 'rate_limit_exceeded', 'message' => 'Too many requests.'], 429)]);
    $driver = app(ResendDriver::class);
    $account = $this->apiAccount('resend');
    [$daily, $monthly, $rate] = [$driver->send($account, $this->apiOutgoing()), $driver->send($account, $this->apiOutgoing()), $driver->send($account, $this->apiOutgoing())];

    // 10:00 en Bogotá son las 15:00 UTC: el tope se renueva a las 00:00 UTC del día siguiente (19:00 en Bogotá).
    expect($daily->ok)->toBeFalse()->and($daily->retryable)->toBeTrue()->and($daily->errorCode)->toBe('daily_quota_exceeded')
        ->and($daily->retryAt?->toIso8601String())->toBe('2026-11-18T00:00:00+00:00')
        ->and($daily->error)->toContain('tope de correos del día');
    expect($monthly->retryable)->toBeFalse()->and($monthly->retryAt)->toBeNull()->and($monthly->errorCode)->toBe('monthly_quota_exceeded')
        ->and($monthly->error)->toContain('sube de plan');
    expect($rate->retryable)->toBeTrue()->and($rate->retryAt)->toBeNull();
});

it('sin la clave guardada no llama al proveedor', function () {
    Http::fake();
    $result = app(BrevoDriver::class)->send($this->apiAccount('brevo', ['api_key' => null]), $this->apiOutgoing());
    expect($result->ok)->toBeFalse()->and($result->errorCode)->toBe('not_configured');
    Http::assertNothingSent();
});
