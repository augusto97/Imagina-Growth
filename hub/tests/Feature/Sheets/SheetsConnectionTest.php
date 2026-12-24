<?php

use App\Domain\Connections\Actions\UseConnectionForMeasurement;
use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Connections\Support\ConnectionFixtures;

/*
 * Conectar Google Sheets (0.90.0, docs/diseno/conexiones-abiertas.md §2.1): una cuenta por negocio, con un solo permiso, aparte de la de
 * anuncios y de los calendarios. Todo con Http::fake.
 */

uses(ConnectionFixtures::class);

beforeEach(function () {
    $this->setUpConnections();
    $this->back = "https://growth.test/w/{$this->ws->publicId()}/conexiones?tarjeta=sheets&conexion=sheets";
});

/** Empieza la conexión y vuelve de Google con esos permisos; devuelve a dónde quedó la persona. */
function connectSheets($test, string $scope = 'openid email '.SheetsConnection::SCOPE, string $email = 'tienda@gmail.com', ?User $as = null, string $sub = '55'): string
{
    $test->refake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.hojas', 'refresh_token' => 'rt-hojas', 'expires_in' => 3599, 'scope' => $scope,
            'id_token' => implode('.', ['x', rtrim(strtr(base64_encode((string) json_encode(['sub' => $sub, 'email' => $email])), '+/', '-_'), '='), 'firma'])]),
        'oauth2.googleapis.com/revoke' => Http::response([]),
    ]);
    $url = (string) $test->actingAs($as ?? $test->owner)->postJson("{$test->api}/sheets/connect")->assertOk()->json('url');

    return (string) $test->get('/oauth/google/callback?'.http_build_query(['state' => $test->urlQuery($url)['state'], 'code' => '4/c0de']))->headers->get('Location');
}

function sheetsConnection($test): ?OAuthConnection
{
    return SheetsConnection::of($test->ws->id);
}

it('pide un solo permiso, deja elegir la cuenta y vuelve a su tarjeta', function () {
    $url = (string) $this->actingAs($this->owner)->postJson("{$this->api}/sheets/connect")->assertOk()->json('url');
    $q = $this->urlQuery($url);
    expect($url)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')
        ->and($q['scope'])->toBe('openid email https://www.googleapis.com/auth/drive.file')
        ->and($q)->toMatchArray(['access_type' => 'offline', 'prompt' => 'select_account consent', 'code_challenge_method' => 'S256', 'redirect_uri' => 'https://growth.test/oauth/google/callback'])
        ->and($q)->not->toHaveKey('include_granted_scopes');

    $location = connectSheets($this);
    $c = sheetsConnection($this);
    expect($location)->toBe($this->back.'&estado=ok&id='.$c->publicId())
        ->and($c->account_name)->toBe('tienda@gmail.com')->and(SheetsConnection::usable($this->ws->id)?->id)->toBe($c->id)
        ->and((string) DB::table('oauth_connections')->value('credentials'))->not->toContain('rt-hojas');
    $this->getJson("{$this->api}/sheets")->assertOk()->assertJsonPath('connected', true)->assertJsonPath('status', 'active')->assertJsonPath('account', 'tienda@gmail.com');
});

it('si la persona desmarca el permiso o cancela, no guarda nada y dice qué pasó', function () {
    expect(connectSheets($this, 'openid email'))->toBe($this->back.'&estado=error&motivo=scopes&detalle=sheets_scopes')->and(sheetsConnection($this))->toBeNull();

    $state = $this->urlQuery((string) $this->postJson("{$this->api}/sheets/connect")->json('url'))['state'];
    $this->get('/oauth/google/callback?'.http_build_query(['state' => $state, 'error' => 'access_denied']))->assertRedirect($this->back.'&estado=cancelado');
    expect(sheetsConnection($this))->toBeNull();
    $this->getJson("{$this->api}/sheets")->assertOk()->assertJsonPath('connected', false)->assertJsonPath('status', 'none')->assertJsonPath('configured', true);

    config(['igr-connections.google.client_id' => '']);
    $this->getJson("{$this->api}/sheets")->assertOk()->assertJsonPath('configured', false);
    $this->postJson("{$this->api}/sheets/connect")->assertUnprocessable()->assertJsonPath('reason', 'not_configured');
});

it('no aparece en la tarjeta de Google de Medición ni sirve para los anuncios', function () {
    $this->connectGoogle();
    connectSheets($this);
    $c = sheetsConnection($this);
    $google = collect($this->getJson("{$this->api}/connections")->assertOk()->json('providers'))->firstWhere('key', 'google');
    expect($google['connections'])->toHaveCount(1)->and($google['connections'][0]['account_name'])->toBe('duena@pinturas.co');

    foreach (['assets' => 'get', 'check' => 'post', 'measurement' => 'post'] as $path => $method) {
        $this->json($method, "{$this->api}/connections/{$c->publicId()}/{$path}")->assertNotFound();
    }
    $this->deleteJson("{$this->api}/connections/{$c->publicId()}")->assertNotFound();
    expect(fn () => app(CurrentWorkspace::class)->run($this->ws, fn () => app(UseConnectionForMeasurement::class)->handle($c, ['ads_customer_id' => '1234567890'])))->toThrow(ConnectionError::class)
        ->and(AdDestination::withoutWorkspaceScope()->count())->toBe(0);
});

it('cambiar de cuenta reemplaza la anterior y desconectar borra el permiso sin tocar la de anuncios', function () {
    $this->connectGoogle();
    connectSheets($this);
    connectSheets($this, email: 'nueva@gmail.com', sub: '77');
    expect(OAuthConnection::withoutWorkspaceScope()->where('subject', SheetsConnection::SUBJECT)->count())->toBe(1)->and(sheetsConnection($this)->account_name)->toBe('nueva@gmail.com');

    $this->deleteJson("{$this->api}/sheets/connection")->assertOk();
    Http::assertSent(fn ($r) => str_contains($r->url(), 'oauth2.googleapis.com/revoke') && $r['token'] === 'rt-hojas');
    expect(sheetsConnection($this))->toBeNull()
        ->and(OAuthConnection::withoutWorkspaceScope()->where('subject', '')->value('status'))->toBe('active')
        ->and(DB::table('audit_logs')->whereIn('action', ['connection.connected', 'connection.disconnected'])->pluck('action')->countBy()->all())->toBe(['connection.connected' => 3, 'connection.disconnected' => 1]);
    $this->deleteJson("{$this->api}/sheets/connection")->assertNotFound();
});

it('no quita el permiso en Google si esa misma cuenta mide los anuncios', function () {
    $this->connectGoogle();
    connectSheets($this, email: 'duena@pinturas.co', sub: '1098');
    $this->deleteJson("{$this->api}/sheets/connection")->assertOk();
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'oauth2.googleapis.com/revoke'));
});

it('si Google deja de dar permiso, avisa una vez con sus palabras y lleva a la tarjeta', function () {
    Mail::fake();
    connectSheets($this);
    $this->refake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    $this->artisan('igr:connections:check')->assertSuccessful();
    $this->artisan('igr:connections:check')->assertSuccessful();

    Mail::assertSentCount(1);
    Mail::assertSent(ConnectionAlertMail::class, function (ConnectionAlertMail $m) {
        $html = $m->render();

        return $m->envelope()->subject === "Vuelve a conectar Google Sheets en {$this->ws->name}" && str_ends_with($m->url, '/conexiones?tarjeta=sheets')
            && str_contains($html, 'tus hojas de Google dejan de actualizarse') && ! str_contains($html, 'anuncios');
    });
    $alert = $this->getJson("{$this->api}/connections/alerts")->assertOk()->json('data.0');
    expect($alert)->toMatchArray(['kind' => 'connection', 'provider' => 'google', 'subject' => 'sheets', 'state' => 'expired', 'name' => 'tienda@gmail.com']);
    $this->getJson("{$this->api}/sheets")->assertOk()->assertJsonPath('connected', false)->assertJsonPath('status', 'expired')->assertJsonPath('account', 'tienda@gmail.com');
});

it('solo quien administra el negocio la conecta y la desconecta', function () {
    connectSheets($this);
    foreach ([WorkspaceRole::Agent, WorkspaceRole::Marketing, WorkspaceRole::Viewer] as $role) {
        $this->actingAs($this->addMember($this->ws, $role, true));
        $this->postJson("{$this->api}/sheets/connect")->assertForbidden();
        $this->deleteJson("{$this->api}/sheets/connection")->assertForbidden();
    }
    expect(sheetsConnection($this))->not->toBeNull();
});
