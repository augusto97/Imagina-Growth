<?php

use App\Domain\Backups\Support\BackupRules;
use App\Domain\Workspaces\Models\User;
use App\Support\Net\HostResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Connections\Support\ConnectionFixtures;

/*
 * Plataforma → Copias de seguridad: destinos S3 y Google Drive (0.80.0, docs/despliegue.md §6.1). Aquí, el lado del
 * panel: quién puede, la validación, el pedido que queda para root y que ni las claves ni el permiso de Google se
 * guarden, vuelvan en una respuesta o salgan en los registros. El lado de root: infra/tests/backup/dispatch.sh.
 */

uses(ConnectionFixtures::class);

/** El negocio abierto en el panel al conectar: a ese vuelve. */
const DRIVE_WORKSPACE = 'ws_01MAF2C1ER18RNVN3KJ8PK8MA0';
const DRIVE_SCOPES = 'openid https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/drive.file';

beforeEach(function () {
    $this->stateDir = sys_get_temp_dir().'/growth-backups-'.bin2hex(random_bytes(6));
    mkdir($this->stateDir);
    config([
        'growth.state_path' => $this->stateDir,
        'app.url' => 'https://growth.test',
        'igr-connections.google.client_id' => '123456-abc.apps.googleusercontent.com',
        'igr-connections.google.client_secret' => 'GOCSPX-secreto-app',
    ]);
    $this->admin = $this->userWith2fa(['is_platform_admin' => true, 'password' => Hash::make('clave-admin-2026')]);
    $this->request = fn (): ?array => is_file($this->stateDir.'/backup-request.json')
        ? json_decode((string) file_get_contents($this->stateDir.'/backup-request.json'), true) : null;
    $this->publish = fn (array $status) => file_put_contents($this->stateDir.'/backup-status.json', json_encode(['version' => 1, 'configured' => true, 'managed' => true] + $status));
    $this->s3 = fn (array $over = []): array => array_replace([
        'type' => 's3', 'provider' => 'aws', 'bucket' => 'copias-growth', 'path' => 'growth', 'region' => 'us-east-1', 'endpoint' => null,
        'access_key' => 'AKIAEJEMPLO12345WXYZ', 'secret_key' => 'secretoS3/de+prueba0123456789', 'keep_days' => 30,
        'encryption_password' => 'frase de cifrado larga', 'current_password' => 'clave-admin-2026',
    ], $over);
    $this->save = fn (array $body) => $this->actingAs($this->admin)->putJson('/api/platform/backups/settings', $body);
    // Todo lo que se escribe en los registros durante la prueba.
    $this->logged = '';
    Log::listen(function ($entry) {
        $this->logged .= $entry->message.' '.json_encode($entry->context)."\n";
    });
});

afterEach(fn () => exec('rm -rf '.escapeshellarg($this->stateDir)));

// ── S3 ───────────────────────────────────────────────────────────────────────────

it('guarda un destino S3: las claves van solo en el pedido a root', function () {
    $response = ($this->save)(($this->s3)())->assertStatus(202)->assertJsonPath('pending.action', 'configure');
    $request = ($this->request)();
    expect(fileperms($this->stateDir.'/backup-request.json') & 0777)->toBe(0600)
        ->and($request['config'])->toBe([
            'type' => 's3', 'provider' => 'aws', 'bucket' => 'copias-growth', 'path' => 'growth', 'region' => 'us-east-1', 'endpoint' => null, 'keep_days' => 30,
            'heartbeats' => ['mariadb' => null, 'clickhouse' => null, 'verify' => null],
        ])
        ->and($request['secrets'])->toBe(['access_key' => 'AKIAEJEMPLO12345WXYZ', 'secret_key' => 'secretoS3/de+prueba0123456789', 'encryption_password' => 'frase de cifrado larga']);
    $audit = (string) DB::table('audit_logs')->where('action', 'platform.backups_configured')->value('changes');
    expect(json_decode($audit, true))->toMatchArray(['type' => 's3', 'provider' => 'aws', 'bucket' => 'copias-growth', 'keys_changed' => true, 'encryption_changed' => true]);
    foreach ([(string) $response->getContent(), $audit, $this->logged] as $text) {
        expect($text)->not->toContain('AKIAEJEMPLO')->not->toContain('secretoS3')->not->toContain('frase de cifrado');
    }
});

it('S3: las claves guardadas sirven para el mismo servicio; con otro las pide', function () {
    ($this->publish)(['destination' => ['type' => 's3', 'provider' => 'aws', 'bucket' => 'copias-growth'], 'secrets' => ['s3' => true, 'encryption' => true]]);
    $keep = ['access_key' => null, 'secret_key' => null, 'encryption_password' => null];
    ($this->save)(($this->s3)([...$keep, 'provider' => 'r2', 'region' => null, 'endpoint' => str_repeat('a1', 16).'.r2.cloudflarestorage.com']))
        ->assertStatus(422)->assertJsonValidationErrors('access_key');
    expect(($this->request)())->toBeNull();
    ($this->save)(($this->s3)([...$keep, 'keep_days' => 15]))->assertStatus(202);
    expect(($this->request)()['secrets'])->toBe(['access_key' => null, 'secret_key' => null, 'encryption_password' => null]);
});

it('S3: cada servicio con su dirección y su región', function (string $provider, ?string $region, string $endpoint, ?string $sent) {
    ($this->save)(($this->s3)(['provider' => $provider, 'region' => $region, 'endpoint' => $endpoint]))->assertStatus(202);
    expect(($this->request)()['config'])->toMatchArray(['provider' => $provider, 'region' => $sent, 'endpoint' => $endpoint]);
})->with([
    ['r2', null, '0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com', 'auto'],
    ['r2', null, '0123456789abcdef0123456789abcdef.eu.r2.cloudflarestorage.com', 'auto'],
    ['b2', 'us-east-005', 's3.us-east-005.backblazeb2.com', 'us-east-005'],
    ['wasabi', 'us-east-1', 's3.wasabisys.com', 'us-east-1'],
    ['spaces', 'nyc3', 'nyc3.digitaloceanspaces.com', 'nyc3'],
    ['hetzner', 'nbg1', 'nbg1.your-objectstorage.com', 'nbg1'],
    ['gcs', null, 'storage.googleapis.com', null],
    ['other', null, 's3.ejemplo.com', null],
]);

it('S3: valida cada campo con las mismas listas blancas que root', function (array $over, string $field) {
    ($this->save)(($this->s3)($over))->assertStatus(422)->assertJsonValidationErrors($field);
    expect(($this->request)())->toBeNull();
})->with([
    'tipo desconocido' => [['type' => 'ftp'], 'type'],
    'servicio desconocido' => [['provider' => 'dropbox'], 'provider'],
    'sin bucket' => [['bucket' => null], 'bucket'],
    'bucket con barra' => [['bucket' => 'copias/otra'], 'bucket'],
    'bucket con ..' => [['bucket' => 'copias..growth'], 'bucket'],
    'bucket con salto de línea' => [['bucket' => "copias\n[otra]"], 'bucket'],
    'carpeta ..' => [['path' => '../otra'], 'path'],
    'sin región' => [['region' => null], 'region'],
    'región con salto de línea' => [['region' => "us-east-1\nacl = public-read"], 'region'],
    'Amazon con dirección' => [['endpoint' => 's3.amazonaws.com'], 'endpoint'],
    'otro sin dirección' => [['provider' => 'other'], 'endpoint'],
    'dirección con https' => [['provider' => 'other', 'endpoint' => 'https://s3.ejemplo.com'], 'endpoint'],
    'dirección con puerto' => [['provider' => 'other', 'endpoint' => 's3.ejemplo.com:9000'], 'endpoint'],
    'dirección con corchetes' => [['provider' => 'other', 'endpoint' => '[::1]'], 'endpoint'],
    'dirección con salto de línea' => [['provider' => 'other', 'endpoint' => "s3.ejemplo.com\n[growth-backup]"], 'endpoint'],
    'IP privada' => [['provider' => 'other', 'endpoint' => '10.0.0.5'], 'endpoint'],
    'IP pública' => [['provider' => 'other', 'endpoint' => '8.8.8.8'], 'endpoint'],
    'localhost' => [['provider' => 'other', 'endpoint' => 'localhost'], 'endpoint'],
    'nombre interno' => [['provider' => 'other', 'endpoint' => 'metadata.google.internal'], 'endpoint'],
    'R2 con dirección de otro' => [['provider' => 'r2', 'endpoint' => 's3.ejemplo.com'], 'endpoint'],
    'clave de acceso con espacios' => [['access_key' => 'AKIA 1234'], 'access_key'],
    'solo la clave secreta' => [['access_key' => null], 'access_key'],
    'clave secreta con salto de línea' => [['secret_key' => "abcdefgh\nendpoint = https://malo.example"], 'secret_key'],
    'sin frase de cifrado' => [['encryption_password' => null], 'encryption_password'],
    'días 0' => [['keep_days' => 0], 'keep_days'],
]);

it('S3: la dirección de «otro servicio» tiene que llevar a una IP pública', function () {
    config(['igr.webhooks.allow_private_urls' => false]);
    app()->bind(HostResolver::class, fn () => new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return $host === 's3.interno.example' ? ['10.0.0.8'] : ['93.184.216.34'];
        }
    });
    ($this->save)(($this->s3)(['provider' => 'other', 'endpoint' => 's3.interno.example']))->assertStatus(422)->assertJsonValidationErrors('endpoint');
    ($this->save)(($this->s3)(['provider' => 'other', 'endpoint' => 's3.publico.example']))->assertStatus(202);
});

it('muestra el destino S3 sin las claves (solo el final de la de acceso)', function () {
    ($this->publish)([
        'destination' => ['type' => 's3', 'provider' => 'b2', 'bucket' => 'copias', 'path' => 'growth', 'region' => 'us-east-005', 'endpoint' => 's3.us-east-005.backblazeb2.com', 'access_key_hint' => 'WXYZ', 'keep_days' => 30, 'secret_key' => 'no-debe-salir'],
        'secrets' => ['s3' => true, 'encryption' => true],
    ]);
    $response = $this->actingAs($this->admin)->getJson('/api/platform/backups')->assertOk()
        ->assertJsonPath('destination', ['type' => 's3', 'provider' => 'b2', 'bucket' => 'copias', 'path' => 'growth', 'region' => 'us-east-005', 'endpoint' => 's3.us-east-005.backblazeb2.com', 'access_key_hint' => 'WXYZ', 'keep_days' => 30])
        ->assertJsonPath('secrets.s3', true);
    expect((string) $response->getContent())->not->toContain('no-debe-salir');
    $this->actingAs($this->admin)->postJson('/api/platform/backups/install-key', ['password' => 'x', 'current_password' => 'clave-admin-2026'])
        ->assertStatus(422)->assertJsonPath('error', 'auth_not_key');
});

// ── Google Drive ─────────────────────────────────────────────────────────────────

/** Empieza la conexión y devuelve la query de la pantalla de Google. */
function startDrive(object $test): array
{
    return $test->urlQuery((string) $test->actingAs($test->admin)->postJson('/api/platform/backups/drive/connect', ['current_password' => 'clave-admin-2026', 'workspace' => DRIVE_WORKSPACE])->assertOk()->json('url'));
}

function driveCallback(object $test, array $query, ?User $as = null): string
{
    return (string) $test->actingAs($as ?? $test->admin)->get('/oauth/google/callback?'.http_build_query($query))->assertRedirect()->headers->get('Location');
}

function driveToken(object $test, array $over = []): array
{
    return array_replace(['access_token' => 'ya29.permiso-corto', 'refresh_token' => '1//0gPermisoLargo', 'expires_in' => 3599, 'scope' => DRIVE_SCOPES, 'id_token' => $test->idToken('copias@imagina.test')], $over);
}

it('solo un superadmin con 2FA y su contraseña empieza la conexión con Google Drive', function () {
    $url = '/api/platform/backups/drive/connect';
    $this->actingAs($this->userWith2fa())->postJson($url, ['current_password' => 'x'])->assertForbidden();
    $this->actingAs(User::factory()->create(['is_platform_admin' => true]))->postJson($url, ['current_password' => 'x'])->assertForbidden();
    $this->actingAs($this->admin)->postJson($url, ['current_password' => 'otra'])->assertStatus(422)->assertJsonPath('error', 'invalid_password');
    $this->actingAs($this->admin)->postJson($url)->assertStatus(422)->assertJsonValidationErrors('current_password');
    $this->actingAs($this->admin)->postJson($url, ['current_password' => 'clave-admin-2026', 'workspace' => '../../otro'])->assertStatus(422)->assertJsonValidationErrors('workspace');
    config(['igr-connections.google.client_secret' => '']);
    $this->actingAs($this->admin)->postJson($url, ['current_password' => 'clave-admin-2026'])->assertStatus(422)->assertJsonPath('error', 'google_app_missing');
    $this->actingAs($this->admin)->getJson('/api/platform/backups')->assertJsonPath('drive.app_configured', false)->assertJsonPath('drive.connected', false);
    expect(DB::table('oauth_states')->count())->toBe(0);
});

it('conecta Google Drive: pide solo sus archivos y el correo, y el permiso va directo a root', function () {
    Http::fake(['oauth2.googleapis.com/token' => Http::response(driveToken($this))]);
    $q = startDrive($this);
    expect($q)->toMatchArray([
        'client_id' => '123456-abc.apps.googleusercontent.com', 'redirect_uri' => 'https://growth.test/oauth/google/callback',
        'scope' => 'openid email https://www.googleapis.com/auth/drive.file', 'access_type' => 'offline', 'prompt' => 'select_account consent', 'code_challenge_method' => 'S256',
    ])->not->toHaveKey('include_granted_scopes');

    expect(driveCallback($this, ['state' => $q['state'], 'code' => '4/c0de']))->toBe('https://growth.test/w/'.DRIVE_WORKSPACE.'/plataforma?pestana=backups&drive=ok');
    Http::assertSent(fn (Request $r) => $r['code'] === '4/c0de'
        && rtrim(strtr(base64_encode(hash('sha256', (string) $r['code_verifier'], true)), '+/', '-_'), '=') === $q['code_challenge']);

    $request = ($this->request)();
    expect(fileperms($this->stateDir.'/backup-request.json') & 0777)->toBe(0600)
        ->and($request)->toMatchArray([
            'action' => 'connect_drive', 'requested_by' => $this->admin->publicId(),
            'config' => ['client_id' => '123456-abc.apps.googleusercontent.com', 'account' => 'copias@imagina.test'],
        ])
        ->and($request['secrets'])->toMatchArray(['client_secret' => 'GOCSPX-secreto-app', 'access_token' => 'ya29.permiso-corto', 'refresh_token' => '1//0gPermisoLargo'])
        ->and($request['secrets']['expires_at'])->toMatch('/^20\d\d-\d\d-\d\dT\d\d:\d\d:\d\dZ$/');

    // Ni en la base (no es una conexión), ni en la auditoría, ni en los registros, ni en la respuesta.
    $audit = (string) DB::table('audit_logs')->where('action', 'platform.backups_drive_connected')->value('changes');
    $body = (string) $this->actingAs($this->admin)->getJson('/api/platform/backups')->assertJsonPath('pending.action', 'connect_drive')->getContent();
    expect(DB::table('oauth_connections')->count())->toBe(0)->and($audit)->not->toBe('')->not->toContain('copias@imagina.test');
    foreach ([$audit, $body, $this->logged] as $text) {
        expect($text)->not->toContain('ya29')->not->toContain('PermisoLargo')->not->toContain('GOCSPX');
    }
});

it('sin el negocio en el pedido, vuelve al primero de la persona', function () {
    Http::fake(['oauth2.googleapis.com/token' => Http::response(driveToken($this))]);
    $ws = $this->workspaceFor($this->admin);
    $url = (string) $this->actingAs($this->admin)->postJson('/api/platform/backups/drive/connect', ['current_password' => 'clave-admin-2026'])->assertOk()->json('url');
    expect(driveCallback($this, ['state' => $this->urlQuery($url)['state'], 'code' => 'c']))->toBe('https://growth.test/w/'.$ws->publicId().'/plataforma?pestana=backups&drive=ok');
});

it('el state de Google Drive es de un solo uso, de esa persona, y no sirve para otra cosa', function () {
    Http::fake(['oauth2.googleapis.com/token' => Http::response(driveToken($this))]);
    // Sin saber de qué negocio salió, vuelve a la misma pestaña de la plataforma, que dice qué pasó (0.84.0).
    $invalid = 'https://growth.test/plataforma?pestana=backups&drive=error&motivo=state';

    // De otra persona (aunque también sea superadmin): se gasta y no sirve ni para quien lo pidió.
    $state = startDrive($this)['state'];
    expect(driveCallback($this, ['state' => $state, 'code' => 'c'], $this->userWith2fa(['is_platform_admin' => true])))->toBe($invalid)
        ->and(driveCallback($this, ['state' => $state, 'code' => 'c']))->toBe($invalid);
    // Vencido.
    $state = startDrive($this)['state'];
    $this->travel(11)->minutes();
    expect(driveCallback($this, ['state' => $state, 'code' => 'c']))->toBe($invalid);
    $this->travelBack();
    // Con la firma cambiada ya no es de este flujo: lo atiende el de siempre, que tampoco lo acepta.
    expect(driveCallback($this, ['state' => startDrive($this)['state'].'x', 'code' => 'c']))->toBe('https://growth.test/?conexion=invalida');
    expect(($this->request)())->toBeNull();
    Http::assertNothingSent();

    // Usado una vez bien, la segunda no.
    $state = startDrive($this)['state'];
    expect(driveCallback($this, ['state' => $state, 'code' => 'c']))->toEndWith('drive=ok');
    unlink($this->stateDir.'/backup-request.json');
    expect(driveCallback($this, ['state' => $state, 'code' => 'c']))->toBe($invalid)->and(($this->request)())->toBeNull();
});

it('si dejó de ser superadmin o quitó la verificación en dos pasos, la vuelta no conecta', function (array $change) {
    Http::fake();
    $state = startDrive($this)['state'];
    $this->admin->forceFill($change)->save();
    expect(driveCallback($this, ['state' => $state, 'code' => 'c'], $this->admin->refresh()))->toEndWith('drive=error&motivo=forbidden')->and(($this->request)())->toBeNull();
    Http::assertNothingSent();
})->with([
    'sin ser superadmin' => [['is_platform_admin' => false]],
    'sin 2FA' => [['two_factor_secret' => null, 'two_factor_confirmed_at' => null]],
]);

it('la vuelta dice qué pasó cuando no se conecta', function () {
    expect(driveCallback($this, ['state' => startDrive($this)['state'], 'error' => 'access_denied']))->toEndWith('drive=cancelado')
        ->and(driveCallback($this, ['state' => startDrive($this)['state'], 'error' => 'admin_policy_enforced']))->toEndWith('drive=error&motivo=provider&detalle=admin_policy_enforced');

    Http::fake(['oauth2.googleapis.com/token' => Http::sequence()
        ->push(driveToken($this, ['scope' => 'openid https://www.googleapis.com/auth/userinfo.email']))
        ->push(driveToken($this, ['refresh_token' => null]))
        ->push(['error' => 'invalid_client'], 401)]);
    // Desmarcó el permiso de Drive; Google no dio el permiso largo; el secreto de la app no sirve.
    expect(driveCallback($this, ['state' => startDrive($this)['state'], 'code' => 'c']))->toEndWith('drive=error&motivo=scopes')
        ->and(driveCallback($this, ['state' => startDrive($this)['state'], 'code' => 'c']))->toEndWith('drive=error&motivo=exchange&detalle=no_refresh_token')
        ->and(driveCallback($this, ['state' => startDrive($this)['state'], 'code' => 'c']))->toEndWith('drive=error&motivo=exchange&detalle=invalid_client')
        ->and(($this->request)())->toBeNull()
        ->and($this->logged)->not->toContain('ya29')->not->toContain('PermisoLargo');

    // Otro pedido en curso: no se gasta el código.
    $state = startDrive($this)['state'];
    file_put_contents($this->stateDir.'/backup-request.json', json_encode(['id' => 'bkp_otroPedido', 'action' => 'refresh']));
    expect(driveCallback($this, ['state' => $state, 'code' => 'c']))->toEndWith('drive=error&motivo=busy')->and(($this->request)()['id'])->toBe('bkp_otroPedido');
    $this->actingAs($this->admin)->postJson('/api/platform/backups/drive/connect', ['current_password' => 'clave-admin-2026'])->assertStatus(409);
});

it('guarda Google Drive como destino solo con la cuenta conectada', function () {
    $body = ['type' => 'drive', 'path' => 'Imagina Growth – Copias', 'keep_days' => 30, 'encryption_password' => 'frase de cifrado larga', 'current_password' => 'clave-admin-2026'];
    ($this->publish)(['drive' => null]);
    ($this->save)($body)->assertStatus(422)->assertJsonValidationErrors('type');
    ($this->publish)(['drive' => ['account' => 'copias@imagina.test', 'connected_at' => '2026-12-22T10:00:00Z', 'token' => 'no-debe-salir']]);
    foreach (['../otra', '/raiz', 'con [corchetes]', "a\nb", 'termina /x', '#hoja'] as $path) {
        ($this->save)(['path' => $path] + $body)->assertStatus(422)->assertJsonValidationErrors('path');
    }
    expect(($this->request)())->toBeNull();
    $response = ($this->save)($body)->assertStatus(202)
        ->assertJsonPath('drive', ['app_configured' => true, 'project' => '123456', 'connected' => true, 'account' => 'copias@imagina.test', 'connected_at' => '2026-12-22T10:00:00Z']);
    expect((string) $response->getContent())->not->toContain('no-debe-salir')
        ->and(($this->request)()['config'])->toMatchArray(['type' => 'drive', 'path' => 'Imagina Growth – Copias', 'keep_days' => 30])
        ->and(($this->request)()['secrets'])->toBe(['encryption_password' => 'frase de cifrado larga']);
});

it('las listas blancas del panel son las mismas del despachador de root', function () {
    $script = (string) file_get_contents(base_path('../infra/backup/growth-backup-dispatch'));
    foreach (['RE_BUCKET' => BackupRules::BUCKET, 'RE_REGION' => BackupRules::REGION, 'RE_ACCESS_KEY' => BackupRules::ACCESS_KEY, 'RE_SECRET_KEY' => BackupRules::SECRET_KEY, 'RE_DRIVE_PATH' => BackupRules::DRIVE_PATH] as $name => $rule) {
        preg_match("/^{$name}='(.*)'$/m", $script, $m);
        // En PHP: sin los delimitadores, sin el «sin ..» de los buckets (en bash va aparte) y con $ en vez de \z.
        $php = str_replace(['\/', '(?!.*\.\.)'], ['/', ''], (string) preg_replace('/^\/|\/u?D$/', '', $rule));
        expect($php)->toBe(str_replace('\z', '$', $m[1] ?? ''), $name);
    }
});
