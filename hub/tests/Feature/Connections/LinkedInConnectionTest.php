<?php

use App\Domain\Connections\LinkedIn\LinkedInApi;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Providers\LinkedInProvider;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Connections\Support\ConnectionFixtures;

/*
 * LinkedIn con un clic (0.66.0): OAuth de tres pasos con `state`, tokens cifrados, las cuentas publicitarias y las
 * páginas que se eligen, los permisos que LinkedIn rechaza porque la app no tiene el producto (se repite sin ellos y se
 * dice qué falta), la renovación con el refresh token y el aviso antes del año. Todo con Http::fake.
 */

uses(ConnectionFixtures::class);

const LI_ALL_SCOPES = 'r_ads,r_organization_admin,r_marketing_leadgen_automation,rw_conversions,r_organization_social_feed,w_organization_social_feed,rw_organization_admin,r_organization_social';

beforeEach(function () {
    $this->setUpConnections();
    config([
        'igr-connections.linkedin.client_id' => '86abc123xyz',
        'igr-connections.linkedin.client_secret' => 'li-secret-de-prueba',
        'igr-connections.linkedin.auth_url' => 'https://www.linkedin.test/oauth/v2/authorization',
        'igr-connections.linkedin.token_url' => 'https://www.linkedin.test/oauth/v2/accessToken',
        'igr-connections.linkedin.introspect_url' => 'https://www.linkedin.test/oauth/v2/introspectToken',
        'igr-connections.linkedin.api_url' => 'https://api.linkedin.test/rest',
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00', 'America/Bogota'));
});

/** Las respuestas de LinkedIn al conectar: el token, una cuenta publicitaria y una página. */
function liFakeConnect(string $scope = LI_ALL_SCOPES, array $extra = []): void
{
    Http::fake($extra + [
        'www.linkedin.test/oauth/v2/accessToken' => Http::response([
            'access_token' => 'AQV-acceso-linkedin', 'expires_in' => 5_184_000, 'refresh_token' => 'AQX-refresh-linkedin',
            'refresh_token_expires_in' => 31_536_000, 'scope' => $scope,
        ]),
        'api.linkedin.test/rest/adAccounts*' => Http::response(['elements' => [
            ['id' => 507404993, 'name' => 'Clínica Sonrisa Ads', 'currency' => 'COP', 'status' => 'ACTIVE', 'test' => false],
        ], 'metadata' => []]),
        'api.linkedin.test/rest/organizationAcls*' => Http::response(['elements' => [
            ['organization' => 'urn:li:organization:2414183', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED'],
        ]]),
        'api.linkedin.test/rest/organizations/2414183' => Http::response(['id' => 2414183, 'localizedName' => 'Clínica Sonrisa']),
    ]);
}

/** Empieza la conexión, vuelve con el código y devuelve la URL a la que redirigió el panel. */
function liConnect(object $test, array $query = []): string
{
    $url = (string) $test->actingAs($test->owner)->postJson("{$test->api}/connections/linkedin/start", ['return' => 'conexiones'])->assertOk()->json('url');
    $state = $test->urlQuery($url)['state'];

    return (string) $test->actingAs($test->owner)->get('/oauth/linkedin/callback?'.http_build_query($query + ['state' => $state, 'code' => 'AQT-codigo']))->headers->get('Location');
}

function liConnection(): OAuthConnection
{
    return OAuthConnection::withoutWorkspaceScope()->where('provider', 'linkedin')->firstOrFail();
}

it('sin el Client ID y el secreto de la plataforma no deja empezar y la tarjeta dice qué falta', function () {
    config(['igr-connections.linkedin.client_id' => '', 'igr-connections.linkedin.client_secret' => '']);
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/linkedin/start")->assertUnprocessable();
    $info = collect($this->actingAs($this->owner)->getJson("{$this->api}/connections")->assertOk()->json('providers'))->firstWhere('key', 'linkedin');
    expect($info)->toMatchArray(['configured' => false, 'missing' => ['linkedin.client_id', 'linkedin.client_secret'], 'redirect_uri' => 'https://growth.test/oauth/linkedin/callback']);
});

it('conecta con un clic: pide los permisos de los cuatro productos, guarda los tokens cifrados y elige la única cuenta y página', function () {
    liFakeConnect();
    $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/connections/linkedin/start")->assertOk()->json('url');
    $q = $this->urlQuery($url);
    expect($url)->toStartWith('https://www.linkedin.test/oauth/v2/authorization?')
        ->and($q)->toMatchArray(['response_type' => 'code', 'client_id' => '86abc123xyz', 'redirect_uri' => 'https://growth.test/oauth/linkedin/callback'])
        ->and(explode(' ', $q['scope']))->toBe(['r_ads', 'r_organization_admin', 'r_marketing_leadgen_automation', 'rw_conversions', 'r_organization_social_feed', 'w_organization_social_feed', 'rw_organization_admin', 'r_organization_social'])
        ->and($q)->not->toHaveKey('code_challenge');

    // Otra persona con sesión no puede usar ese `state` (y ya no sirve: es de un solo uso).
    $other = $this->addMember($this->ws, WorkspaceRole::Admin);
    expect((string) $this->actingAs($other)->get('/oauth/linkedin/callback?'.http_build_query(['state' => $q['state'], 'code' => 'AQT-codigo']))->headers->get('Location'))
        ->toBe('https://growth.test/?conexion=invalida');
    expect(OAuthConnection::withoutWorkspaceScope()->count())->toBe(0);
    $q = $this->urlQuery((string) $this->actingAs($this->owner)->postJson("{$this->api}/connections/linkedin/start")->assertOk()->json('url'));

    $location = (string) $this->actingAs($this->owner)->get('/oauth/linkedin/callback?'.http_build_query(['state' => $q['state'], 'code' => 'AQT-codigo']))->headers->get('Location');
    expect($location)->toStartWith("https://growth.test/w/{$this->ws->publicId()}/conexiones?conexion=linkedin&estado=ok&id=oac_");
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'oauth/v2/accessToken') && $r['grant_type'] === 'authorization_code' && $r['code'] === 'AQT-codigo'
        && $r['redirect_uri'] === 'https://growth.test/oauth/linkedin/callback' && $r['client_secret'] === 'li-secret-de-prueba');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'rest/adAccounts?q=search') && $r->hasHeader('LinkedIn-Version', LinkedInApi::VERSION)
        && $r->hasHeader('X-Restli-Protocol-Version', '2.0.0') && $r->hasHeader('Authorization', 'Bearer AQV-acceso-linkedin'));

    $connection = liConnection();
    expect($connection->status)->toBe('active')->and($connection->account_name)->toBe('Clínica Sonrisa Ads')
        ->and($connection->secret('access_token'))->toBe('AQV-acceso-linkedin')->and($connection->secret('refresh_token'))->toBe('AQX-refresh-linkedin')
        ->and($connection->expires_at?->toDateString())->toBe('2027-02-08')
        ->and($connection->asset('linkedin'))->toMatchArray(['ad_account' => 'urn:li:sponsoredAccount:507404993', 'page' => 'urn:li:organization:2414183'])
        ->and($connection->asset('linkedin')['pages'][0])->toMatchArray(['id' => '2414183', 'name' => 'Clínica Sonrisa'])
        ->and((string) DB::table('oauth_connections')->value('credentials'))->not->toContain('AQV-acceso');

    $info = collect($this->actingAs($this->owner)->getJson("{$this->api}/connections")->assertOk()->json('providers'))->firstWhere('key', 'linkedin');
    expect($info['configured'])->toBeTrue()
        ->and($info['connections'][0]['uses'])->toBe(['leads', 'conversions', 'comments'])
        ->and($info['connections'][0]['linkedin'])->toMatchArray(['ad_account' => 'urn:li:sponsoredAccount:507404993', 'page' => 'urn:li:organization:2414183', 'missing_products' => []])
        ->and($info['connections'][0]['linkedin']['reconnect_by'])->toStartWith('2027-12-10')
        ->and(json_encode($info))->not->toContain('AQV-')->not->toContain('AQX-');
    expect(DB::table('audit_logs')->where('action', 'connection.connected')->count())->toBe(1);
});

it('si la app no tiene un producto aprobado, repite la autorización sin ese permiso y la conexión dice en palabras qué falta', function () {
    liFakeConnect('r_ads,r_organization_admin,rw_conversions');
    $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/connections/linkedin/start", ['return' => 'leads'])->assertOk()->json('url');
    $state = $this->urlQuery($url)['state'];

    // LinkedIn rechaza Lead Sync: vuelve a LinkedIn con un `state` nuevo y sin ese permiso.
    $again = (string) $this->actingAs($this->owner)->get('/oauth/linkedin/callback?'.http_build_query([
        'state' => $state, 'error' => 'unauthorized_scope_error', 'error_description' => 'Scope "r_marketing_leadgen_automation" is not authorized for your application',
    ]))->assertRedirect()->headers->get('Location');
    $q = $this->urlQuery($again);
    expect($again)->toStartWith('https://www.linkedin.test/oauth/v2/authorization?')
        ->and($q['scope'])->not->toContain('r_marketing_leadgen_automation')->toContain('rw_conversions')
        ->and($q['state'])->not->toBe($state);

    // Y Community Management tampoco: otra vuelta, ahora sin los dos.
    $third = (string) $this->actingAs($this->owner)->get('/oauth/linkedin/callback?'.http_build_query([
        'state' => $q['state'], 'error' => 'unauthorized_scope_error', 'error_description' => 'Scope "r_organization_social_feed" is not authorized for your application',
    ]))->headers->get('Location');
    $q3 = $this->urlQuery($third);
    expect($q3['scope'])->not->toContain('r_marketing_leadgen_automation')->not->toContain('r_organization_social_feed')->toContain('w_organization_social_feed');

    $location = (string) $this->actingAs($this->owner)->get('/oauth/linkedin/callback?'.http_build_query(['state' => $q3['state'], 'code' => 'AQT-codigo']))->headers->get('Location');
    expect($location)->toStartWith("https://growth.test/w/{$this->ws->publicId()}/leads-de-anuncios?conexion=linkedin&estado=ok");

    $info = collect($this->actingAs($this->owner)->getJson("{$this->api}/connections")->json('providers'))->firstWhere('key', 'linkedin');
    expect($info['connections'][0]['uses'])->toBe(['conversions'])
        ->and($info['connections'][0]['linkedin']['missing_products'])->toBe([
            ['use' => 'leads', 'product' => 'Lead Sync API'],
            ['use' => 'comments', 'product' => 'Community Management API'],
        ]);
});

it('sin el permiso de las cuentas publicitarias (o un permiso que no se entiende) vuelve con el error y el código', function (array $query) {
    liFakeConnect();
    $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/connections/linkedin/start")->assertOk()->json('url');
    $location = (string) $this->actingAs($this->owner)->get('/oauth/linkedin/callback?'.http_build_query($query + ['state' => $this->urlQuery($url)['state']]))->headers->get('Location');
    expect($location)->toContain('estado=error')->toContain('motivo=scopes')->toContain('detalle=unauthorized_scope_error')
        ->and(OAuthConnection::withoutWorkspaceScope()->count())->toBe(0);
})->with([
    'r_ads' => [['error' => 'unauthorized_scope_error', 'error_description' => 'Scope "r_ads" is not authorized for your application']],
    'desconocido' => [['error' => 'unauthorized_scope_error', 'error_description' => 'Scope "r_inventado" is not authorized for your application']],
]);

it('si el canje no trae r_ads la conexión no se guarda y dice que falta un producto de anuncios', function () {
    liFakeConnect('r_organization_social_feed,w_organization_social_feed');
    $location = liConnect($this);
    expect($location)->toContain('estado=error')->toContain('motivo=scopes')->toContain('detalle=unauthorized_scope_error')
        ->and(OAuthConnection::withoutWorkspaceScope()->count())->toBe(0);
});

it('cuenta publicitaria y página: solo de las autorizadas, con auditoría; al volver a conectar se mantienen', function () {
    liFakeConnect(LI_ALL_SCOPES, [
        'api.linkedin.test/rest/adAccounts*' => Http::response(['elements' => [
            ['id' => 507404993, 'name' => 'Clínica Sonrisa Ads', 'currency' => 'COP', 'status' => 'ACTIVE'],
            ['id' => 508000001, 'name' => 'Sonrisa Bogotá', 'currency' => 'COP', 'status' => 'ACTIVE'],
        ]]),
    ]);
    liConnect($this);
    $connection = liConnection();
    expect($connection->asset('linkedin')['ad_account'])->toBeNull()->and($connection->asset('linkedin')['page'])->toBe('urn:li:organization:2414183');

    $assets = $this->actingAs($this->owner)->getJson("{$this->api}/connections/{$connection->publicId()}/assets")->assertOk();
    expect($assets->json('ad_accounts'))->toHaveCount(2)->and($assets->json('ad_account'))->toBeNull();

    $path = "{$this->api}/connections/{$connection->publicId()}/linkedin";
    $this->actingAs($this->owner)->postJson($path, ['ad_account' => 'urn:li:sponsoredAccount:999'])->assertUnprocessable()->assertJsonPath('reason', 'asset');
    $this->actingAs($this->owner)->postJson($path, ['page' => 'urn:li:organization:abc'])->assertUnprocessable()->assertJsonValidationErrors('page');
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->postJson($path, ['ad_account' => 'urn:li:sponsoredAccount:508000001'])->assertForbidden();

    $res = $this->actingAs($this->owner)->postJson($path, ['ad_account' => 'urn:li:sponsoredAccount:508000001'])->assertOk();
    expect($res->json('data.linkedin.ad_account'))->toBe('urn:li:sponsoredAccount:508000001')->and($res->json('data.account_name'))->toBe('Sonrisa Bogotá');
    expect(DB::table('audit_logs')->where('action', 'connection.linkedin_assets_chosen')->count())->toBe(1);

    // Reconectar no pierde lo elegido.
    liConnect($this);
    expect(OAuthConnection::withoutWorkspaceScope()->where('provider', 'linkedin')->count())->toBe(1)
        ->and(liConnection()->asset('linkedin')['ad_account'])->toBe('urn:li:sponsoredAccount:508000001');
});

it('renueva el acceso con el refresh token antes de que venza y pide reconectar si LinkedIn ya no lo acepta', function () {
    liFakeConnect();
    liConnect($this);
    $connection = liConnection();
    $tokens = app(ConnectionTokens::class);
    expect($tokens->needsRenewal($connection))->toBeFalse();

    $this->travel(55)->days();
    expect($tokens->needsRenewal($connection->fresh()))->toBeTrue();
    $this->refake(['www.linkedin.test/oauth/v2/accessToken' => Http::response(['access_token' => 'AQV-renovado', 'expires_in' => 5_184_000, 'refresh_token' => 'AQX-refresh-linkedin', 'refresh_token_expires_in' => 25_000_000, 'scope' => LI_ALL_SCOPES])]);
    $this->artisan('igr:connections:check')->assertSuccessful();
    Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'AQX-refresh-linkedin' && $r['client_id'] === '86abc123xyz');
    $connection = liConnection();
    expect($connection->secret('access_token'))->toBe('AQV-renovado')->and($connection->status)->toBe('active')
        // El año del refresh token no se alarga al renovar.
        ->and(ConnectionAlerts::deadline($connection)?->toDateString())->toBe('2027-12-10');

    // Vencido y sin refresh token válido: a reconectar, con el aviso.
    $this->travel(61)->days();
    $this->refake(['www.linkedin.test/oauth/v2/accessToken' => Http::response(['error' => 'invalid_request', 'error_description' => 'The provided authorization grant or refresh token is invalid, expired or revoked'], 400)]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => expect(fn () => $tokens->accessToken(liConnection()))->toThrow(ConnectionError::class));
    expect(liConnection()->status)->toBe('expired');
});

it('la revisión usa la introspección del token y el aviso sale 7 días antes del año del refresh token', function () {
    liFakeConnect();
    liConnect($this);
    $connection = liConnection();
    Http::fake(['www.linkedin.test/oauth/v2/introspectToken' => Http::response(['active' => true, 'status' => 'active', 'scope' => LI_ALL_SCOPES, 'expires_at' => 1_800_000_000])]);
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/check")->assertOk()->assertJsonPath('data.status', 'active');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'introspectToken') && $r['token'] === 'AQV-acceso-linkedin');

    // El token de acceso dura 60 días pero se renueva solo: el aviso es por el año del refresh token.
    expect(ConnectionAlerts::stateOf($connection))->toBeNull()
        ->and(ConnectionAlerts::stateOf($connection, CarbonImmutable::parse('2027-02-07 09:00:00', 'UTC')))->toBeNull()
        ->and(ConnectionAlerts::stateOf($connection, CarbonImmutable::parse('2027-12-05 09:00:00', 'UTC')))->toBe('expires_7d')
        ->and(ConnectionAlerts::stateOf($connection, CarbonImmutable::parse('2027-12-09 20:00:00', 'UTC')))->toBe('expires_1d');

    $this->refake(['www.linkedin.test/oauth/v2/introspectToken' => Http::response(['active' => false, 'status' => 'revoked'])]);
    $this->actingAs($this->owner)->postJson("{$this->api}/connections/{$connection->publicId()}/check")->assertUnprocessable()->assertJsonPath('reason', 'expired');
    expect(liConnection()->status)->toBe('expired');
});

it('al desconectar borra los tokens (LinkedIn no tiene cómo revocar desde la app) y la conexión deja de servir', function () {
    liFakeConnect();
    liConnect($this);
    $connection = liConnection();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/connections/{$connection->publicId()}")->assertOk();
    $connection = $connection->fresh();
    expect($connection->status)->toBe('revoked')->and($connection->secret('access_token'))->toBeNull()->and($connection->secret('refresh_token'))->toBeNull();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'revoke'));
    expect(LinkedInProvider::deniedScope('Scope "rw_conversions" is not authorized for your application'))->toBe('rw_conversions')
        ->and(LinkedInProvider::deniedScope('algo raro'))->toBeNull()
        ->and(LinkedInProvider::parseScopes('r_ads, rw_conversions r_ads'))->toBe(['r_ads', 'rw_conversions']);
});

it('distingue el 401 del token del 401 de rol, avisa la versión vencida (426) y la versión sale de la configuración (0.69.7)', function () {
    $response = fn (int $status, array $body = []) => new Response(new Psr7Response($status, ['Content-Type' => 'application/json'], json_encode($body)));

    // Token vencido, revocado o vacío: volver a conectar.
    foreach (['Invalid access token', 'The token used in the request has been revoked by the user', 'Empty oauth2 access token', 'Expired access token'] as $message) {
        expect(LinkedInApi::needsReconnect($response(401, ['message' => $message, 'status' => 401])))->toBeTrue();
    }
    expect(LinkedInApi::needsReconnect($response(401)))->toBeTrue();

    // Un 401 de rol (Lead Sync) no se arregla reconectando: se dice qué rol falta y no se reintenta.
    $role = $response(401, ['message' => "The member doesn't have lead access permission", 'status' => 401]);
    expect(LinkedInApi::needsReconnect($role))->toBeFalse()->and(LinkedInApi::isPermissionError($role))->toBeTrue()
        ->and(LinkedInApi::message($role))->toContain('Gestor de formularios de leads')->not->toContain('Vuelve a conectar');
    expect(LinkedInApi::isPermissionError($response(403, ['message' => 'Not enough permissions'])))->toBeTrue()
        ->and(LinkedInApi::isPermissionError($response(429)))->toBeFalse();

    config(['igr-connections.linkedin.version' => '202612']);
    expect(LinkedInApi::version())->toBe('202612')
        ->and(LinkedInApi::message($response(426, ['message' => 'Requested version 20261200 is not active'])))->toContain('202612')->toContain('IGR_LINKEDIN_VERSION');
    config(['igr-connections.linkedin.version' => 'nov-2026']);
    expect(LinkedInApi::version())->toBe(LinkedInApi::VERSION);
});
