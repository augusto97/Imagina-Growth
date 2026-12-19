<?php

use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\ApiEmailFixtures;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.58.0: conectar el correo con la cuenta propia del cliente en Brevo, Mailgun, Postmark, Resend o SendGrid
 * (`POST channels/email/api`): la clave se prueba con una lectura barata, el aviso de entregas y rebotes se registra
 * por la API del proveedor y la cuenta queda activa cuando el proveedor dice que el dominio está verificado y hay DMARC.
 */

uses(MessagingFixtures::class, ApiEmailFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->sendGridKeys();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->apiMailDns();
});

/** @param array<string, mixed> $extra */
function apiConnect($test, string $provider, string $key, array $extra = []): TestResponse
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/channels/email/api", [
        'provider' => $provider, 'api_key' => $key, 'from_email' => 'hola@tienda.co', 'from_name' => 'Pinturas La 14', 'reply_to' => 'ventas@tienda.co',
    ] + $extra);
}

function apiByPublicId(string $publicId): ChannelAccount
{
    return ChannelAccount::withoutWorkspaceScope()->findOrFail(PrefixedId::decode(ChannelAccount::ID_PREFIX, $publicId));
}

/** @return list<Request> */
function apiConnectRequests(string $contains): array
{
    return array_values(array_filter(array_map(fn (array $p) => $p[0], Http::recorded()->all()), fn (Request $r) => str_contains($r->url(), $contains)));
}

it('solo quien administra el espacio de trabajo conecta y valida los campos', function () {
    Http::fake();
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->postJson("{$this->api}/channels/email/api", ['provider' => 'brevo', 'api_key' => 'xkeysib-1234567890', 'from_email' => 'hola@tienda.co', 'from_name' => 'P'])->assertForbidden();

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/email/api", ['provider' => 'ses', 'api_key' => 'x', 'from_email' => 'no-es', 'from_name' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors(['provider', 'api_key', 'from_email', 'from_name']);
    apiConnect($this, 'mailgun', 'clave-mailgun-1234')->assertUnprocessable()->assertJsonValidationErrors(['signing_key']);
    apiConnect($this, 'mailgun', 'clave-mailgun-1234', ['signing_key' => 'firma-mailgun-1234', 'sending_domain' => 'mg.otra.co'])->assertUnprocessable()->assertJsonValidationErrors(['sending_domain']);
    apiConnect($this, 'mailgun', 'clave-mailgun-1234', ['signing_key' => 'firma-mailgun-1234', 'region' => 'asia'])->assertUnprocessable()->assertJsonValidationErrors(['region']);
    apiConnect($this, 'resend', 're_clave_1234567', ['webhook_secret' => 'no-es-un-secreto'])->assertUnprocessable()->assertJsonValidationErrors(['webhook_secret']);
    Http::assertNothingSent();
    expect(ChannelAccount::withoutWorkspaceScope()->whereIn('provider', ['brevo', 'mailgun', 'resend'])->count())->toBe(0);
});

it('Brevo: prueba la clave, registra el aviso con su token y se activa con el dominio verificado y DMARC', function () {
    Http::fake([
        'api.brevo.com/v3/account' => Http::response(['email' => 'dueno@tienda.co', 'plan' => [['type' => 'free']]]),
        'api.brevo.com/v3/webhooks' => Http::response(['id' => 99], 201),
        'api.brevo.com/v3/senders/domains/tienda.co' => Http::response(['domain' => 'tienda.co', 'verified' => true, 'authenticated' => true]),
    ]);
    $res = apiConnect($this, 'brevo', 'xkeysib-clave-real-1234567890', ['display_name' => 'Correo de la tienda'])->assertCreated();
    $account = apiByPublicId($res->json('data.id'));
    $url = 'https://go.test/webhooks/email/brevo/'.$account->publicId();

    expect($res->json('data'))->toMatchArray(['provider' => 'brevo', 'channel' => 'email', 'status' => 'active', 'display_name' => 'Correo de la tienda',
        'from_email' => 'hola@tienda.co', 'domain' => 'tienda.co', 'webhook_url' => $url, 'webhook_ready' => true, 'last_error' => null, 'warmup' => null])
        ->and($res->json('dns'))->toHaveCount(1)
        ->and($res->json('dns.0'))->toMatchArray(['type' => 'TXT', 'name' => '_dmarc.tienda.co', 'purpose' => 'dmarc', 'required' => true, 'ok' => true])
        ->and($res->json('provider_domain'))->toBe(['verified' => true, 'message' => null])
        ->and($res->json('webhook'))->toBe(['ready' => true, 'registered' => true, 'url' => $url, 'needs_manual' => false, 'problem' => null])
        // Ni la clave ni el token del aviso salen en la respuesta.
        ->and($res->getContent())->not->toContain('xkeysib-clave-real')->not->toContain((string) $account->credential('webhook_token'));

    expect($account->credential('api_key'))->toBe('xkeysib-clave-real-1234567890')
        ->and($account->credential('webhook_id'))->toBe('99')
        ->and(strlen((string) $account->credential('webhook_token')))->toBe(48)
        ->and((string) DB::table('channel_accounts')->where('id', $account->id)->value('config'))->not->toContain('xkeysib');

    $hook = apiConnectRequests('/v3/webhooks')[0];
    expect($hook->method())->toBe('POST')
        ->and($hook->header('api-key'))->toBe(['xkeysib-clave-real-1234567890'])
        ->and($hook['url'])->toBe($url)
        ->and($hook['type'])->toBe('transactional')
        ->and($hook['events'])->toBe(['delivered', 'hardBounce', 'softBounce', 'spam', 'opened', 'blocked', 'invalid'])
        ->and($hook['auth'])->toBe(['type' => 'bearer', 'token' => $account->credential('webhook_token')])
        ->and($hook['headers'])->toBe([['key' => 'X-IGR-Webhook-Token', 'value' => $account->credential('webhook_token')]]);

    $log = DB::table('audit_logs')->where('action', 'channel.created')->where('subject_id', $account->id)->first();
    expect(json_decode((string) $log->changes, true))->toMatchArray(['provider' => 'brevo', 'webhook' => true])
        ->and((string) $log->changes)->not->toContain('xkeysib');
});

it('sin DMARC o con el dominio sin verificar en el proveedor queda pendiente; dns lo revisa otra vez y lo activa', function () {
    $this->apiMailDns(false);
    Http::fake([
        'api.brevo.com/v3/account' => Http::response(['email' => 'dueno@tienda.co']),
        'api.brevo.com/v3/webhooks' => Http::response(['id' => 5], 201),
        'api.brevo.com/v3/senders/domains/tienda.co' => Http::sequence()
            ->push(['domain' => 'tienda.co', 'verified' => false, 'authenticated' => false])
            ->push(['domain' => 'tienda.co', 'verified' => false, 'authenticated' => false])
            ->push(['domain' => 'tienda.co', 'verified' => true, 'authenticated' => true]),
    ]);
    $res = apiConnect($this, 'brevo', 'xkeysib-clave-real-1234567890')->assertCreated();
    expect($res->json('data.status'))->toBe('pending')
        ->and($res->json('dns.0.ok'))->toBeFalse()
        ->and($res->json('provider_domain.verified'))->toBeFalse()
        ->and($res->json('provider_domain.message'))->toContain('Autentica tienda.co en Brevo');
    $id = $res->json('data.id');

    // Con DMARC pero el proveedor todavía sin verificar: sigue pendiente.
    $this->apiMailDns(true);
    $dns = $this->actingAs($this->owner)->getJson("{$this->api}/channels/{$id}/dns")->assertOk();
    expect($dns->json('verified'))->toBeFalse()->and($dns->json('data.status'))->toBe('pending')
        ->and($dns->json('ses_status'))->toBeNull()
        ->and($dns->json('records.0.ok'))->toBeTrue();

    $dns = $this->actingAs($this->owner)->getJson("{$this->api}/channels/{$id}/dns")->assertOk();
    expect($dns->json('verified'))->toBeTrue()
        ->and($dns->json('data.status'))->toBe('active')
        ->and($dns->json('provider_domain'))->toBe(['verified' => true, 'message' => null])
        // Sin calentamiento: es solo de SES.
        ->and($dns->json('data.warmup'))->toBeNull();
    expect(apiByPublicId($id)->warmup_started_at)->toBeNull();
});

it('la clave mala responde 422 en api_key y no crea la cuenta', function (string $provider, string $url, int $status, array $body, array $extra) {
    Http::fake([$url => Http::response($body, $status)]);
    $res = apiConnect($this, $provider, 'clave-mala-1234567890', $extra)->assertUnprocessable()->assertJsonValidationErrors(['api_key']);
    expect($res->json('errors.api_key.0'))->not->toBe('')
        ->and(ChannelAccount::withoutWorkspaceScope()->where('provider', $provider)->count())->toBe(0);
})->with([
    'brevo' => ['brevo', 'api.brevo.com/*', 401, ['code' => 'unauthorized', 'message' => 'Key not found'], []],
    'mailgun' => ['mailgun', 'api.mailgun.net/*', 401, ['message' => 'Invalid private key'], ['signing_key' => 'firma-mailgun-1234']],
    'postmark' => ['postmark', 'api.postmarkapp.com/*', 401, ['ErrorCode' => 10, 'Message' => 'Bad or missing Server API token.'], []],
    'resend' => ['resend', 'api.resend.com/*', 400, ['name' => 'validation_error', 'message' => 'API key is invalid'], []],
    'sendgrid' => ['sendgrid', 'api.sendgrid.com/*', 401, ['errors' => [['message' => 'authorization required']]], []],
]);

it('Brevo con la IP del servidor bloqueada lo dice; SendGrid sin Mail Send también', function () {
    Http::fake([
        'api.brevo.com/*' => Http::response(['code' => 'unauthorized', 'message' => 'We have detected you are using an unrecognised IP address 1.2.3.4'], 401),
        'api.sendgrid.com/v3/scopes' => Http::response(['scopes' => ['stats.read']]),
    ]);
    expect(apiConnect($this, 'brevo', 'xkeysib-1234567890')->assertUnprocessable()->json('errors.api_key.0'))->toContain('IP autorizadas');
    expect(apiConnect($this, 'sendgrid', 'SG.clave-1234567890')->assertUnprocessable()->json('errors.api_key.0'))->toContain('Mail Send');
});

it('Mailgun: revisa el dominio de envío en la región, registra el aviso y el dominio que no está en la cuenta va a from_email', function () {
    Http::fake([
        'api.eu.mailgun.net/v4/domains/mg.tienda.co' => Http::response(['domain' => ['name' => 'mg.tienda.co', 'state' => 'active']]),
        'api.eu.mailgun.net/v4/domains/mg.tienda.co/webhooks' => Http::response(['message' => 'Webhook has been created']),
        'api.mailgun.net/v4/domains/tienda.co' => Http::response(['message' => 'Domain not found'], 404),
    ]);
    apiConnect($this, 'mailgun', 'clave-mailgun-1234', ['signing_key' => 'firma-mailgun-1234'])->assertUnprocessable()->assertJsonValidationErrors(['from_email']);

    $res = apiConnect($this, 'mailgun', 'clave-mailgun-1234', ['signing_key' => 'firma-mailgun-1234', 'region' => 'eu', 'sending_domain' => 'MG.tienda.co'])->assertCreated();
    $account = apiByPublicId($res->json('data.id'));
    expect($res->json('data.status'))->toBe('active')
        ->and($res->json('webhook.registered'))->toBeTrue()
        ->and($account->credential('region'))->toBe('eu')
        ->and($res->json('data.region'))->toBe('eu')
        ->and($account->credential('mailgun_domain'))->toBe('mg.tienda.co')
        ->and($account->credential('signing_key'))->toBe('firma-mailgun-1234');
    $hook = apiConnectRequests('/webhooks')[0];
    expect($hook->method())->toBe('POST')
        ->and($hook->header('Authorization'))->toBe(['Basic '.base64_encode('api:clave-mailgun-1234')])
        ->and($hook->body())->toBe('url='.rawurlencode('https://go.test/webhooks/email/mailgun/'.$account->publicId())
            .'&event_types=delivered&event_types=permanent_fail&event_types=complained&event_types=opened');
});

it('Postmark: toma el stream de Broadcast, registra un aviso con usuario y clave por stream y se activa con DMARC aunque no pueda ver el dominio', function () {
    Http::fake([
        'api.postmarkapp.com/message-streams*' => Http::response(['TotalCount' => 2, 'MessageStreams' => [
            ['ID' => 'outbound', 'Name' => 'Default Transactional Stream', 'MessageStreamType' => 'Transactional'],
            ['ID' => 'boletines', 'Name' => 'Boletines', 'MessageStreamType' => 'Broadcasts'],
        ]]),
        'api.postmarkapp.com/webhooks' => Http::sequence()->push(['ID' => 1234])->push(['ID' => 1235]),
    ]);
    apiConnect($this, 'postmark', 'token-servidor-1234', ['marketing_stream' => 'no-existe'])->assertUnprocessable()->assertJsonValidationErrors(['marketing_stream']);

    $res = apiConnect($this, 'postmark', 'token-servidor-1234')->assertCreated();
    $account = apiByPublicId($res->json('data.id'));
    expect($res->json('data.status'))->toBe('active')
        ->and($res->json('provider_domain.verified'))->toBeNull()
        ->and($res->json('provider_domain.message'))->toContain('Sender Signatures')
        ->and($res->json('webhook.registered'))->toBeTrue()
        ->and($account->credential('marketing_stream'))->toBe('boletines')
        ->and($account->config['webhook_ids'])->toBe(['outbound' => '1234', 'boletines' => '1235']);
    [$outbound, $broadcast] = apiConnectRequests('/webhooks');
    expect($outbound['MessageStream'])->toBe('outbound')->and($broadcast['MessageStream'])->toBe('boletines')
        ->and($outbound['Url'])->toBe('https://go.test/webhooks/email/postmark/'.$account->publicId())
        ->and($outbound['HttpAuth'])->toBe(['Username' => $account->credential('webhook_user'), 'Password' => $account->credential('webhook_password')])
        ->and($outbound['Triggers']['Click'])->toBe(['Enabled' => false])
        ->and($outbound['Triggers']['Open'])->toBe(['Enabled' => true, 'PostFirstOpenOnly' => false])
        ->and($outbound['Triggers']['Bounce']['Enabled'])->toBeTrue()
        ->and($outbound['Triggers']['SpamComplaint']['Enabled'])->toBeTrue()
        // La baja desde el enlace de Postmark (Broadcast) solo llega por este aviso.
        ->and($outbound['Triggers']['SubscriptionChange'])->toBe(['Enabled' => true])
        ->and($broadcast['Triggers']['SubscriptionChange'])->toBe(['Enabled' => true]);
});

it('Resend con acceso completo: crea el aviso y guarda su secreto de firma; avisa si el rastreo de clics del dominio está encendido', function () {
    $secret = 'whsec_'.base64_encode(random_bytes(24));
    Http::fake([
        'api.resend.com/domains*' => Http::response(['object' => 'list', 'data' => [['id' => 'd91cd9bd', 'name' => 'tienda.co', 'status' => 'verified', 'region' => 'us-east-1', 'click_tracking' => true]]]),
        'api.resend.com/webhooks' => Http::response(['object' => 'webhook', 'id' => '4dd369bc-aa82-4ff3-97de-514ae3000ee0', 'signing_secret' => $secret], 201),
    ]);
    $res = apiConnect($this, 'resend', 're_clave_completa_123')->assertCreated();
    $account = apiByPublicId($res->json('data.id'));
    expect($res->json('data.status'))->toBe('active')
        ->and($res->json('provider_domain.verified'))->toBeTrue()
        ->and($res->json('provider_domain.message'))->toContain('Click tracking')
        ->and($res->json('webhook'))->toMatchArray(['registered' => true, 'ready' => true, 'needs_manual' => false])
        ->and($account->credential('webhook_secret'))->toBe($secret)
        ->and($res->getContent())->not->toContain($secret);
    $hook = apiConnectRequests('/webhooks')[0];
    expect($hook['endpoint'])->toBe('https://go.test/webhooks/email/resend/'.$account->publicId())
        ->and($hook['events'])->toBe(['email.delivered', 'email.bounced', 'email.complained', 'email.opened', 'email.failed', 'email.suppressed']);
});

it('Resend con una clave que solo envía: el aviso se crea a mano y su secreto se pega después', function () {
    Http::fake(['api.resend.com/domains*' => Http::response(['statusCode' => 401, 'name' => 'restricted_api_key', 'message' => 'This API key is restricted to only send emails'], 401)]);
    $res = apiConnect($this, 'resend', 're_solo_envio_12345')->assertCreated();
    $id = $res->json('data.id');
    $url = 'https://go.test/webhooks/email/resend/'.$id;
    expect($res->json('webhook'))->toMatchArray(['registered' => false, 'ready' => false, 'needs_manual' => true, 'url' => $url])
        ->and($res->json('webhook.problem'))->toContain('Signing secret')
        ->and($res->json('data.last_error'))->toBe($res->json('webhook.problem'))
        ->and($res->json('data.webhook_ready'))->toBeFalse()
        ->and($res->json('provider_domain.verified'))->toBeNull()
        // Con DMARC y sin forma de preguntarle a Resend por el dominio, ya puede enviar.
        ->and($res->json('data.status'))->toBe('active');
    expect(apiConnectRequests('/webhooks'))->toBe([]);

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$id}/webhook-secret", ['secret' => 'whsec_corto'])->assertUnprocessable()->assertJsonValidationErrors(['secret']);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->email->publicId()}/webhook-secret", ['secret' => $this::RESEND_SECRET])->assertUnprocessable()->assertJsonValidationErrors(['secret']);
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->postJson("{$this->api}/channels/{$id}/webhook-secret", ['secret' => $this::RESEND_SECRET])->assertForbidden();

    $ok = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$id}/webhook-secret", ['secret' => ' '.$this::RESEND_SECRET.' '])->assertOk();
    expect($ok->json('data.webhook_ready'))->toBeTrue()->and($ok->json('data.last_error'))->toBeNull()
        ->and($ok->getContent())->not->toContain($this::RESEND_SECRET)
        ->and(apiByPublicId($id)->credential('webhook_secret'))->toBe($this::RESEND_SECRET);

    // «Comprobar conexión» ya no lo da por problema.
    $sync = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$id}/sync")->assertOk();
    expect($sync->json('webhook'))->toMatchArray(['registered' => false, 'ready' => true, 'needs_manual' => true, 'problem' => null])
        ->and($sync->json('templates'))->toBe(0)->and($sync->json('data.last_error'))->toBeNull();
});

it('SendGrid: crea el Event Webhook, activa la firma y guarda la llave pública; si la firma falla, «Comprobar conexión» solo la reintenta', function () {
    Http::fake([
        'api.sendgrid.com/v3/scopes' => Http::response(['scopes' => ['mail.send', 'user.webhooks.event.settings.create', 'whitelabel.read']]),
        'api.sendgrid.com/v3/user/webhooks/event/settings' => Http::response(['id' => 'sgw-nuevo', 'enabled' => true], 201),
        'api.sendgrid.com/v3/user/webhooks/event/settings/signed/sgw-nuevo' => Http::sequence()
            ->push(['errors' => [['message' => 'internal error']]], 500)
            ->push(['id' => 'sgw-nuevo', 'public_key' => $this->sendGridPublic]),
        'api.sendgrid.com/v3/whitelabel/domains*' => Http::response([['id' => 1, 'domain' => 'tienda.co', 'valid' => true]]),
    ]);
    $res = apiConnect($this, 'sendgrid', 'SG.clave-1234567890')->assertCreated();
    $id = $res->json('data.id');
    expect($res->json('data.status'))->toBe('active')
        ->and($res->json('webhook'))->toMatchArray(['registered' => false, 'ready' => false])
        ->and($res->json('data.last_error'))->toContain('SendGrid')
        ->and(apiByPublicId($id)->credential('webhook_id'))->toBe('sgw-nuevo');
    $create = apiConnectRequests('/v3/user/webhooks/event/settings')[0];
    expect($create->method())->toBe('POST')
        ->and($create['url'])->toBe('https://go.test/webhooks/email/sendgrid/'.$id)
        ->and($create['friendly_name'])->toBe('Imagina Growth')
        ->and($create['click'])->toBeFalse()->and($create['open'])->toBeTrue()
        ->and($create['delivered'])->toBeTrue()->and($create['bounce'])->toBeTrue()->and($create['dropped'])->toBeTrue()->and($create['spam_report'])->toBeTrue();

    $sync = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$id}/sync")->assertOk();
    expect($sync->json('webhook'))->toMatchArray(['registered' => true, 'ready' => true, 'problem' => null])
        ->and($sync->json('data.last_error'))->toBeNull()
        ->and(apiByPublicId($id)->credential('webhook_public_key'))->toBe($this->sendGridPublic);
    // Un solo webhook creado: el segundo intento solo activó la firma.
    expect(array_filter(apiConnectRequests('/v3/user/webhooks/event/settings'), fn (Request $r) => $r->method() === 'POST'))->toHaveCount(1);
});

it('si el aviso no se registra la cuenta sigue para enviar con el problema, y «Comprobar conexión» lo reintenta', function () {
    Http::fake([
        'api.brevo.com/v3/account' => Http::response(['email' => 'dueno@tienda.co']),
        'api.brevo.com/v3/senders/domains/tienda.co' => Http::response(['verified' => true, 'authenticated' => true]),
        'api.brevo.com/v3/webhooks' => Http::sequence()->push(['code' => 'internal_error', 'message' => 'Oops'], 500)->push(['id' => 31], 201),
        'api.brevo.com/v3/webhooks/31' => Http::response(null, 204),
    ]);
    $res = apiConnect($this, 'brevo', 'xkeysib-clave-real-1234567890')->assertCreated();
    $id = $res->json('data.id');
    expect($res->json('data.status'))->toBe('active')
        ->and($res->json('webhook.registered'))->toBeFalse()
        ->and($res->json('webhook.problem'))->toContain('Comprobar conexión')
        ->and($res->json('data.last_error'))->toBe($res->json('webhook.problem'))
        ->and($res->json('data.webhook_ready'))->toBeFalse();

    $marketing = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($marketing)->postJson("{$this->api}/channels/{$id}/sync")->assertForbidden();
    $sync = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$id}/sync")->assertOk();
    expect($sync->json('webhook.registered'))->toBeTrue()->and($sync->json('data.last_error'))->toBeNull()
        ->and($sync->json('data.webhook_ready'))->toBeTrue()
        ->and($sync->json('verified'))->toBeTrue()
        ->and($sync->json('provider_domain.verified'))->toBeTrue();
    // Con el webhook ya creado, otro «Comprobar conexión» lo actualiza (PUT), no crea otro.
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$id}/sync")->assertOk();
    expect(collect(apiConnectRequests('/v3/webhooks'))->map(fn (Request $r) => $r->method().' '.parse_url($r->url(), PHP_URL_PATH))->all())
        ->toBe(['POST /v3/webhooks', 'POST /v3/webhooks', 'PUT /v3/webhooks/31']);
});

it('GET channels lista los proveedores por canal; SES solo con el correo de la plataforma', function () {
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk();
    expect($res->json('meta.providers.email'))->toBe(['ses', 'brevo', 'mailgun', 'postmark', 'resend', 'sendgrid', 'smtp'])
        ->and($res->json('meta.providers.sms'))->toBe(['twilio', 'infobip', 'bulkgate']);

    config(['igr-plans.default_plan' => 'diagnostico']);
    app(PlanResolver::class)->refreshAll();
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk();
    expect($res->json('meta.platform_email'))->toBeFalse()
        ->and($res->json('meta.providers.email'))->toBe(['brevo', 'mailgun', 'postmark', 'resend', 'sendgrid', 'smtp']);

    // Sin el correo de la plataforma igual se conecta la cuenta propia (como SMTP).
    Http::fake([
        'api.resend.com/domains*' => Http::response(['data' => [['name' => 'tienda.co', 'status' => 'verified']]]),
        'api.resend.com/webhooks' => Http::response(['id' => 'wh_9', 'signing_secret' => $this::RESEND_SECRET], 201),
    ]);
    apiConnect($this, 'resend', 're_clave_completa_123')->assertCreated();
});

it('«Probar» envía por la cuenta del proveedor y el mensaje queda con su ID', function () {
    Http::fake(['api.resend.com/emails' => Http::response(['id' => 're-prueba-1'])]);
    $account = $this->apiAccount('resend');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$account->publicId()}/test", ['to' => 'dueno@pinturas.co'])->assertOk();
    expect($res->json('message_id'))->toStartWith('msg_');
    $message = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('channel_account_id', $account->id)->sole());
    expect($message->provider)->toBe('resend')->and($message->provider_message_id)->toBe('re-prueba-1')->and($message->status)->toBe('sent');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.resend.com/emails' && $r['to'] === ['dueno@pinturas.co']);
});
