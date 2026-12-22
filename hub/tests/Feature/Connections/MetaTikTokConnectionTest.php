<?php

use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Measurement\Audiences\Platforms\MetaAudiences;
use App\Domain\Measurement\Conversions\Platforms\MetaCapiTarget;
use App\Domain\Measurement\Conversions\Platforms\TikTokTarget;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Connections\Support\ConnectionFixtures;
use Tests\Support\MeasurementFixtures;

/*
 * Meta para anuncios, audiencias, Messenger e Instagram (Login for Business) y TikTok for Business
 * (docs/auditoria-2026-11.md §6), con el puente hacia los destinos de Medición y los canales.
 */

uses(ConnectionFixtures::class, MeasurementFixtures::class);

beforeEach(function () {
    $this->setUpConnections();
});

function connectMetaLogin(object $test): OAuthConnection
{
    Http::fake([
        'graph.test/v27.0/oauth/access_token*' => Http::response(['access_token' => 'EAAsys-usuario-sistema', 'token_type' => 'bearer']),
        'graph.test/v27.0/debug_token*' => Http::response($test->debugToken(
            ['ads_management', 'ads_read', 'business_management', 'pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'instagram_basic', 'instagram_manage_messages',
                'instagram_manage_comments', 'pages_read_engagement'],
            ['ads_management' => ['998877'], 'pages_messaging' => ['5555555']],
        )),
        'graph.test/v27.0/me?*' => Http::response(['id' => '777', 'name' => 'Pinturas La 14 SAS']),
    ]);
    $url = (string) $test->actingAs($test->owner)->postJson("{$test->api}/connections/meta/start", ['return' => 'medicion'])->assertOk()->json('url');
    $q = $test->urlQuery($url);
    expect($url)->toStartWith('https://www.facebook.test/v27.0/dialog/oauth?')
        ->and($q)->toMatchArray(['client_id' => '1234', 'config_id' => 'cfg-login', 'response_type' => 'code', 'override_default_response_type' => 'true', 'redirect_uri' => 'https://growth.test/oauth/meta/callback']);
    $location = (string) $test->actingAs($test->owner)->get('/oauth/meta/callback?'.http_build_query(['state' => $q['state'], 'code' => 'AQD-codigo']))->headers->get('Location');
    expect($location)->toStartWith("https://growth.test/w/{$test->ws->publicId()}/medicion?conexion=meta&estado=ok&id=oac_");
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth/access_token') && $r['redirect_uri'] === 'https://growth.test/oauth/meta/callback');

    return OAuthConnection::withoutWorkspaceScope()->where('provider', 'meta')->firstOrFail();
}

it('Meta: Login for Business, elige el conjunto de datos y la cuenta, y la Conversions API usa el token de la conexión', function () {
    $connection = connectMetaLogin($this);
    expect($connection->account_name)->toBe('Pinturas La 14 SAS')->and($connection->expires_at)->toBeNull()
        ->and($connection->asset('granted'))->toMatchArray(['ads_management' => ['998877']]);

    // Un destino de Meta pegado a mano antes: la conexión lo reemplaza, sin borrar su token.
    $manual = $this->destination($this->ws, Platform::Meta, ['config' => ['dataset_id' => '123', 'access_token' => 'EAA-pegado-a-mano']]);
    Http::fake([
        'graph.test/v27.0/me/adaccounts*' => Http::response(['data' => [['id' => 'act_998877', 'account_id' => '998877', 'name' => 'Pinturas Ads', 'currency' => 'COP']]]),
        // Los conjuntos de datos van por la Batch API (0.69.9): una respuesta por cuenta, con el cuerpo en texto.
        'graph.test/v27.0' => Http::response([['code' => 200, 'body' => json_encode(['data' => [['id' => '11112222', 'name' => 'Píxel de la tienda']]])]]),
        'graph.test/v27.0/me/accounts*' => Http::response(['data' => [['id' => '5555555', 'name' => 'Pinturas La 14', 'instagram_business_account' => ['id' => '17840001', 'username' => 'pinturasla14']]]]),
        'graph.test/v27.0/11112222*' => Http::response(['id' => '11112222', 'name' => 'Píxel de la tienda']),
    ]);
    $assets = $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets")->assertOk();
    expect($assets->json('ad_accounts.0'))->toMatchArray(['id' => '998877', 'name' => 'Pinturas Ads'])
        ->and($assets->json('datasets.0'))->toMatchArray(['id' => '11112222', 'ad_account_id' => '998877'])
        ->and($assets->json('pages.0.instagram'))->toMatchArray(['id' => '17840001', 'username' => 'pinturasla14'])
        ->and($assets->getContent())->not->toContain('EAAsys');

    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/measurement", ['dataset_id' => '11112222', 'ad_account_id' => '4444'])
        ->assertUnprocessable()->assertJsonPath('reason', 'asset');
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/measurement", ['dataset_id' => '11112222', 'ad_account_id' => '998877'])->assertOk();
    expect($res->json('destination'))->toMatchArray(['id' => $manual->publicId(), 'pixel_id' => '11112222', 'status' => 'active'])
        ->and($res->json('destination.connection.provider'))->toBe('meta');

    $destination = $manual->fresh();
    expect($destination->credential('access_token'))->toBe('EAAsys-usuario-sistema')->and($destination->credential('ad_account_id'))->toBe('998877')
        ->and(app(MetaCapiTarget::class)->supports($destination, 'order.paid'))->toBeTrue();
    Http::fake(['graph.test/v27.0/11112222/events' => Http::response(['events_received' => 1])]);
    app(MetaCapiTarget::class)->send($destination, ['data' => []]);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '11112222/events') && $r->hasHeader('Authorization', 'Bearer EAAsys-usuario-sistema'));

    // Al desconectar vuelve al token pegado a mano.
    Http::fake(['graph.test/v27.0/me/permissions' => Http::response(['success' => true])]);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/connections/{$connection->publicId()}")->assertOk();
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), 'me/permissions'));
    $destination = $destination->fresh();
    expect($destination->oauth_connection_id)->toBeNull()->and($destination->status)->toBe('active')->and($destination->credential('access_token'))->toBe('EAA-pegado-a-mano');
});

it('Meta (0.77.0): sirve la cuenta publicitaria sin píxel (gasto y audiencias) y el píxel sin cuenta (ventas de la web)', function () {
    $connection = connectMetaLogin($this);
    $url = "{$this->api}/connections/{$connection->publicId()}/measurement";
    Http::fake([
        'graph.test/v27.0/act_998877/insights*' => Http::response(['data' => []]),
        'graph.test/v27.0/11112222*' => Http::response(['id' => '11112222', 'name' => 'Píxel de la tienda']),
    ]);
    $this->actingAs($this->owner)->postJson($url, [])->assertUnprocessable()->assertJsonPath('reason', 'asset');
    $this->postJson($url, ['ad_account_id' => '4444'])->assertUnprocessable()->assertJsonPath('reason', 'asset');

    // Solo la cuenta: trae el gasto y sirve para audiencias; no envía ventas ni pone un píxel en el sitio.
    $spend = $this->postJson($url, ['ad_account_id' => '998877'])->assertOk()->json('destination');
    expect($spend)->toMatchArray(['status' => 'active', 'pixel_id' => null, 'spend_import' => true, 'endpoints' => ['meta_capi' => false]])
        ->and(array_column($spend['parts'], 'key'))->toBe(['spend']);
    $destination = app(CurrentWorkspace::class)->run($this->ws, fn () => AdDestination::query()->sole());
    expect(app(MetaCapiTarget::class)->supports($destination, 'order.paid'))->toBeFalse()
        ->and(app(MetaAudiences::class)->missing($destination))->toBeNull();

    // Después, solo el píxel: se suma y la cuenta de antes se conserva.
    $both = $this->postJson($url, ['dataset_id' => '11112222'])->assertOk()->json('destination');
    expect($both)->toMatchArray(['id' => $spend['id'], 'pixel_id' => '11112222', 'spend_import' => true, 'endpoints' => ['meta_capi' => true]]);

    // Un píxel sin cuenta: envía las ventas y la audiencia dice qué falta.
    app(CurrentWorkspace::class)->run($this->ws, fn () => $destination->delete());
    $pixel = $this->postJson($url, ['dataset_id' => '11112222'])->assertOk()->json('destination');
    expect($pixel)->toMatchArray(['pixel_id' => '11112222', 'spend_import' => false, 'endpoints' => ['meta_capi' => true]])->and(array_column($pixel['parts'], 'key'))->toBe(['meta_capi']);
    $destination = app(CurrentWorkspace::class)->run($this->ws, fn () => AdDestination::query()->sole());
    expect(app(MetaAudiences::class)->missing($destination))->toContain('Conexiones → Meta');
});

it('Meta (0.69.9): pide los conjuntos de datos de todas las cuentas publicitarias de a 50 y reconoce el token vencido con HTTP 400', function () {
    $connection = connectMetaLogin($this);
    $accounts = array_map(fn (int $i) => ['id' => 'act_'.(100000 + $i), 'account_id' => (string) (100000 + $i), 'name' => "Cuenta {$i}", 'currency' => 'COP'], range(1, 60));
    $this->refake([
        'graph.test/v27.0/me/adaccounts*' => Http::response(['data' => $accounts]),
        'graph.test/v27.0/me/accounts*' => Http::response(['data' => []]),
        // La página que autorizó la conexión (debug_token) y /me/accounts no trajo.
        'graph.test/v27.0/5555555*' => Http::response(['id' => '5555555', 'name' => 'Pinturas La 14']),
        'graph.test/v27.0' => function (Request $r) {
            $batch = (array) json_decode((string) $r['batch'], true);

            return Http::response(array_map(fn (array $q) => ['code' => 200, 'body' => json_encode(['data' => [['id' => '9'.substr(explode('/', $q['relative_url'])[0], 4), 'name' => 'Píxel']]])], $batch));
        },
    ]);
    $assets = $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets")->assertOk();
    // Antes solo se pedían los de las primeras 25 cuentas.
    expect($assets->json('ad_accounts'))->toHaveCount(60)
        ->and($assets->json('datasets'))->toHaveCount(60)
        ->and(collect($assets->json('datasets'))->firstWhere('ad_account_id', '100060'))->toMatchArray(['id' => '9100060'])
        ->and(Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), 'graph.test/v27.0')))->toHaveCount(2);
    // El token va en el cuerpo de la Batch API, nunca en la URL.
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'graph.test/v27.0') && $r['access_token'] === 'EAAsys-usuario-sistema'
        && count((array) json_decode((string) $r['batch'], true)) === 50);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'access_token'));

    // Un token vencido: Meta responde 190 con HTTP 400 y la pantalla pide volver a conectar (antes salía como un aviso).
    $this->refake(['graph.test/v27.0/me/adaccounts*' => Http::response(['error' => ['message' => 'Error validating access token: Session has expired', 'code' => 190, 'error_subcode' => 463]], 400)]);
    $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets")
        ->assertUnprocessable()->assertJsonPath('reason', 'expired');
});

it('Meta: conecta Messenger e Instagram de una página autorizada con su token de página', function () {
    $connection = connectMetaLogin($this);
    Http::fake([
        'graph.test/v27.0/5555555/subscribed_apps' => Http::response(['success' => true]),
        'graph.test/v27.0/5555555*' => Http::response(['id' => '5555555', 'name' => 'Pinturas La 14', 'access_token' => 'EAApagina', 'instagram_business_account' => ['id' => '17840001', 'username' => 'pinturasla14']]),
    ]);
    $ig = $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/social", ['channel' => 'instagram', 'page_id' => '5555555'])->assertCreated();
    expect($ig->json('data'))->toMatchArray(['channel' => 'instagram', 'provider' => 'meta_instagram', 'identity' => '@pinturasla14', 'status' => 'active'])
        ->and($ig->getContent())->not->toContain('EAApagina');
    $messenger = $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/social", ['channel' => 'messenger', 'page_id' => '5555555'])->assertCreated();
    expect($messenger->json('data'))->toMatchArray(['channel' => 'messenger', 'provider' => 'meta_messenger', 'identity' => 'Pinturas La 14']);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '5555555?') && $r->hasHeader('Authorization', 'Bearer EAAsys-usuario-sistema'));

    $accounts = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->orderBy('channel')->get());
    expect($accounts)->toHaveCount(2)->and($accounts->pluck('oauth_connection_id')->unique()->all())->toBe([$connection->id])
        ->and($accounts->first()?->config['connected_via'])->toBe('oauth');

    // Volver a conectar la misma página actualiza la cuenta, no crea otra; otra página no autorizada no pasa.
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/social", ['channel' => 'messenger', 'page_id' => '5555555'])->assertCreated();
    expect(ChannelAccount::withoutWorkspaceScope()->count())->toBe(2);

    $list = collect($this->actingAs($this->owner)->getJson("{$this->api}/connections")->json('providers'))->firstWhere('key', 'meta');
    expect($list['connections'][0]['used_by']['channels'])->toHaveCount(2)->and($list['connections'][0]['uses'])->toContain('messenger')->toContain('instagram');

    // Desconectar Meta desconecta los canales que dependían de ella.
    Http::fake(['graph.test/v27.0/me/permissions' => Http::response(['success' => true])]);
    $this->actingAs($this->owner)->deleteJson("{$this->api}/connections/{$connection->publicId()}")->assertOk();
    expect(ChannelAccount::withoutWorkspaceScope()->pluck('status')->unique()->all())->toBe(['disconnected'])
        ->and(ChannelAccount::withoutWorkspaceScope()->first()?->credential('page_access_token'))->toBeNull()
        // 0.71.1: lo desconectó una persona, así la bandeja no avisa que «se desconectaron».
        ->and(ChannelAccount::withoutWorkspaceScope()->whereNull('removed_at')->count())->toBe(0);
});

it('Meta (0.52.1): las páginas salen aunque Meta niegue los anuncios, sin el campo de Instagram y desde debug_token', function () {
    $connection = connectMetaLogin($this);
    $assets = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets")->assertOk();

    // Sin acceso a las cuentas publicitarias: las páginas igual salen y lo que dijo Meta queda en `problems`.
    $this->refake([
        'graph.test/v27.0/me/adaccounts*' => Http::response(['error' => ['message' => '(#200) Requires ads_read permission', 'code' => 200]], 403),
        'graph.test/v27.0/me/accounts*' => Http::response(['data' => [['id' => '5555555', 'name' => 'Pinturas La 14', 'instagram_business_account' => ['id' => '17840001', 'username' => 'pinturasla14']]]]),
    ]);
    $res = $assets();
    expect($res->json('ad_accounts'))->toBe([])->and($res->json('pages.0'))->toMatchArray(['id' => '5555555', 'name' => 'Pinturas La 14'])
        ->and($res->json('problems'))->toHaveCount(1)->and($res->json('problems.0.part'))->toBe('ads')
        ->and($res->json('problems.0.code'))->toBe('ads_access')
        ->and($res->json('problems.0.message'))->toContain('Requires ads_read')
        ->and($res->json('missing'))->toBe(['messenger' => [], 'instagram' => []]);

    // Meta rechaza el campo de Instagram: se pide la lista sin él.
    $this->refake([
        'graph.test/v27.0/me/adaccounts*' => Http::response(['data' => []]),
        'graph.test/v27.0/me/accounts*' => fn (Request $r) => str_contains(urldecode($r->url()), 'instagram_business_account')
            ? Http::response(['error' => ['message' => '(#10) Requires instagram_basic', 'code' => 10]], 400)
            : Http::response(['data' => [['id' => '5555555', 'name' => 'Pinturas La 14']]]),
    ]);
    $res = $assets();
    expect($res->json('pages'))->toBe([['id' => '5555555', 'name' => 'Pinturas La 14', 'instagram' => null]])->and($res->json('problems'))->toBe([]);

    // Usuario del sistema: /me/accounts vacío; la página sale de lo que dijo debug_token al conectar.
    $this->refake([
        'graph.test/v27.0/me/adaccounts*' => Http::response(['data' => []]),
        'graph.test/v27.0/me/accounts*' => Http::response(['data' => []]),
        'graph.test/v27.0/5555555*' => Http::response(['id' => '5555555', 'name' => 'Pinturas La 14', 'instagram_business_account' => ['id' => '17840001', 'username' => 'pinturasla14']]),
    ]);
    $res = $assets();
    expect($res->json('pages.0'))->toMatchArray(['id' => '5555555', 'instagram' => ['id' => '17840001', 'username' => 'pinturasla14']]);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'v27.0/5555555?') && $r->hasHeader('Authorization', 'Bearer EAAsys-usuario-sistema'));

    // Nada que leer: la pantalla dice lo que respondió Meta y qué permisos faltan para cada canal.
    $connection->forceFill(['scopes' => ['ads_management', 'pages_show_list']])->save();
    $this->refake([
        'graph.test/v27.0/me/adaccounts*' => Http::response(['data' => []]),
        'graph.test/v27.0/me/accounts*' => Http::response(['error' => ['message' => '(#100) Missing permissions', 'code' => 100]], 400),
        'graph.test/v27.0/5555555*' => Http::response(['error' => ['message' => '(#10) Page not authorized', 'code' => 10]], 400),
    ]);
    $res = $assets();
    expect($res->json('pages'))->toBe([])->and($res->json('problems.0.part'))->toBe('pages')
        ->and($res->json('problems.0.message'))->toContain('Missing permissions')
        ->and($res->json('missing.messenger'))->toBe(['pages_manage_metadata', 'pages_messaging'])
        ->and($res->json('missing.instagram'))->toBe(['pages_manage_metadata', 'instagram_basic', 'instagram_manage_messages', 'instagram_manage_comments', 'pages_read_engagement']);

    // Lead Ads usa la misma lista de páginas.
    $this->refake([
        'graph.test/v27.0/me/accounts*' => Http::response(['data' => []]),
        'graph.test/v27.0/5555555*' => Http::response(['id' => '5555555', 'name' => 'Pinturas La 14']),
    ]);
    $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/meta/pages")->assertOk()
        ->assertJsonPath('data.0.page_id', '5555555')->assertJsonPath('data.0.name', 'Pinturas La 14');
});

it('Meta (0.52.1): Messenger conecta aunque Meta no deje leer el Instagram ni la página por su ID', function () {
    $connection = connectMetaLogin($this);
    $this->refake([
        'graph.test/v27.0/5555555/subscribed_apps' => Http::response(['success' => true]),
        // Con el token de la página, /me es la página.
        'graph.test/v27.0/me?*' => fn (Request $r) => $r->hasHeader('Authorization', 'Bearer EAApagina')
            ? Http::response(['id' => '5555555', 'name' => 'Pinturas La 14'])
            : Http::response(['id' => '777', 'name' => 'Usuario del sistema']),
        'graph.test/v27.0/5555555?*' => fn (Request $r) => $r->hasHeader('Authorization', 'Bearer EAAsys-usuario-sistema') && str_contains(urldecode($r->url()), 'fields=id,name,access_token')
            ? Http::response(['id' => '5555555', 'name' => 'Pinturas La 14', 'access_token' => 'EAApagina'])
            : Http::response(['error' => ['message' => '(#10) Requires instagram_basic', 'code' => 10]], 400),
    ]);
    $social = fn (string $channel) => $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/social", ['channel' => $channel, 'page_id' => '5555555']);
    $social('messenger')->assertCreated()->assertJsonPath('data.identity', 'Pinturas La 14')->assertJsonPath('data.status', 'active');
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->firstOrFail())->credential('page_access_token'))->toBe('EAApagina');

    // Instagram: sin su cuenta leída lo dice; si a la conexión le faltan los permisos de Instagram, dice eso.
    $social('instagram')->assertUnprocessable()->assertJsonPath('reason', 'asset')
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'no tiene una cuenta profesional de Instagram'));
    $connection->forceFill(['scopes' => ['pages_show_list', 'pages_messaging', 'pages_manage_metadata']])->save();
    $social('instagram')->assertUnprocessable()->assertJsonPath('message', fn (string $m) => str_contains($m, 'faltan los permisos de Instagram'));
});

it('Meta: un token revocado se detecta al revisar y la conexión queda vencida', function () {
    $connection = connectMetaLogin($this);
    $this->refake(['graph.test/v27.0/debug_token*' => Http::response(['data' => ['app_id' => '1234', 'is_valid' => false, 'error' => ['code' => 190, 'message' => 'Error validating access token']]])]);
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/check")->assertUnprocessable()->assertJsonPath('reason', 'expired');
    expect($connection->fresh()?->status)->toBe('expired');
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/measurement", ['dataset_id' => '1'])->assertUnprocessable()->assertJsonPath('reason', 'expired');
});

it('TikTok: autoriza con auth_code, elige anunciante y píxel, la Events API usa el token y desconectar lo revoca', function () {
    Http::fake([
        'business-api.tiktok.com/open_api/v1.3/oauth2/access_token/' => Http::response(['code' => 0, 'message' => 'OK', 'data' => ['access_token' => 'tt-largo-plazo', 'advertiser_ids' => ['7001'], 'scope' => [4, 5]]]),
        'business-api.tiktok.com/open_api/v1.3/oauth2/advertiser/get/*' => Http::response(['code' => 0, 'data' => ['list' => [['advertiser_id' => '7001', 'advertiser_name' => 'Pinturas TikTok']]]]),
        'business-api.tiktok.com/open_api/v1.3/pixel/list/*' => Http::response(['code' => 0, 'data' => ['pixels' => [['pixel_code' => 'CABC123DEF456', 'pixel_name' => 'Tienda']]]]),
        'business-api.tiktok.com/open_api/v1.3/oauth2/revoke_token/' => Http::response(['code' => 0, 'message' => 'OK']),
    ]);
    $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/connections/tiktok/start")->assertOk()->json('url');
    $q = $this->urlQuery($url);
    expect($url)->toStartWith('https://business-api.tiktok.com/portal/auth?')->and($q)->toMatchArray(['app_id' => 'tt-app', 'redirect_uri' => 'https://growth.test/oauth/tiktok/callback']);
    $location = (string) $this->actingAs($this->owner)->get('/oauth/tiktok/callback?'.http_build_query(['auth_code' => 'tt-code', 'state' => $q['state']]))->headers->get('Location');
    expect($location)->toContain('conexion=tiktok&estado=ok');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'oauth2/access_token/') && $r['auth_code'] === 'tt-code' && $r['secret'] === 'tt-secret' && $r['app_id'] === 'tt-app');
    $connection = OAuthConnection::withoutWorkspaceScope()->where('provider', 'tiktok')->firstOrFail();

    expect($this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets")->assertOk()->json('advertisers.0'))->toBe(['id' => '7001', 'name' => 'Pinturas TikTok'])
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets?advertiser=7001")->assertOk()->json('pixels.0.id'))->toBe('CABC123DEF456');
    $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets?advertiser=7002")->assertUnprocessable()->assertJsonPath('reason', 'asset');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'advertiser/get') && $r->hasHeader('Access-Token', 'tt-largo-plazo'));

    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/measurement", ['advertiser_id' => '7001', 'pixel_code' => 'CABC123DEF456'])->assertOk()
        ->assertJsonPath('destination.platform', 'tiktok')->assertJsonPath('destination.pixel_id', 'CABC123DEF456');
    $destination = app(CurrentWorkspace::class)->run($this->ws, fn () => AdDestination::query()->where('platform', 'tiktok')->firstOrFail());
    expect($destination->credential('access_token'))->toBe('tt-largo-plazo')->and(app(TikTokTarget::class)->supports($destination, 'order.paid'))->toBeTrue();

    $this->actingAs($this->owner)->deleteJson("{$this->api}/connections/{$connection->publicId()}")->assertOk();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'oauth2/revoke_token/') && $r['access_token'] === 'tt-largo-plazo');
    expect($destination->fresh()?->status)->toBe('paused');
});

it('TikTok (0.69.7): cada código de su apéndice hace lo que corresponde al conectar, al revisar y al elegir píxel', function () {
    // Código vencido o usado (40110): vuelve con el detalle para decir qué revisar.
    Http::fake(['business-api.tiktok.com/open_api/v1.3/oauth2/access_token/' => Http::response(['code' => 40110, 'message' => 'The auth_code is canceled.'])]);
    $q = $this->urlQuery((string) $this->actingAs($this->owner)->postJson("{$this->api}/connections/tiktok/start")->assertOk()->json('url'));
    $location = (string) $this->actingAs($this->owner)->get('/oauth/tiktok/callback?'.http_build_query(['auth_code' => 'viejo', 'state' => $q['state']]))->headers->get('Location');
    expect($location)->toContain('estado=error')->and($location)->toContain('motivo=exchange')->and($location)->toContain('detalle=invalid_grant');
    $this->refake(['business-api.tiktok.com/open_api/v1.3/oauth2/access_token/' => Http::response(['code' => 40101, 'message' => 'Secret and app ID do not match.'])]);
    $q = $this->urlQuery((string) $this->actingAs($this->owner)->postJson("{$this->api}/connections/tiktok/start")->assertOk()->json('url'));
    $location = (string) $this->actingAs($this->owner)->get('/oauth/tiktok/callback?'.http_build_query(['auth_code' => 'c', 'state' => $q['state']]))->headers->get('Location');
    expect($location)->toContain('detalle=invalid_client');

    $connection = app(CurrentWorkspace::class)->run($this->ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $this->ws->id, 'provider' => 'tiktok', 'subject' => '', 'status' => 'active', 'account_name' => 'Pinturas TikTok',
        'credentials' => ['access_token' => 'tt-largo-plazo'], 'scopes' => ['4', '5'], 'assets' => ['advertiser_ids' => ['7001']], 'expires_at' => null,
    ]));
    $check = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/check");
    // Un límite de peticiones (40100) no cierra la conexión: antes cualquier 401xx pedía volver a conectar.
    $this->refake(['business-api.tiktok.com/*' => Http::response(['code' => 40100, 'message' => 'Requests made too frequently.'])]);
    $check()->assertUnprocessable()->assertJsonPath('reason', 'provider')->assertJsonPath('message', 'Requests made too frequently. (40100)');
    expect($connection->fresh()?->status)->toBe('active');
    // Sin permiso (40001) tampoco: lo que falta es un rol, no el token.
    $this->refake(['business-api.tiktok.com/*' => Http::response(['code' => 40001, 'message' => 'No permission to operate.'])]);
    $check()->assertUnprocessable()->assertJsonPath('reason', 'provider');
    expect($connection->fresh()?->status)->toBe('active');

    // Más de 20 píxeles: se piden todas las páginas. Un anunciante autorizado después se confirma con TikTok.
    $this->refake([
        'business-api.tiktok.com/open_api/v1.3/oauth2/advertiser/get/*' => Http::response(['code' => 0, 'data' => ['list' => [['advertiser_id' => '7001', 'advertiser_name' => 'A'], ['advertiser_id' => '7002', 'advertiser_name' => 'B']]]]),
        'business-api.tiktok.com/open_api/v1.3/pixel/list/*' => function (Request $r) {
            $page = (int) ($r->data()['page'] ?? 1);

            return Http::response(['code' => 0, 'data' => ['pixels' => [['pixel_code' => 'CPIXEL0000'.$page, 'pixel_name' => 'Píxel '.$page]], 'page_info' => ['page' => $page, 'page_size' => 20, 'total_page' => 2]]]);
        },
    ]);
    $pixels = $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets?advertiser=7002")->assertOk()->json('pixels.*.id');
    expect($pixels)->toBe(['CPIXEL00001', 'CPIXEL00002'])->and($connection->fresh()?->asset('advertiser_ids'))->toBe(['7001', '7002']);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'pixel/list') && (int) $r->data()['page_size'] === 20);
    $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets?advertiser=7999")->assertUnprocessable()->assertJsonPath('reason', 'asset');

    // El token vencido (40105) sí pide volver a conectar.
    $this->refake(['business-api.tiktok.com/*' => Http::response(['code' => 40105, 'message' => 'Access token is incorrect or has been revoked.'])]);
    $check()->assertUnprocessable()->assertJsonPath('reason', 'expired');
    expect($connection->fresh()?->status)->toBe('expired');
});

it('TikTok (0.81.0): «Comprobar» quita el error viejo, y ni eso ni la revisión de cada noche mueven la fecha en que se conectó', function () {
    $connection = app(CurrentWorkspace::class)->run($this->ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $this->ws->id, 'provider' => 'tiktok', 'subject' => '', 'status' => 'active', 'account_name' => 'Pinturas TikTok',
        'credentials' => ['access_token' => 'tt-largo-plazo'], 'scopes' => ['4', '5'], 'assets' => ['advertiser_ids' => ['7001']], 'expires_at' => null,
        'last_error' => 'TikTok no respondió.', 'connected_at' => '2026-10-01 12:00:00',
    ]));
    Http::fake(['business-api.tiktok.com/*' => Http::response(['code' => 0, 'data' => ['list' => [['advertiser_id' => '7001', 'advertiser_name' => 'A']]]])]);

    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/check")->assertOk()
        ->assertJsonPath('data.last_error', null)->assertJsonPath('data.connected_at', '2026-10-01T12:00:00+00:00');
    $this->artisan('igr:connections:check')->assertSuccessful();
    $shown = collect($this->actingAs($this->owner)->getJson("{$this->api}/connections")->assertOk()->json('providers'))->firstWhere('key', 'tiktok')['connections'][0];
    expect($shown['connected_at'])->toBe('2026-10-01T12:00:00+00:00')->and($connection->fresh()?->updated_at?->toDateString())->not->toBe('2026-10-01');
});

it('Meta: la cuenta para el revisor (sin 2FA, 0.44.1) conecta con Login for Business; vencida, ya no', function () {
    $reviewer = User::factory()->create(['email' => 'revisor@pinturas.co']);
    $this->ws->users()->attach($reviewer->id, ['role' => WorkspaceRole::Owner->value]);
    $reviewer->forceFill(['two_factor_exempt_until' => now()->addDays(7)])->save();
    $this->owner = $reviewer->fresh();

    $connection = connectMetaLogin($this);
    expect($connection->account_name)->toBe('Pinturas La 14 SAS');

    // Vencida: arrancar la conexión ya pide la 2FA (el negocio no abre).
    $this->travel(8)->days();
    $this->actingAs($reviewer->fresh())->postJson("{$this->api}/connections/meta/start", ['return' => 'medicion'])
        ->assertForbidden()->assertJsonPath('error', 'two_factor_required');
});

it('Meta (0.59.2): sin el permiso de anuncios no le pregunta a Meta y dice por qué', function () {
    $connection = connectMetaLogin($this);
    $assets = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets")->assertOk();
    $pages = ['graph.test/v27.0/me/accounts*' => Http::response(['data' => [['id' => '5555555', 'name' => 'Imagina La WEB']]])];

    // La conexión no trae ads_read ni ads_management: nada de /me/adaccounts, las páginas igual.
    $connection->forceFill(['scopes' => ['pages_show_list', 'pages_messaging', 'pages_manage_metadata']])->save();
    $this->refake($pages + ['graph.test/v27.0/me/adaccounts*' => Http::response(['error' => ['message' => '(#200) Missing Permissions', 'code' => 200]], 403)]);
    $res = $assets();
    expect($res->json('problems'))->toHaveCount(1)->and($res->json('problems.0'))->toMatchArray(['part' => 'ads', 'code' => 'ads_scope'])
        ->and($res->json('pages.0.name'))->toBe('Imagina La WEB')->and($res->json('ad_accounts'))->toBe([]);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'adaccounts'));

    // Con el permiso pero sin ninguna cuenta elegida al conectar.
    $connection->forceFill(['scopes' => ['ads_management', 'pages_show_list'], 'assets' => ['granted' => ['ads_management' => []]]])->save();
    $this->refake($pages);
    expect($assets()->json('problems.0.code'))->toBe('ads_none_picked');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'adaccounts'));

    // Con el permiso y Meta sin decir cuáles (todas): sí pregunta.
    $connection->forceFill(['assets' => ['granted' => ['ads_management' => null]]])->save();
    $this->refake($pages + ['graph.test/v27.0/me/adaccounts*' => Http::response(['data' => []])]);
    expect($assets()->json('problems'))->toBe([]);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'adaccounts'));
});
