<?php

use App\Domain\AgentApps\Mcp\AppAccess;
use App\Domain\AgentApps\Mcp\AppClient;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Testing\FakeMcpServer;
use App\Support\Net\HostResolver;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Hablar con otra app por su enlace (0.90.0, docs/diseno/conexiones-abiertas.md §4 y §10): las dos épocas del protocolo, JSON y SSE, con
 * páginas, con sesión que se vence, y qué se dice cuando algo sale mal. La conexión misma (goteo, cuelgue, redirección), en
 * `AppClientNetworkTest`. Prefijo de las ayudas: «agc».
 */

/** @param  array<string, string>  $headers */
function agcClient(?string $protocol = null, array $headers = [], string $url = FakeMcpServer::URL): AppClient
{
    return new AppClient(new AppAccess($url, $headers), $protocol);
}

/** @param  callable(): mixed  $fn */
function agcFails(callable $fn): AppError
{
    try {
        $fn();
    } catch (AppError $e) {
        return $e;
    }
    throw new RuntimeException('Debía fallar');
}

it('lee lo que sabe hacer una app de la época vigente y la usa', function () {
    $app = FakeMcpServer::install()->tool('search_orders', 'Search orders by number.', ['number' => ['type' => 'string']], ['number'], ['readOnlyHint' => true])
        ->answers('search_orders', fn (array $in) => ['content' => [['type' => 'text', 'text' => 'ok']], 'structuredContent' => ['status' => 'enviado', 'number' => $in['number']]]);
    $client = agcClient();

    $list = $client->tools();
    expect($list->tools)->toHaveCount(1)->and($list->complete)->toBeTrue()
        ->and($list->tools[0])->toMatchArray(['name' => 'search_orders', 'description' => 'Search orders by number.', 'annotations' => ['readOnlyHint' => true]])
        ->and($client->protocol())->toBe('2026-07-28')
        ->and($client->serverName())->toBe('App de prueba');

    $result = $client->call('search_orders', ['number' => 'A-15']);
    expect($result['structuredContent'])->toBe(['status' => 'enviado', 'number' => 'A-15'])
        ->and($app->calls)->toBe([['name' => 'search_orders', 'arguments' => ['number' => 'A-15']]]);
    $sent = end($app->requests);
    expect($sent['headers'])->toMatchArray(['mcp-method' => 'tools/call', 'mcp-name' => 'search_orders', 'mcp-protocol-version' => '2026-07-28', 'accept' => 'application/json, text/event-stream', 'content-type' => 'application/json'])
        ->and($sent['headers'])->not->toHaveKey('mcp-session-id')
        ->and($sent['params']['_meta']['io.modelcontextprotocol/clientInfo']['name'])->toBe('imagina-growth');
});

it('habla con las de antes, contesten como contesten lo que no conocen', function (string $version, string $refusal) {
    $app = FakeMcpServer::install()->legacy($version, $refusal)->tool('create_invoice', 'Creates an invoice.')->answers('create_invoice', fn () => 'Factura 15');
    $client = agcClient();

    expect($client->tools()->tools[0]['name'])->toBe('create_invoice')
        ->and($client->protocol())->toBe($version)
        ->and($client->call('create_invoice', ['x' => 1])['content'][0]['text'])->toBe('Factura 15')
        ->and($app->sessions())->toBe(1)
        ->and(end($app->requests)['headers']['mcp-session-id'] ?? null)->toBe('sesion-1')
        ->and(end($app->requests)['headers']['mcp-protocol-version'] ?? null)->toBe($version);
})->with([['2025-11-25', 'session'], ['2025-06-18', '404'], ['2025-03-26', '405'], ['2025-11-25', 'params'], ['2025-06-18', '500'], ['2024-11-05', 'session']]);

it('recuerda cómo habla cada app: la próxima vez no pregunta', function () {
    $app = FakeMcpServer::install()->tool('ping')->answers('ping', fn () => 'pong');
    agcClient('2026-07-28')->call('ping', []);
    expect($app->methods())->toBe(['tools/call']);

    $app->requests = [];
    $app->legacy('2025-06-18');
    agcClient('2025-06-18')->call('ping', []);
    expect(array_values(array_diff($app->methods(), ['DELETE'])))->toBe(['initialize', 'notifications/initialized', 'tools/call']);
});

it('si la app cambió de época, se entiende con ella y no repite lo que pidió', function () {
    $app = FakeMcpServer::install()->legacy()->tool('create_invoice')->answers('create_invoice', fn () => 'Factura 15');
    $client = agcClient('2026-07-28');
    expect($client->call('create_invoice', [])['content'][0]['text'])->toBe('Factura 15')
        ->and($client->protocol())->toBe('2025-11-25')->and($app->calls)->toHaveCount(1);

    $app->modern();
    $app->calls = [];
    $client = agcClient('2025-11-25');
    expect($client->call('create_invoice', [])['content'][0]['text'])->toBe('Factura 15')
        ->and($client->protocol())->toBe('2026-07-28')->and($app->calls)->toHaveCount(1);
});

it('lee lo que contesta por partes, con sus avisos en la mitad', function (string $era) {
    $app = FakeMcpServer::install()->sse()->tool('ping', 'Prueba')->answers('ping', fn () => 'póng');
    $era === 'legacy' ? $app->legacy() : $app->modern();
    $client = agcClient();
    expect($client->tools()->tools[0]['name'])->toBe('ping')->and($client->call('ping', [])['content'][0]['text'])->toBe('póng');
})->with(['modern', 'legacy']);

it('si la sesión se vence, abre otra y lo intenta una sola vez más', function () {
    $app = FakeMcpServer::install()->legacy()->tool('create_invoice')->answers('create_invoice', fn () => 'Factura 15');
    $client = agcClient();
    $client->tools();
    $app->expireSession();
    expect($client->call('create_invoice', [])['content'][0]['text'])->toBe('Factura 15')->and($app->sessions())->toBe(2)->and($app->calls)->toHaveCount(1);
});

it('lee las listas largas completas, página por página', function () {
    $app = FakeMcpServer::install()->pagesOf(50);
    foreach (range(1, 300) as $i) {
        $app->tool("tool_{$i}");
    }
    $list = agcClient()->tools();
    expect($list->tools)->toHaveCount(300)->and($list->complete)->toBeTrue()->and(array_count_values($app->methods())['tools/list'])->toBe(6);

    config(['igr-ai.apps.max_tools' => 120]);
    $list = agcClient()->tools();
    expect($list->tools)->toHaveCount(120)->and($list->complete)->toBeFalse();
});

it('una lista a medias no vale: falla entera', function () {
    $app = FakeMcpServer::install()->pagesOf(1)->tool('uno')->tool('dos');
    $client = agcClient('2026-07-28');
    Http::fake(); // sin efecto: el servidor ya contesta
    $app->answers('x', fn () => 'x');
    $client->tools();
    $app->requests = [];
    $calls = 0;
    app('events')->listen(ResponseReceived::class, function () use (&$calls, $app) {
        if (++$calls === 1) {
            $app->fail(503);
        }
    });
    expect(agcFails(fn () => agcClient('2026-07-28')->tools())->reason)->toBe('http_5xx');
});

it('una página que se repite no la deja dando vueltas', function () {
    $app = FakeMcpServer::install()->tool('uno');
    Http::swap(new Factory);
    Http::fake(['mcp.app.test/*' => fn (Request $r) => Http::response(['jsonrpc' => '2.0', 'id' => $r['id'], 'result' => ['tools' => [['name' => 'uno']], 'nextCursor' => 'igual']])]);
    $list = agcClient('2026-07-28')->tools();
    expect($list->tools)->toHaveCount(1)->and($list->complete)->toBeFalse();
});

it('cada falla tiene su motivo', function (int|string $how, string $reason) {
    FakeMcpServer::install()->tool('ping')->fail($how, 9);
    expect(agcFails(fn () => agcClient()->tools())->reason)->toBe($reason)
        ->and(agcFails(fn () => agcClient('2026-07-28')->call('ping', []))->reason)->toBe($reason);
})->with([[401, 'auth'], [403, 'forbidden'], [402, 'unpaid'], [404, 'gone'], [410, 'gone'], [429, 'busy'], [500, 'http_5xx'], [503, 'http_5xx'], [302, 'moved'], [408, 'timeout'],
    ['timeout', 'timeout'], ['connection', 'connection'], ['html', 'not_app'], ['empty', 'not_app']]);

it('un error dentro de una respuesta buena es una falla con su texto', function () {
    FakeMcpServer::install()->tool('ping')->answers('ping', fn () => ['error' => ['code' => -32602, 'message' => 'Missing field: number']]);
    $e = agcFails(fn () => agcClient()->call('ping', []));
    expect($e->reason)->toBe('rejected')->and($e->code())->toBe(-32602)->and($e->detail)->toBe('Missing field: number')->and($e->getMessage())->not->toContain('number');
});

it('lo que pide la app para seguir no se lo podemos dar, y se dice', function () {
    FakeMcpServer::install()->tool('ping')->answers('ping', fn () => ['resultType' => 'input_required', 'inputRequests' => [['type' => 'elicitation']]]);
    expect(agcFails(fn () => agcClient()->call('ping', []))->reason)->toBe('asks');
});

it('las redes internas no se tocan: ni directas ni por DNS', function (string $url, array $dns) {
    config(['igr.webhooks.allow_private_urls' => false]);
    app()->instance(HostResolver::class, new class($dns) extends HostResolver
    {
        public function __construct(private array $answers) {}

        public function resolve(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    });
    Http::fake();
    expect(agcFails(fn () => agcClient(url: $url)->tools())->reason)->toBe('unsafe_url');
    Http::assertNothingSent();
})->with([
    ['https://localhost/mcp', []], ['https://169.254.169.254/latest', []], ['https://127.0.0.1/mcp', []], ['https://[::1]/mcp', []], ['https://10.0.0.5/mcp', []],
    ['https://mcp.mala.co/mcp', ['mcp.mala.co' => ['169.254.169.254']]], ['https://mcp.mala.co/mcp', ['mcp.mala.co' => ['93.184.216.34', '10.0.0.5']]],
    ['https://no-existe.co/mcp', []], ['http://mcp.mala.co/mcp', ['mcp.mala.co' => ['93.184.216.34']]], ['https://user:clave@mcp.mala.co/mcp', ['mcp.mala.co' => ['93.184.216.34']]],
]);

it('la clave no sale en lo que falla', function () {
    FakeMcpServer::install('https://mcp.app.test/s/clave-en-la-ruta/mcp')->fail('timeout', 3);
    $e = agcFails(fn () => agcClient(headers: ['Authorization' => 'Bearer clave-secreta'], url: 'https://mcp.app.test/s/clave-en-la-ruta/mcp')->tools());
    $all = (string) $e.print_r($e, true).var_export(json_encode((array) $e), true);
    expect($all)->not->toContain('clave-secreta')->not->toContain('clave-en-la-ruta')->and($e->getPrevious())->toBeNull();
    $dump = print_r(new AppAccess('https://mcp.app.test/s/clave-en-la-ruta/mcp', ['Authorization' => 'Bearer clave-secreta']), true);
    expect($dump)->not->toContain('clave-secreta')->not->toContain('clave-en-la-ruta');
});
