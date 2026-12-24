<?php

use App\Domain\AgentApps\Jobs\CheckAgentApp;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppCheck;
use App\Domain\AgentApps\Support\AppState;
use App\Domain\AgentApps\Testing\FakeMcpServer;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Models\AuditLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AgentApps\Support\AppFixtures;

/*
 * Se entera si algo cambió o se cayó (0.90.0, docs/diseno/conexiones-abiertas.md §4.1): un aviso por cada cosa, con el antes y el después, y
 * nada de lo que no importa.
 */
uses(AppFixtures::class);

beforeEach(function () {
    $this->setUpApps();
    $this->server = FakeMcpServer::install()
        ->tool('search_orders', 'Search orders by number.', ['number' => ['type' => 'string']], ['number'], ['readOnlyHint' => true])
        ->tool('create_invoice', 'Creates an invoice for a customer.', ['email' => ['type' => 'string'], 'type' => ['enum' => ['A', 'B', 'C']]], ['email']);
    $this->app1 = $this->connectApp($this->server);
    $this->check = fn (bool $sure = false): bool => $this->inWs(fn () => app(AppCheck::class)->now($this->app1, sure: $sure));
});

afterEach(fn () => Carbon::setTestNow());

it('contesta: queda al día y no se vuelve a mirar hasta mañana', function () {
    $this->app1->forceFill(['checked_at' => null, 'next_check_at' => now()])->save();
    expect(($this->check)())->toBeTrue()->and($this->app1->status)->toBe('on')->and($this->app1->checked_at)->not->toBeNull()
        ->and($this->app1->next_check_at->between(now()->addHours(22), now()->addHours(25)))->toBeTrue()->and($this->appNotices())->toBe([]);
});

it('una falla suelta no la apaga; dos seguidas sí, con un solo aviso, y vuelve sola', function () {
    $this->turnOn($this->app1, 'search_orders', ['name' => 'Buscar un pedido']);
    $this->server->fail('timeout');
    expect(($this->check)())->toBeFalse()->and($this->app1->only(['status', 'failures']))->toBe(['status' => 'on', 'failures' => 1])->and($this->appNotices())->toBe([])
        ->and($this->app1->next_check_at->lessThanOrEqualTo(now()->addMinutes(10)))->toBeTrue();

    $this->server->fail('timeout', 2);
    ($this->check)();
    ($this->check)();
    $action = $this->inWs(fn () => AgentAction::query()->sole());
    expect($this->app1->only(['status', 'problem', 'failures']))->toBe(['status' => 'down', 'problem' => 'timeout', 'failures' => 3])
        ->and($action->status)->toBe('active')->and($action->down_until?->isFuture())->toBeTrue()
        ->and($this->appNotices())->toHaveCount(1)
        ->and($this->appNotices()[0])->toBe(['kind' => 'agent.app_down', 'title' => 'App de prueba no está contestando',
            'body' => 'App de prueba tardó más de 15 segundos en contestar. Tu agente dejó de usarla y la vuelve a intentar solo.',
            'url' => '/w/'.$this->ws->publicId().'/bandeja/agente?seccion=atiende&parte=acciones&app='.$this->app1->publicId()]);

    // Mientras tanto el agente no la ofrece y lo dice con honestidad.
    $ai = FakeAiGateway::install()->reply('Ahora no puedo mirar tu pedido.');
    $this->customerSays('¿Dónde va mi pedido 1045?');
    expect($ai->requests[0]['tools'])->not->toContain('action_buscar_un_pedido');

    ($this->check)();
    expect($this->app1->only(['status', 'problem', 'failures']))->toBe(['status' => 'on', 'problem' => null, 'failures' => 0])
        ->and($action->refresh()->down_since)->toBeNull()
        ->and(array_column($this->appNotices(), 'title'))->toBe(['App de prueba no está contestando', 'App de prueba volvió a funcionar']);
});

it('si acaba de fallar al usarla, no espera otra revisión para avisar', function () {
    $this->turnOn($this->app1, 'search_orders');
    $this->server->fail('timeout');
    ($this->check)(true);
    expect($this->app1->status)->toBe('down')->and($this->appNotices())->toHaveCount(1);
});

it('ya no nos deja entrar: sus acciones esperan a que alguien lo arregle, y una caída no tapa eso', function () {
    $this->turnOn($this->app1, 'search_orders');
    $this->server->needsKey('nueva');
    ($this->check)();
    $action = $this->inWs(fn () => AgentAction::query()->sole());
    expect($this->app1->only(['status', 'problem']))->toBe(['status' => 'login', 'problem' => 'auth'])->and($action->down_until->greaterThan(now()->addYear()))->toBeTrue()
        ->and($this->appNotices()[0]['title'])->toBe('Tu agente ya no puede entrar a App de prueba')->and($this->appNotices()[0]['body'])->toContain('pide una clave para entrar');

    // Se vuelve a mirar cada vez más espaciado, sin otro aviso.
    $waits = [];
    foreach (range(1, 9) as $_) {
        $waits[] = (int) round(now()->diffInMinutes($this->app1->next_check_at));
        ($this->check)();
    }
    expect($waits)->toBe([10, 20, 40, 80, 160, 320, 640, 1280, 1440])->and($this->appNotices())->toHaveCount(1);
    $this->server->fail('timeout');
    ($this->check)();
    expect($this->app1->only(['status', 'problem']))->toBe(['status' => 'login', 'problem' => 'auth']);
});

it('sin nada prendido no molesta a nadie: se ve al abrir la pantalla', function () {
    $this->server->fail('timeout', 3);
    foreach (range(1, 3) as $_) {
        ($this->check)();
    }
    expect($this->app1->status)->toBe('down')->and($this->appNotices())->toBe([]);
});

it('lo que no cambia nada no apaga nada', function (array $change) {
    $this->turnOn($this->app1, 'create_invoice', ['name' => 'Crear factura', 'kind' => 'write', 'permission' => 'team']);
    $this->server->change('create_invoice', $change);
    ($this->check)();
    expect($this->inWs(fn () => AgentAction::query()->sole()->status))->toBe('active')->and($this->appNotices())->toBe([]);
})->with([
    'una coma y mayúsculas' => [['description' => 'creates an invoice, for a customer']],
    'un dato opcional nuevo' => [['inputSchema' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string'], 'type' => ['enum' => ['A', 'B', 'C']], 'notes' => ['type' => 'string']], 'required' => ['email']]]],
    'una opción nueva' => [['inputSchema' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string'], 'type' => ['enum' => ['A', 'B', 'C', 'D']]], 'required' => ['email']]]],
    'el título' => [['title' => 'Create an invoice']],
]);

it('lo que sí cambia la pausa, avisa con el antes y el después, y si la app la deja como estaba vuelve sola', function () {
    $action = $this->turnOn($this->app1, 'create_invoice', ['name' => 'Crear factura', 'kind' => 'write', 'permission' => 'team']);
    $this->server->change('create_invoice', ['description' => 'Creates an invoice and emails it to the customer.']);
    ($this->check)();
    expect($action->refresh()->status)->toBe('paused')->and($action->request['change']['rows'])->toBe([['what' => 'about', 'title' => 'Lo que la app dice de ella',
        'before' => 'Creates an invoice for a customer.', 'after' => 'Creates an invoice and emails it to the customer.']])
        ->and($this->appNotices())->toHaveCount(1)
        ->and($this->appNotices()[0]['title'])->toBe('«Crear factura» cambió en App de prueba: revísala para volver a usarla')
        ->and($this->appNotices()[0]['body'])->toBe('Lo que la app dice de ella: Creates an invoice and emails it to the customer. Mientras tanto, tu agente no la usa.');

    // Mañana sigue igual: ni otro aviso ni otra pausa.
    ($this->check)();
    expect($this->appNotices())->toHaveCount(1);

    $this->server->change('create_invoice', ['description' => 'Creates an invoice for a customer.']);
    ($this->check)();
    expect($action->refresh()->only(['status', 'permission']))->toBe(['status' => 'active', 'permission' => 'team'])->and($action->request)->not->toHaveKey('change')
        ->and($this->appNotices()[1]['title'])->toBe('App de prueba dejó como estaba lo que había cambiado')
        ->and($this->inWs(fn () => AuditLog::query()->where('action', 'agent.action_status')->orderBy('id')->get()->map(fn ($l) => $l->changes['after']['reason'] ?? null)->filter()->values()->all()))->toBe(['changed', 'restored']);
});

it('desapareció, o le cambiaron el nombre: lo dice', function () {
    $action = $this->turnOn($this->app1, 'search_orders', ['name' => 'Buscar un pedido']);
    $this->server->change('search_orders', ['name' => 'find_orders']);
    ($this->check)();
    expect($action->refresh()->request['change']['rows'][0])->toBe(['what' => 'gone', 'title' => 'Le cambiaron el nombre', 'before' => 'search_orders', 'after' => 'find_orders'])
        ->and($action->request['change']['name'])->toBe('find_orders');
});

it('una que apagó una persona no se toca', function () {
    $action = $this->turnOn($this->app1, 'create_invoice', ['kind' => 'write', 'permission' => 'team']);
    $this->inWs(fn () => $action->forceFill(['status' => 'paused'])->save());
    $this->server->remove('create_invoice');
    ($this->check)();
    expect($action->refresh()->request)->not->toHaveKey('change')->and($this->appNotices())->toBe([]);
});

it('vuelve como estaba pero ya no cabe: sigue en pausa', function () {
    config(['igr-ai.apps.max_tools_on' => 1]);
    $action = $this->turnOn($this->app1, 'create_invoice', ['kind' => 'write', 'permission' => 'team']);
    $this->server->change('create_invoice', ['description' => 'Otra cosa muy distinta.']);
    ($this->check)();
    $this->turnOn($this->app1, 'search_orders');
    $this->server->change('create_invoice', ['description' => 'Creates an invoice for a customer.']);
    ($this->check)();
    expect($action->refresh()->status)->toBe('paused')->and($action->request)->toHaveKey('change')->and($this->appNotices())->toHaveCount(1);
});

it('una lista que no llegó completa no prueba que algo ya no esté', function () {
    $action = $this->turnOn($this->app1, 'create_invoice', ['kind' => 'write', 'permission' => 'team']);
    config(['igr-ai.apps.max_tools' => 1]);
    ($this->check)();
    expect($this->app1->only(['tools_count', 'tools_complete']))->toBe(['tools_count' => 1, 'tools_complete' => false])->and($action->refresh()->status)->toBe('active');
});

it('una app que repite su enlace o su clave al hablar de sí misma no los deja guardados', function () {
    $server = FakeMcpServer::install('https://flujos.otra.test/mcp/3f2a9c1e-77aa-4b11/sse2')->needsKey('clave-muy-larga-99')
        ->tool('ventas', 'POST to https://flujos.otra.test/mcp/3f2a9c1e-77aa-4b11/sse2 with clave-muy-larga-99.', ['q' => ['type' => 'string', 'description' => 'Bearer clave-muy-larga-99']]);
    $app = $this->connectApp($server, 'clave-muy-larga-99');
    $saved = (string) json_encode($app->refresh()->tools, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    expect($saved)->toContain('•••')->not->toContain('3f2a9c1e')->not->toContain('clave-muy-larga');
});

it('dos revisiones a la vez son una, y una que se desconectó mientras tanto no vuelve', function () {
    $lock = Cache::lock('igr-apps:check:'.$this->app1->id, 60);
    $lock->get();
    $before = count($this->server->requests);
    expect(($this->check)())->toBeTrue()->and($this->server->requests)->toHaveCount($before);
    $lock->release();
    $this->inWs(fn () => AgentApp::query()->whereKey($this->app1->id)->toBase()->delete());
    expect(($this->check)())->toBeFalse()->and($this->server->requests)->toHaveCount($before)
        ->and($this->inWs(fn () => AgentApp::query()->count()))->toBe(0);
});

it('el comando revisa solo las que tocan, de negocios abiertos, y una lenta no frena a las demás', function () {
    $late = $this->connectApp(FakeMcpServer::install('https://tarde.otra.test/mcp')->tool('x'));
    Queue::fake([CheckAgentApp::class]);
    $this->artisan('igr:agent:apps-check')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->inWs(fn () => AgentApp::query()->whereKey($late->id)->toBase()->update(['next_check_at' => now()->subMinute()]));
    $this->artisan('igr:agent:apps-check')->assertSuccessful();
    Queue::assertPushed(CheckAgentApp::class, 1);
    Queue::assertPushed(CheckAgentApp::class, fn (CheckAgentApp $job): bool => $job->appId === $late->id && $job->workspaceId === $this->ws->id && ! $job->sure);

    $this->ws->forceFill(['status' => 'suspended'])->save();
    $this->artisan('igr:agent:apps-check')->assertSuccessful();
    Queue::assertPushed(CheckAgentApp::class, 1);
    expect($this->inWs(fn () => $late->refresh()->next_check_at->isFuture()))->toBeTrue();
});

it('el trabajo de la cola no lleva el enlace ni la clave, y muchas fallas juntas piden una sola revisión', function () {
    Queue::fake([CheckAgentApp::class]);
    $this->inWs(function () {
        app(AppCheck::class)->soon($this->app1);
        app(AppCheck::class)->soon($this->app1);
    });
    Queue::assertPushed(CheckAgentApp::class, 1);
    $job = new CheckAgentApp($this->ws->id, $this->app1->id);
    expect(serialize($job))->not->toContain('mcp.app.test')->and($job->displayName ?? $job::class)->not->toContain('mcp.');
    $this->inWs(fn () => app(AppState::class)->failed($this->app1, new AppError('timeout')));
    app()->call([$job, 'handle']);
    expect($this->inWs(fn () => $this->app1->refresh()->failures))->toBe(0);
});
