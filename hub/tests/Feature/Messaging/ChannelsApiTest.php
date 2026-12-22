<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\DnsResolver;
use App\Domain\Messaging\Support\SesClientFactory;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\SesV2\SesV2Client;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->api = "/api/w/{$this->ws->publicId()}";
});

function dnsAllOk(): void
{
    app()->instance(DnsResolver::class, new class extends DnsResolver
    {
        public function cname(string $name): array
        {
            return [explode('._domainkey.', $name)[0].'.dkim.amazonses.com'];
        }

        public function txt(string $name): array
        {
            return str_starts_with($name, '_dmarc.') ? ['v=DMARC1; p=none'] : ['v=spf1 include:amazonses.com ~all'];
        }
    });
}

it('el correo por SES pide los registros DKIM, SPF y DMARC y se activa al verificarlos', function () {
    $ses = $this->fakeSes();
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->postJson("{$this->api}/channels/email", ['provider' => 'ses', 'from_email' => 'hola@pinturas.co', 'from_name' => 'Pinturas'])->assertForbidden();

    // SES devuelve los tokens DKIM al crear la identidad.
    app()->instance(SesClientFactory::class, new class extends SesClientFactory
    {
        public function configured(): bool
        {
            return true;
        }

        public function make(): SesV2Client
        {
            $h = new MockHandler;
            // Una respuesta por llamada: antes de la identidad se prepara el configuration set (F5).
            foreach (range(1, 10) as $_) {
                $h->append(fn (CommandInterface $c) => new Result($c->getName() === 'CreateEmailIdentity'
                    ? ['DkimAttributes' => ['Tokens' => ['tok1', 'tok2', 'tok3'], 'Status' => 'PENDING']]
                    : ['DkimAttributes' => ['Tokens' => ['tok1', 'tok2', 'tok3'], 'Status' => 'SUCCESS']]));
            }

            return new SesV2Client(['version' => '2019-09-27', 'region' => 'us-east-1', 'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => $h]);
        }
    });
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/email", ['provider' => 'ses', 'from_email' => 'hola@pinturas.co', 'from_name' => 'Pinturas La 14'])->assertCreated();
    expect($res->json('data.status'))->toBe('pending')
        ->and(collect($res->json('dns'))->where('purpose', 'dkim')->pluck('name')->all())->toBe(['tok1._domainkey.pinturas.co', 'tok2._domainkey.pinturas.co', 'tok3._domainkey.pinturas.co'])
        ->and(collect($res->json('dns'))->firstWhere('purpose', 'dmarc')['name'])->toBe('_dmarc.pinturas.co');

    // Sin los registros, sigue pendiente; con ellos y SES en SUCCESS, se activa y empieza el calentamiento.
    $id = $res->json('data.id');
    app()->instance(DnsResolver::class, new class extends DnsResolver
    {
        public function cname(string $name): array
        {
            return [];
        }

        public function txt(string $name): array
        {
            return [];
        }
    });
    expect($this->actingAs($this->owner)->getJson("{$this->api}/channels/{$id}/dns")->json('verified'))->toBeFalse();
    dnsAllOk();
    $ok = $this->actingAs($this->owner)->getJson("{$this->api}/channels/{$id}/dns")->assertOk();
    expect($ok->json('verified'))->toBeTrue()->and($ok->json('data.status'))->toBe('active')
        ->and($ok->json('data.warmup.day'))->toBe(1)->and($ok->json('data.warmup.limit'))->toBe(50);
});

// Embedded Signup (con un clic) se prueba en tests/Feature/Connections/WhatsAppSignupTest.php.
it('conecta WhatsApp oficial a mano, sincroniza plantillas y no repite el número', function () {
    Http::fake([
        'graph.test/v27.0/444444*' => Http::response(['display_phone_number' => '+57 301 4444444', 'verified_name' => 'Pinturas', 'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_1K']),
        'graph.test/v27.0/333333/message_templates*' => Http::response(['data' => [['id' => '55', 'name' => 'bienvenida', 'language' => 'es', 'category' => 'MARKETING', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}']]]]]),
        'graph.test/v27.0/555555*' => Http::response(['error' => ['message' => 'Invalid OAuth access token']], 401),
    ]);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/embedded-signup", ['code' => 'abc', 'waba_id' => '333333', 'phone_number_id' => '444444'])->assertNotFound();
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/manual", ['waba_id' => '333333', 'phone_number_id' => '444444', 'access_token' => 'EAAB-negocio-'.str_repeat('x', 20)])->assertCreated();
    expect($res->json('data'))->toMatchArray(['provider' => 'meta_cloud', 'status' => 'active', 'identity' => '+57 301 4444444', 'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_1K'])
        ->and($res->getContent())->not->toContain('EAAB-negocio');
    expect(WaTemplate::withoutWorkspaceScope()->where('name', 'bienvenida')->value('status'))->toBe('APPROVED');

    // El mismo número en el mismo negocio es volver a conectarlo (0.77.0): la misma cuenta. En otro negocio, no se deja.
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/manual", ['waba_id' => '333333', 'phone_number_id' => '444444', 'access_token' => str_repeat('x', 30)])->assertCreated()->assertJsonPath('data.id', $res->json('data.id'));
    $other = $this->workspaceFor($this->owner, 'Otro negocio');
    $this->actingAs($this->owner)->postJson("/api/w/{$other->publicId()}/channels/whatsapp/manual", ['waba_id' => '333333', 'phone_number_id' => '444444', 'access_token' => str_repeat('x', 30)])->assertUnprocessable()->assertJsonValidationErrors(['phone_number_id' => 'otro negocio']);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/manual", ['waba_id' => '333333', 'phone_number_id' => '555555', 'access_token' => str_repeat('x', 30)])->assertUnprocessable()->assertJsonValidationErrors('access_token');
});

it('la conexión a mano suscribe la cuenta a los avisos de Meta y avisa si el token es de otra app (0.69.0)', function () {
    config(['igr-connections.meta.app_id' => '1234']);
    $apps = [['whatsapp_business_api_data' => ['id' => '1234', 'name' => 'Imagina Growth']]];
    $subscribe = 200;
    Http::fake([
        'graph.test/v27.0/333333/subscribed_apps' => function (Request $r) use (&$apps, &$subscribe) {
            return $r->method() === 'GET' ? Http::response(['data' => $apps]) : Http::response($subscribe === 200 ? ['success' => true] : ['error' => ['message' => 'Missing permission']], $subscribe);
        },
        'graph.test/v27.0/333333/message_templates*' => Http::response(['data' => []]),
        'graph.test/v27.0/4444*' => Http::response(['display_phone_number' => '+57 301 4444444', 'verified_name' => 'Pinturas', 'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_1K']),
    ]);
    $connect = fn (string $phone) => $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/manual", ['waba_id' => '333333', 'phone_number_id' => $phone, 'access_token' => 'EAAB-negocio-'.str_repeat('x', 20)])->assertCreated();

    // Con el token de la app de Imagina Growth: suscrita, sin aviso.
    $res = $connect('444441');
    expect($res->json('warning'))->toBeNull()->and($res->json('data.last_error'))->toBeNull();
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '333333/subscribed_apps') && $r->hasHeader('Authorization', 'Bearer EAAB-negocio-'.str_repeat('x', 20)));

    // Con el token de otra app: envía, pero lo que escriben llega a esa app.
    $apps = [['whatsapp_business_api_data' => ['id' => '99', 'name' => 'Otro CRM']]];
    $res = $connect('444442');
    expect($res->json('warning'))->toContain('otra app de Meta')->and($res->json('data.status'))->toBe('active')
        ->and(ChannelAccount::withoutWorkspaceScope()->where('external_id', '444442')->value('last_error'))->toContain('otra app de Meta');

    // Si Meta no deja suscribir: queda conectada para enviar, con el motivo.
    $subscribe = 403;
    $res = $connect('444443');
    expect($res->json('warning'))->toContain('no pudimos suscribir')->toContain('Missing permission')
        ->and($res->getContent())->not->toContain('EAAB-negocio');
});

it('Zender: solo el dueño, aceptando el riesgo, con topes fijos y nunca como canal de marketing por defecto', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $body = ['base_url' => 'https://zender.cliente.co', 'api_secret' => 's', 'account_id' => 'dev9', 'phone' => '3005551212'];
    $this->actingAs($admin)->postJson("{$this->api}/channels/whatsapp/zender", $body + ['accept_risk' => true])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/zender", $body)->assertUnprocessable()->assertJsonValidationErrors('accept_risk');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/zender", $body + ['accept_risk' => true])->assertCreated();
    expect($res->json('data.caps'))->toBe(['hourly' => 30, 'daily' => 200])->and($res->json('data.is_default'))->toBeFalse()
        ->and($res->json('data.risk_accepted_at'))->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'channel.zender_risk_accepted')->exists())->toBeTrue();
    // El secreto del webhook lo genera Zender (revisión 2026-12): el hub ya no inventa uno, y hasta pegarlo no hay aviso.
    expect($res->json())->not->toHaveKey('webhook_secret')->and($res->json('data.webhook_ready'))->toBeFalse()
        ->and($res->json('data.webhook_url'))->toContain('/webhooks/zender/');
});

it('Zender: el dueño pega el secreto que genera Zender, queda cifrado y con él se aceptan los avisos (revisión 2026-12)', function () {
    $body = ['base_url' => 'https://zender.cliente.co', 'api_secret' => 's', 'account_id' => 'dev9', 'phone' => '3005551212', 'accept_risk' => true];
    $id = $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/zender", $body)->assertCreated()->json('data.id');
    $url = "{$this->api}/channels/{$id}/zender-webhook";
    $secret = 'b3f1c9e0a7d24f6b8c1e5a9d0f2b4c6e';

    // Solo quien administra el negocio.
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing, true);
    $this->actingAs($marketing)->postJson($url, ['secret' => $secret])->assertForbidden();

    // Corto o con espacios: no.
    $this->actingAs($this->owner)->postJson($url, ['secret' => 'corto'])->assertUnprocessable()->assertJsonValidationErrors('secret');
    $this->actingAs($this->owner)->postJson($url, ['secret' => 'con espacios en medio'])->assertUnprocessable()->assertJsonValidationErrors('secret');

    // Un número que no es de Zender no tiene este secreto.
    $meta = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Oficial', 'status' => 'active', 'external_id' => '777001',
        'config' => ['access_token' => 'EAAB-negocio', 'waba_id' => '1'],
    ]));
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$meta->publicId()}/zender-webhook", ['secret' => $secret])->assertNotFound();

    // Antes de pegarlo, ningún aviso entra.
    $hook = '/webhooks/zender/'.$id;
    $this->post($hook, ['secret' => $secret, 'type' => 'whatsapp', 'data' => ['id' => 'z1', 'phone' => '573001234567', 'message' => 'Hola']])->assertForbidden();

    $res = $this->actingAs($this->owner)->postJson($url, ['secret' => "  {$secret} "])->assertOk();
    expect($res->json('data.webhook_ready'))->toBeTrue()->and($res->getContent())->not->toContain($secret)
        ->and(DB::table('audit_logs')->where('action', 'channel.zender_webhook_secret')->exists())->toBeTrue()
        ->and((string) DB::table('audit_logs')->where('action', 'channel.zender_webhook_secret')->value('changes'))->not->toContain($secret);
    // Cifrado en reposo.
    $account = ChannelAccount::withoutWorkspaceScope()->whereKey(PrefixedId::decode('cha', $id))->firstOrFail();
    expect((string) DB::table('channel_accounts')->where('id', $account->id)->value('config'))->not->toContain($secret)
        ->and($account->credential('webhook_secret'))->toBe($secret);

    // Con el secreto de Zender, el aviso entra; con otro, 403.
    $this->post($hook, ['secret' => 'otro-secreto', 'type' => 'whatsapp', 'data' => ['id' => 'z2', 'phone' => '573001234567', 'message' => 'Hola']])->assertForbidden();
    $this->post($hook, ['secret' => $secret, 'type' => 'whatsapp', 'data' => ['id' => 'z3', 'phone' => '573001234567', 'message' => 'Hola']])->assertOk();
    expect(Message::withoutWorkspaceScope()->where('channel_account_id', $account->id)->where('direction', 'in')->count())->toBe(1);
});

it('con el WhatsApp no oficial apagado en la plataforma no se ofrece ni se conecta, y lo ya conectado sigue (0.67.0)', function () {
    $body = ['base_url' => 'https://zender.cliente.co', 'api_secret' => 's', 'account_id' => 'dev9', 'phone' => '3005551212', 'accept_risk' => true];
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/zender", $body)->assertCreated();
    $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->assertJsonPath('meta.unofficial_whatsapp', true);

    // Se apaga en Plataforma → Ajustes → Meta.
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->actingAs($admin)->putJson('/api/platform/settings/meta', ['values' => ['unofficial_whatsapp' => false]])->assertOk();
    expect(config('igr-messaging.unofficial_whatsapp'))->toBeFalse();

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->assertJsonPath('meta.unofficial_whatsapp', false);
    expect(collect($list->json('data'))->firstWhere('provider', ChannelAccount::ZENDER)['status'] ?? null)->toBe('active');

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/zender", ['account_id' => 'dev10'] + $body)->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/authorize")->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats/check", ['api_key' => 'clave-de-prueba-123'])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/whatsapp/imagina-whats", ['api_key' => 'clave-de-prueba-123', 'wa_account_id' => 7, 'accept_risk' => true])->assertForbidden();
    expect(ChannelAccount::query()->where('provider', ChannelAccount::ZENDER)->count())->toBe(1)
        ->and(ChannelAccount::query()->where('provider', ChannelAccount::IMAGINA_WHATS)->exists())->toBeFalse();
});

it('SMS por Twilio, lista sin secretos, cambia la cuenta por defecto, desconecta y envía una prueba', function () {
    Http::fake(['api.twilio.com/*/Balance.json' => Http::response(['balance' => '12.50', 'currency' => 'USD']), 'api.twilio.com/*' => Http::response(['status' => 'active'])]);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/twilio", ['account_sid' => 'AC'.str_repeat('b', 32), 'auth_token' => 'secreto-de-twilio-1', 'from' => '3001112222'])->assertCreated()
        ->assertJsonPath('data.identity', '+57 300 1112222');
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk();
    expect($list->getContent())->not->toContain('secreto-de-twilio-1')->not->toContain('EAAB-token-de-prueba')
        ->and(collect($list->json('data'))->pluck('provider')->sort()->values()->all())->toBe(['meta_cloud', 'ses', 'twilio']);

    $second = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Otro', 'status' => 'active', 'config' => ['phone_number_id' => '9', 'access_token' => 't']]));
    $this->actingAs($this->owner)->patchJson("{$this->api}/channels/{$second->publicId()}", ['is_default' => true])->assertOk();
    expect(ChannelAccount::withoutWorkspaceScope()->find($this->wa->id)->is_default)->toBeFalse();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/channels/{$second->publicId()}")->assertOk();
    $gone = ChannelAccount::withoutWorkspaceScope()->find($second->id);
    expect($gone->status)->toBe('disconnected')->and($gone->credential('access_token'))->toBeNull();

    // Prueba por correo un domingo: el modo prueba no tiene ventana. Probar un canal SES prepara antes el configuration
    // set de la plataforma (F5): SES simulado, sin depender de las credenciales del entorno.
    app()->instance(SesClientFactory::class, new class extends SesClientFactory
    {
        public function configured(): bool
        {
            return true;
        }

        public function make(): SesV2Client
        {
            $h = new MockHandler;
            foreach (range(1, 10) as $_) {
                $h->append(fn (CommandInterface $c) => new Result([]));
            }

            return new SesV2Client(['version' => '2019-09-27', 'region' => 'us-east-1', 'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => $h]);
        }
    });
    $this->travelTo(CarbonImmutable::parse('2026-11-22 21:00:00', 'America/Bogota'));
    $test = $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->email->publicId()}/test", ['to' => 'dueno@pinturas.co'])->assertOk();
    expect($test->json('status'))->toBe('queued');
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->email->publicId()}/test", ['to' => 'no-es-correo'])->assertUnprocessable();
});

it('plantillas de WhatsApp: advierte el marketing disfrazado de utilidad, valida variables y las envía a Meta', function () {
    Http::fake([
        'graph.test/v27.0/2222/message_templates*' => Http::response(['id' => '777', 'status' => 'PENDING', 'category' => 'UTILITY']),
        'graph.test/v27.0/777' => Http::response(['success' => true]),
    ]);
    $base = ['account' => $this->wa->publicId(), 'name' => 'confirmar_pedido', 'language' => 'es', 'category' => 'UTILITY',
        'body' => ['text' => 'Hola {{1}}, ¿confirmas tu pedido {{2}}? Aprovecha 10% de descuento', 'examples' => ['Ana', '1234']],
        'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Confirmo'], ['type' => 'URL', 'text' => 'Ver pedido', 'tracked' => true]]];
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $base)->assertUnprocessable()->assertJsonValidationErrors('category');
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ['body' => ['text' => 'Hola {{2}}', 'examples' => ['a', 'b']]] + $base)->assertUnprocessable()->assertJsonValidationErrors('body.text');
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ['body' => ['text' => 'Hola {{1}} y {{2}}', 'examples' => ['Ana']]] + $base)->assertUnprocessable()->assertJsonValidationErrors('body.examples');

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $base + ['acknowledge_category_warning' => true])->assertCreated();
    expect($res->json('data.status'))->toBe('PENDING');
    $buttons = collect($res->json('data.components'))->firstWhere('type', 'BUTTONS')['buttons'];
    expect($buttons[1]['url'])->toBe('https://go.test/c/{{1}}');
    $submitted = array_values(array_filter(Http::recorded()->all(), fn ($p) => str_contains($p[0]->url(), 'message_templates')))[0][0];
    expect($submitted->data()['components'][0]['example']['body_text'])->toBe([['Ana', '1234']]);

    $this->actingAs($this->owner)->putJson("{$this->api}/wa-templates/{$res->json('data.id')}", ['body' => ['text' => '¿Confirmas tu pedido {{1}}?', 'examples' => ['1234']]])->assertOk()->assertJsonPath('data.status', 'PENDING');
    expect(collect(Http::recorded()->all())->contains(fn ($p) => str_ends_with($p[0]->url(), '/777')))->toBeTrue();
    $this->actingAs($this->owner)->getJson("{$this->api}/wa-templates?account={$this->wa->publicId()}")->assertOk()->assertJsonCount(1, 'data');
});

it('supresión manual, quejas que no se quitan e importación del RNE que frena el marketing por WhatsApp y SMS', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/suppressions", ['channel' => 'email', 'value' => 'ana@ejemplo.com'])->assertCreated();
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/suppressions?q=ana@ejemplo.com")->assertOk();
    expect($list->json('data.0.contact.value'))->toBe('a**@e******.com')->and($list->json('data.0.reason'))->toBe('manual');
    $this->actingAs($this->owner)->deleteJson("{$this->api}/suppressions/{$list->json('data.0.id')}")->assertOk();
    $complaint = app(CurrentWorkspace::class)->run($this->ws, function () {
        Suppression::add($this->ws->id, 'email', BlindIndex::email($this->ws->id, 'otra@x.co'), 'complaint');

        return Suppression::query()->where('reason', 'complaint')->value('id');
    });
    $this->actingAs($this->owner)->deleteJson("{$this->api}/suppressions/{$complaint}")->assertUnprocessable();

    $csv = "numero\n3001234567\n+57 310 555 0000\nno-es-numero\n";
    $res = $this->actingAs($this->owner)->post("{$this->api}/suppressions/registry", ['country' => 'CO', 'file' => UploadedFile::fake()->createWithContent('rne.csv', $csv)], ['Accept' => 'application/json'])->assertOk();
    expect($res->json())->toBe(['rows' => 2, 'added' => 4]);
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $decision = app(SendPolicy::class)->check(new PolicyRequest($this->ws, $this->contact->fresh(), Channel::WhatsApp, MessageKind::Marketing, 'campaign', $this->wa, CarbonImmutable::now()));
        expect($decision->reason)->toBe('excluded_registry');
    });
    expect(DB::table('excluded_registry_imports')->where('workspace_id', $this->ws->id)->value('rows'))->toBe(2);
});

it('una baja que pidió la persona solo se quita si después volvió a aceptar (0.81.0)', function () {
    $in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $add = fn (string $channel, string $bidx, string $reason) => $in(function () use ($channel, $bidx, $reason) {
        Suppression::add($this->ws->id, $channel, $bidx, $reason);

        return Suppression::query()->where('channel', $channel)->where('value_bidx', $bidx)->sole();
    });
    $now = CarbonImmutable::now();
    $this->travelTo($now->subDays(10));
    $baja = $add('email', BlindIndex::email($this->ws->id, 'ana@ejemplo.com'), 'unsubscribe');
    $rebote = $add('sms', (string) $this->contact->fresh()->phone_bidx, 'bounce');
    $borro = $add('email', BlindIndex::email($this->ws->id, 'ya-no-esta@ejemplo.com'), 'erased');
    $this->travelTo($now);

    // Un permiso anterior a la baja, o de otro canal, no cuenta.
    $consent = fn (string $channel, $at) => $in(fn () => ContactConsent::query()->updateOrCreate(['contact_id' => $this->contact->id, 'channel' => $channel, 'purpose' => 'marketing'],
        ['workspace_id' => $this->ws->id, 'status' => 'granted', 'source' => 'widget', 'granted_at' => $at]));
    $consent('email', now()->subDays(20));
    $consent('whatsapp', now());
    $locks = fn () => collect($this->actingAs($this->owner)->getJson("{$this->api}/suppressions")->assertOk()->json('data'))->pluck('locked', 'id')->all();
    expect($locks())->toBe([$borro->id => 'person', $rebote->id => null, $baja->id => 'person']);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/suppressions/{$baja->id}")->assertUnprocessable()->assertJsonPath('message', 'Lo pidió la persona: solo se puede quitar si vuelve a aceptar tus mensajes en ese canal.');
    $this->actingAs($this->owner)->deleteJson("{$this->api}/suppressions/{$borro->id}")->assertUnprocessable();

    // Uno de después, sí.
    $consent('email', now());
    expect($locks()[$baja->id])->toBeNull();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/suppressions/{$baja->id}")->assertOk();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/suppressions/{$rebote->id}")->assertOk();
    expect($in(fn () => Suppression::query()->pluck('reason')->all()))->toBe(['erased']);
});

it('la pestaña Mensajes del perfil lista los envíos con su flujo y respeta el acceso', function () {
    $flowId = strtoupper((string) Str::ulid());
    DB::table('flows')->insert(['id' => $flowId, 'workspace_id' => $this->ws->id, 'name' => 'Carrito abandonado', 'status' => 'active', 'trigger' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    app(CurrentWorkspace::class)->run($this->ws, function () use ($flowId) {
        $m = new Message;
        $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'marketing',
            'source_type' => 'flow', 'flow_id' => $flowId, 'status' => 'read', 'payload' => ['wa' => ['name' => 'carrito_abandonado']], 'queued_at' => now()])->save();
    });
    $url = "{$this->api}/contacts/{$this->contact->publicId()}/messages";
    $res = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($res->json('data.0'))->toMatchArray(['channel' => 'whatsapp', 'source_name' => 'Carrito abandonado', 'status' => 'read', 'preview' => 'carrito_abandonado']);
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent, true))->getJson($url)->assertNotFound();
});

it('sin SES configurado en la plataforma, conectar correo por SES responde 422 con el motivo (F5)', function () {
    config(['igr-messaging.ses.key' => '', 'igr-messaging.ses.secret' => '']);
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/email", ['provider' => 'ses', 'from_email' => 'hola@pinturas.co', 'from_name' => 'Pinturas'])
        ->assertUnprocessable()->assertJsonValidationErrors('provider');
});
