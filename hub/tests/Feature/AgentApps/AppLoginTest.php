<?php

use App\Domain\AgentApps\Login\AppTokens;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppCheck;
use App\Domain\AgentApps\Testing\FakeMcpServer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Net\HostResolver;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AgentApps\Support\AppFixtures;

/*
 * Entrar con la cuenta a otra app (0.90.0, docs/diseno/conexiones-abiertas.md §4.2): se abre su pantalla y se vuelve a la nuestra, el permiso es de
 * esa persona y de ese negocio, se renueva solo y, si la app lo quita, se dice y se vuelve a entrar.
 */
uses(AppFixtures::class);

beforeEach(function () {
    $this->setUpApps();
    $this->server = FakeMcpServer::install()->needsLogin()->tool('search_orders', 'Search orders.', ['number' => ['type' => 'string']], ['number'], ['readOnlyHint' => true])
        ->answers('search_orders', fn () => 'enviado');
    $this->actingAs($this->owner);
    $this->start = fn (array $data = []): string => $this->postJson("{$this->api}/agent/apps/login", $data + ['link' => $this->server->url])->assertOk()->json('url');
    $this->back = fn (array $with): TestResponse => $this->get('/oauth/apps/callback?'.http_build_query($with));
    $this->enter = function (): AgentApp {
        ($this->back)($this->server->login->accept(($this->start)()))->assertRedirect();

        return $this->inWs(fn () => AgentApp::query()->sole());
    };
    /** Lo que deja otra persona que termina de entrar, con otra cuenta, mientras se hacía algo con la de antes. */
    $this->reenters = fn (AgentApp $app, array $with = []): Closure => fn () => $this->inWs(function () use ($app, $with): void {
        $row = AgentApp::query()->findOrFail($app->id);
        $row->forceFill(['secrets' => ['access_token' => 'permiso-de-otra-cuenta', 'refresh_token' => 'renovar-otra-cuenta'] + $row->secrets, 'expires_at' => now()->addHour()] + $with)->save();
    });
    /** Con qué volvió: `entrada`, `motivo`, `app`… */
    $this->came = function (TestResponse $r): array {
        parse_str((string) parse_url((string) $r->headers->get('Location'), PHP_URL_QUERY), $q);

        return array_diff_key($q, ['seccion' => 1, 'parte' => 1]);
    };
});

afterEach(fn () => Carbon::setTestNow());

it('pide entrar con la cuenta, se abre su pantalla y vuelve conectada, con todo apagado', function () {
    $this->postJson("{$this->api}/agent/apps", ['link' => $this->server->url])->assertOk()->assertExactJson(['needs' => 'login', 'service' => 'other', 'name' => 'mcp.app.test', 'host' => 'mcp.app.test']);

    $url = ($this->start)();
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    expect($url)->toStartWith('https://entrar.app.test/authorize?')
        ->and($q)->toMatchArray(['response_type' => 'code', 'client_id' => 'cliente-1', 'redirect_uri' => 'http://localhost/oauth/apps/callback', 'code_challenge_method' => 'S256', 'resource' => $this->server->url, 'scope' => 'read write'])
        ->and($this->server->login->sent('/register')[0])->toMatchArray(['application_type' => 'web', 'redirect_uris' => ['http://localhost/oauth/apps/callback'], 'token_endpoint_auth_method' => 'none']);

    $back = ($this->back)($this->server->login->accept($url));
    $app = $this->inWs(fn () => AgentApp::query()->sole());
    expect(($this->came)($back))->toBe(['app' => $app->publicId(), 'entrada' => 'ok'])
        ->and((string) $back->headers->get('Location'))->toStartWith("http://localhost/w/{$this->ws->publicId()}/bandeja/agente?")
        ->and($app->only(['auth', 'status', 'host', 'tools_count', 'name']))->toBe(['auth' => 'login', 'status' => 'on', 'host' => 'mcp.app.test', 'tools_count' => 1, 'name' => 'App de prueba'])
        ->and($app->expires_at->between(now()->addMinutes(55), now()->addMinutes(65)))->toBeTrue()
        ->and($this->inWs(fn () => AgentAction::query()->count()))->toBe(0);
    // El permiso va solo a esa app, en su encabezado; al lugar donde se entra nunca.
    [$access] = $this->server->login->secrets();
    expect(end($this->server->requests)['headers']['authorization'])->toBe('Bearer '.$access)
        ->and((string) json_encode($this->server->login->requests))->not->toContain($access);
});

it('la vuelta sirve una vez, y solo a quien empezó y en su negocio', function () {
    $with = $this->server->login->accept(($this->start)());
    // Otra persona, aunque administre el mismo negocio.
    $other = $this->addMember($this->ws, WorkspaceRole::Admin, twoFactor: true);
    expect((string) $this->actingAs($other)->get('/oauth/apps/callback?'.http_build_query($with))->headers->get('Location'))->toBe('http://localhost/?conexion=invalida');
    // Intentarlo con otra sesión ya lo gastó.
    expect((string) ($this->back)($with)->headers->get('Location'))->toBe('http://localhost/?conexion=invalida')
        ->and($this->server->login->sent('/token'))->toBe([])->and($this->inWs(fn () => AgentApp::query()->count()))->toBe(0);

    $this->actingAs($this->owner);
    $with = $this->server->login->accept(($this->start)());
    ($this->back)($with);
    ($this->back)($with)->assertRedirect('http://localhost/?conexion=invalida');
    expect($this->inWs(fn () => AgentApp::query()->count()))->toBe(1);

    // Una dirección inventada, o de otra conexión.
    foreach ([['state' => 'x.y', 'code' => 'c'], ['code' => 'c'], []] as $bad) {
        ($this->back)($bad)->assertRedirect('http://localhost/?conexion=invalida');
    }
});

it('si mientras tanto le quitaron el permiso en el negocio, no queda nada', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, twoFactor: true);
    $this->actingAs($admin);
    $with = $this->server->login->accept(($this->start)());
    $this->ws->users()->updateExistingPivot($admin->id, ['role' => WorkspaceRole::Agent->value]);
    expect(($this->came)(($this->back)($with)))->toBe(['entrada' => 'error', 'motivo' => 'permiso', 'servicio' => 'other'])
        ->and($this->server->login->sent('/token'))->toBe([]);
});

it('a medias no deja nada, y vence', function () {
    $url = ($this->start)();
    expect($this->inWs(fn () => AgentApp::query()->count()))->toBe(0);
    $with = $this->server->login->accept($url);
    $this->travel(11)->minutes();
    ($this->back)($with)->assertRedirect('http://localhost/?conexion=invalida');
});

it('dijo que no, o contesta otro', function () {
    $state = fn (): string => $this->server->login->accept(($this->start)())['state'];
    expect(($this->came)(($this->back)(['state' => $state(), 'error' => 'access_denied', 'iss' => 'https://entrar.app.test'])))->toBe(['entrada' => 'cancelada', 'servicio' => 'other'])
        ->and(($this->came)(($this->back)(['state' => $state(), 'error' => 'server_error'])))->toBe(['entrada' => 'error', 'motivo' => 'entrada', 'servicio' => 'other'])
        // Un código que llega de otro servidor no se cambia (RFC 9207).
        ->and(($this->came)(($this->back)(['state' => $state(), 'code' => 'x', 'iss' => 'https://otro.test'])))->toBe(['entrada' => 'error', 'motivo' => 'entrada', 'servicio' => 'other'])
        ->and($this->server->login->sent('/token'))->toBe([]);
    $this->server->login->about['authorization_response_iss_parameter_supported'] = true;
    $with = $this->server->login->accept(($this->start)());
    unset($with['iss']);
    expect(($this->came)(($this->back)($with))['motivo'])->toBe('entrada')->and($this->server->login->sent('/token'))->toBe([]);
});

it('el canje falla: se dice y no queda nada a medias', function (int|string $how, string $why) {
    $with = $this->server->login->accept(($this->start)());
    $this->server->login->fail($how);
    expect(($this->came)(($this->back)($with)))->toBe(['entrada' => 'error', 'motivo' => $why, 'servicio' => 'other'])
        ->and($this->inWs(fn () => AgentApp::query()->count()))->toBe(0);
})->with([[400, 'entrada'], [503, 'lenta'], ['timeout', 'lenta']]);

it('el permiso vencido se renueva una vez, aunque dos chats lo pidan juntos', function () {
    $app = ($this->enter)();
    $this->turnOn($app, 'search_orders', ['name' => 'Buscar un pedido']);
    $this->travel(2)->hours();
    $this->server->login->expire();
    FakeAiGateway::install()->callTool('action_buscar_un_pedido', ['number' => '1045'])->reply('Va en camino.');
    $this->customerSays('¿Dónde va mi pedido 1045?');
    expect($this->server->calls)->toHaveCount(1)->and($this->lastSent())->toBe('Va en camino.')
        ->and(array_column($this->server->login->sent('/token'), 'grant_type'))->toBe(['authorization_code', 'refresh_token']);

    // El otro chat ya tenía la app en la mano con el permiso viejo: usa el que se acaba de sacar.
    $this->inWs(function () use ($app): void {
        $access = AppTokens::access($app, Deadline::in(5));
        expect($access->headers['Authorization'])->toBe('Bearer '.$this->server->login->secrets()[0]);
    });
    expect($this->server->login->sent('/token'))->toHaveCount(2)->and($this->inWs(fn () => $app->refresh()->status))->toBe('on');
});

it('la app lo rechaza antes de tiempo: también se renueva, una sola vez', function () {
    $app = ($this->enter)();
    $this->turnOn($app, 'search_orders', ['name' => 'Buscar un pedido']);
    $this->server->login->expire();
    FakeAiGateway::install()->callTool('action_buscar_un_pedido', ['number' => '1045'])->reply('Va en camino.');
    $this->customerSays('¿Dónde va mi pedido 1045?');
    expect($this->server->calls)->toHaveCount(1)->and($this->lastRun()->status)->toBe('succeeded')->and($this->server->login->sent('/token'))->toHaveCount(2);
});

it('si alguien vuelve a entrar mientras se renueva, manda lo nuevo', function () {
    $app = ($this->enter)();
    $this->travel(2)->hours();
    $this->server->login->expire();
    // Un chat pidió renovar y, antes de que contesten, una persona termina de entrar con otra cuenta.
    $this->server->login->meanwhile = ($this->reenters)($app);
    $this->inWs(function () use ($app): void {
        expect(AppTokens::access($app, Deadline::in(5))->headers['Authorization'])->toBe('Bearer permiso-de-otra-cuenta')
            ->and(AgentApp::query()->findOrFail($app->id)->secret('refresh_token'))->toBe('renovar-otra-cuenta');
    });
});

it('si la arreglan mientras se revisa, no se dice que está mal', function () {
    $app = ($this->enter)();
    $this->turnOn($app, 'search_orders', ['name' => 'Buscar un pedido']);
    $this->server->login->forget();
    $this->server->login->meanwhile = ($this->reenters)($app);
    $this->inWs(fn () => app(AppCheck::class)->now($app));
    expect($this->inWs(fn () => AgentApp::query()->findOrFail($app->id)->status))->toBe('on')->and($this->appNotices())->toBe([]);
});

it('lo que se leyó con la cuenta de antes no tapa lo de la que acaba de entrar', function () {
    $app = ($this->enter)();
    $this->server->tool('cancel_order', 'Cancel an order.');
    $this->server->meanwhile = ($this->reenters)($app, ['tools' => [], 'tools_count' => 0]);
    $this->inWs(function () use ($app): void {
        expect(app(AppCheck::class)->now($app))->toBeTrue()->and(AgentApp::query()->findOrFail($app->id)->tools_count)->toBe(0);
    });
});

it('si la app quitó el permiso, se avisa una vez y al volver a entrar es la misma app, con lo que tenía prendido', function () {
    $app = ($this->enter)();
    $action = $this->turnOn($app, 'search_orders', ['name' => 'Buscar un pedido']);
    $this->server->login->forget();
    $this->inWs(fn () => app(AppCheck::class)->now($app));
    expect($app->only(['status', 'problem']))->toBe(['status' => 'login', 'problem' => 'auth'])
        ->and(array_column($this->appNotices(), 'title'))->toBe(['Tu agente ya no puede entrar a App de prueba'])
        ->and($this->appNotices()[0]['body'])->toBe('App de prueba ya no nos deja entrar con tu cuenta. Vuelve a entrar. Mientras tanto, tu agente no la usa.');
    $this->getJson("{$this->api}/agent/apps/{$app->publicId()}")->assertJsonPath('app.status', 'login')->assertJsonPath('app.problem_text', 'App de prueba ya no nos deja entrar con tu cuenta. Vuelve a entrar.');

    // «Cancelar» allá deja todo como estaba, en esa app.
    $url = $this->postJson("{$this->api}/agent/apps/{$app->publicId()}/login")->assertOk()->json('url');
    expect(($this->came)(($this->back)(['state' => $this->server->login->accept($url)['state'], 'error' => 'access_denied'])))->toBe(['app' => $app->publicId(), 'entrada' => 'cancelada']);

    $url = $this->postJson("{$this->api}/agent/apps/{$app->publicId()}/login")->assertOk()->json('url');
    expect(($this->came)(($this->back)($this->server->login->accept($url))))->toBe(['app' => $app->publicId(), 'entrada' => 'ok']);
    $this->inWs(fn () => expect(AgentApp::query()->sole()->status)->toBe('on')->and($action->refresh()->status)->toBe('active')->and($action->down_until)->toBeNull());
});

it('una app que no dice dónde se entra pide una clave', function () {
    $plain = FakeMcpServer::install('https://sinlogin.otra.test/mcp')->needsKey('clave-123')->tool('x');
    $this->postJson("{$this->api}/agent/apps", ['link' => $plain->url])->assertOk()->assertJsonPath('needs', 'key');
    $this->postJson("{$this->api}/agent/apps/login", ['link' => $plain->url])->assertStatus(422)->assertJsonPath('reason', 'no_login');
});

it('no se cree lo que un servidor dice de otro', function () {
    // Se presenta como otro: no es donde se entra.
    $this->server->login->about['issuer'] = 'https://banco.test';
    $this->postJson("{$this->api}/agent/apps", ['link' => $this->server->url])->assertOk()->assertJsonPath('needs', 'key');
});

it('no entra a una red interna aunque la app lo pida, ni por DNS', function () {
    config(['igr.webhooks.allow_private_urls' => false]);
    app()->instance(HostResolver::class, new class extends HostResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'entrar.app.test' ? ['169.254.169.254'] : ['93.184.216.34'];
        }
    });
    $this->postJson("{$this->api}/agent/apps", ['link' => $this->server->url])->assertOk()->assertJsonPath('needs', 'key');
    expect($this->server->login->requests)->toBe([]);
});

it('si lee quiénes somos, no hace falta registrarse', function () {
    config(['app.url' => 'https://panel.ejemplo.test']);
    $this->server->login->about['client_id_metadata_document_supported'] = true;
    parse_str((string) parse_url(($this->start)(), PHP_URL_QUERY), $q);
    expect($q['client_id'])->toBe('https://panel.ejemplo.test/oauth/apps/client.json')->and($this->server->login->sent('/register'))->toBe([]);
    auth('web')->logout();
    $this->getJson('/oauth/apps/client.json')->assertOk()->assertJson(['client_id' => 'https://panel.ejemplo.test/oauth/apps/client.json', 'redirect_uris' => ['https://panel.ejemplo.test/oauth/apps/callback'], 'token_endpoint_auth_method' => 'none']);
});

it('al desconectarla se le dice a la app que ese permiso ya no se usa, y si no contesta da igual', function () {
    $app = ($this->enter)();
    [, $refresh] = $this->server->login->secrets();
    $this->deleteJson("{$this->api}/agent/apps/{$app->publicId()}")->assertOk();
    expect($this->server->login->sent('/revoke'))->toHaveCount(1)->and($this->server->login->sent('/revoke')[0]['token'])->toBe($refresh)
        ->and($this->inWs(fn () => AgentApp::query()->count()))->toBe(0);

    $app = ($this->enter)();
    $this->server->login->fail('timeout');
    $this->deleteJson("{$this->api}/agent/apps/{$app->publicId()}")->assertOk();
    expect($this->inWs(fn () => AgentApp::query()->count()))->toBe(0);
});
