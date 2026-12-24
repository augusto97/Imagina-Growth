<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Testing;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Una app de mentira que habla MCP, para las pruebas: contesta como las de verdad (la época vigente y las anteriores, JSON o SSE, con o
 * sin clave, con entrada por cuenta) y guarda lo que le pidieron.
 *
 *     $zapier = FakeMcpServer::install()->needsKey('zap-123');
 *     $zapier->tool('search_orders', 'Search orders by number.', ['number' => ['type' => 'string']], ['number'], ['readOnlyHint' => true])
 *         ->answers('search_orders', fn (array $in) => ['structuredContent' => ['status' => 'enviado']]);
 *     $zapier->fail(503);        // lo siguiente que le pidan falla; fail('timeout', 3), las tres siguientes
 *     $zapier->calls;            // las herramientas que usaron, con sus datos
 *
 * Lo que pasa en la conexión misma (gotear, colgarse, redirigir) se prueba con un servidor de verdad: `SlowMcpServer`.
 */
final class FakeMcpServer
{
    public const URL = 'https://mcp.app.test/api/v1/connect';

    /** @var list<array{method: string, params: array<string, mixed>, headers: array<string, string>, url: string}> */
    public array $requests = [];

    /** @var list<array{name: string, arguments: array<string, mixed>}> */
    public array $calls = [];

    /** Lo que pasa en otro lado justo mientras contesta su lista; una vez. */
    public ?Closure $meanwhile = null;

    /** @var list<array<string, mixed>> */
    private array $tools = [];

    /** @var array<string, Closure(array<string, mixed>): mixed> */
    private array $answers = [];

    /** @var list<int|string> */
    private array $failures = [];

    private string $era = 'modern';

    private bool $sse = false;

    private int $page = 0;

    /** @var array{header: string, value: string}|null */
    private ?array $key = null;

    private ?string $session = null;

    private int $sessions = 0;

    private string $legacyVersion = '2025-11-25';

    private string $legacyRefusal = 'session';

    private bool $gone = false;

    /** Dónde se entra con la cuenta (`needsLogin`). */
    public FakeLogin $login;

    private function __construct(public readonly string $url) {}

    public static function install(string $url = self::URL): self
    {
        $fake = new self($url);
        Http::fake([parse_url($url, PHP_URL_HOST).'/*' => fn (Request $request) => $fake->handle($request)]);

        return $fake;
    }

    /**
     * @param  array<string, mixed>|null  $properties  los datos que pide; null: no dice nada de sus datos
     * @param  list<string>  $required
     * @param  array<string, mixed>  $annotations
     */
    public function tool(string $name, ?string $description = null, ?array $properties = [], array $required = [], array $annotations = [], ?string $title = null): self
    {
        $schema = $properties === null ? null : array_filter(['type' => 'object', 'properties' => $properties === [] ? (object) [] : $properties, 'required' => $required], fn ($v) => $v !== []);

        return $this->rawTool(array_filter(['name' => $name, 'title' => $title, 'description' => $description, 'inputSchema' => $schema, 'annotations' => $annotations], fn ($v) => $v !== null && $v !== []));
    }

    /** @param  array<string, mixed>  $tool  tal cual la manda la app */
    public function rawTool(array $tool): self
    {
        $this->tools[] = $tool;

        return $this;
    }

    /** @param  array<string, mixed>  $changes */
    public function change(string $name, array $changes): self
    {
        $this->tools = array_map(fn (array $t): array => ($t['name'] ?? null) === $name ? array_filter($changes + $t, fn ($v) => $v !== null) : $t, $this->tools);

        return $this;
    }

    public function remove(string $name): self
    {
        $this->tools = array_values(array_filter($this->tools, fn (array $t): bool => ($t['name'] ?? null) !== $name));

        return $this;
    }

    /** @param  Closure(array<string, mixed>): mixed  $answer  el `result` de `tools/call`; un texto va como `content` */
    public function answers(string $name, Closure $answer): self
    {
        $this->answers[$name] = $answer;

        return $this;
    }

    /** Las de antes del 28 de julio de 2026: con saludo y sesión. `$refusal`: cómo contesta lo que no conoce (session | 404 | 405 | params | 500). */
    public function legacy(string $version = '2025-11-25', string $refusal = 'session'): self
    {
        $this->era = 'legacy';
        $this->legacyVersion = $version;
        $this->legacyRefusal = $refusal;

        return $this;
    }

    public function modern(): self
    {
        $this->era = 'modern';

        return $this;
    }

    public function sse(): self
    {
        $this->sse = true;

        return $this;
    }

    public function pagesOf(int $size): self
    {
        $this->page = $size;

        return $this;
    }

    public function needsKey(string $key, string $header = 'Authorization'): self
    {
        $this->key = ['header' => $header, 'value' => $header === 'Authorization' ? 'Bearer '.$key : $key];

        return $this;
    }

    /**
     * Pide entrar con una cuenta (`$this->login`).
     *
     * @param  array<string, mixed>  $about  cómo se presenta el lugar donde se entra
     */
    public function needsLogin(array $about = []): self
    {
        $this->login = new FakeLogin($this->url, $about);

        return $this;
    }

    /** Lo siguiente que le pidan falla: un código HTTP, `timeout`, `connection`, `html` o `empty`. */
    public function fail(int|string $how, int $times = 1): self
    {
        array_push($this->failures, ...array_fill(0, $times, $how));

        return $this;
    }

    public function works(): self
    {
        $this->failures = [];
        $this->gone = false;

        return $this;
    }

    public function disappear(): self
    {
        $this->gone = true;

        return $this;
    }

    /** La sesión se vence: la próxima petición contesta 404. */
    public function expireSession(): self
    {
        $this->session = null;

        return $this;
    }

    public function sessions(): int
    {
        return $this->sessions;
    }

    /** @return list<string> los métodos que le pidieron, en orden */
    public function methods(): array
    {
        return array_column($this->requests, 'method');
    }

    /** @return PromiseInterface|Closure|array<string, mixed>|null */
    private function handle(Request $request): mixed
    {
        $about = '/.well-known/oauth-protected-resource'.parse_url($this->url, PHP_URL_PATH);
        if (isset($this->login) && parse_url($request->url(), PHP_URL_PATH) === $about) {
            return Http::response(['resource' => $this->login->resource, 'authorization_servers' => [$this->login->about['issuer']], 'scopes_supported' => ['read', 'write']]);
        }
        if ($this->gone || $request->url() !== $this->url) {
            return Http::response('Not Found', 404);
        }
        $body = json_decode($request->body(), true);
        $method = is_array($body) && is_string($body['method'] ?? null) ? $body['method'] : $request->method();
        $this->requests[] = ['method' => $method, 'params' => (array) ($body['params'] ?? []), 'url' => $request->url(),
            'headers' => array_map(fn (array $v): string => implode(', ', $v), array_change_key_case($request->headers()))];
        if (($failure = array_shift($this->failures)) !== null) {
            return self::failure($failure);
        }
        if ($this->key !== null && $request->header($this->key['header']) !== [$this->key['value']]) {
            return Http::response(['error' => 'unauthorized'], 401, ['WWW-Authenticate' => 'Bearer']);
        }
        if (isset($this->login) && ! $this->login->lets($request)) {
            return Http::response(['error' => 'invalid_token'], 401, ['WWW-Authenticate' => 'Bearer error="invalid_token", resource_metadata="https://'.parse_url($this->url, PHP_URL_HOST).$about.'"']);
        }
        if ($request->method() === 'DELETE') {
            return Http::response('', 405);
        }
        $id = $body['id'] ?? null;

        return $this->era === 'modern' ? $this->modernly($request, $id, $method, (array) ($body['params'] ?? [])) : $this->legacily($request, $id, $method, (array) ($body['params'] ?? []));
    }

    /** @param  array<string, mixed>  $params */
    private function modernly(Request $request, mixed $id, string $method, array $params): mixed
    {
        if ($method === 'initialize') {
            return $this->error($id, -32022, 'Unsupported protocol version', ['supported' => ['2026-07-28']], 400);
        }
        $name = $method === 'tools/call' ? (string) ($params['name'] ?? '') : null;
        if ($request->header('MCP-Protocol-Version') !== ['2026-07-28'] || $request->header('Mcp-Method') !== [$method] || ! isset($params['_meta']['io.modelcontextprotocol/protocolVersion'])
            || ($name !== null && self::plain($request->header('Mcp-Name')[0] ?? '') !== $name)) {
            return $this->error($id, -32020, 'Header mismatch', [], 400);
        }
        if ($method === 'server/discover') {
            return $this->result($id, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => (object) []], '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'fake', 'version' => '1.0', 'title' => 'App de prueba']]]);
        }

        return $this->common($id, $method, $params);
    }

    /** @param  array<string, mixed>  $params */
    private function legacily(Request $request, mixed $id, string $method, array $params): mixed
    {
        if ($method === 'initialize') {
            $this->session = 'sesion-'.(++$this->sessions);

            return $this->result($id, ['protocolVersion' => $this->legacyVersion, 'capabilities' => ['tools' => (object) []], 'serverInfo' => ['name' => 'fake-old', 'version' => '0.9']],
                ['Mcp-Session-Id' => $this->session]);
        }
        $given = $request->header('Mcp-Session-Id')[0] ?? null;
        if ($given === null) {
            return match ($this->legacyRefusal) {
                '404' => Http::response('Not Found', 404),
                '405' => Http::response('', 405),
                '500' => Http::response('Internal Server Error', 500),
                'params' => $this->error($id, -32602, 'Invalid request parameters', [], 200),
                default => $this->error(null, -32000, 'Bad Request: Server not initialized', [], 400),
            };
        }
        if ($given !== $this->session) {
            return Http::response(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Session not found']], 404);
        }
        if ($id === null) {
            return Http::response('', 202);
        }

        return $this->common($id, $method, $params);
    }

    /** @param  array<string, mixed>  $params */
    private function common(mixed $id, string $method, array $params): mixed
    {
        if ($method === 'tools/list') {
            if ($this->meanwhile !== null) {
                [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
                $meanwhile();
            }
            $from = isset($params['cursor']) ? (int) base64_decode((string) $params['cursor'], true) : 0;
            $size = $this->page > 0 ? $this->page : count($this->tools);
            $next = $from + $size;

            return $this->result($id, ['tools' => array_slice($this->tools, $from, $size)] + ($next < count($this->tools) ? ['nextCursor' => base64_encode((string) $next)] : []));
        }
        if ($method === 'tools/call') {
            $name = (string) ($params['name'] ?? '');
            $arguments = (array) ($params['arguments'] ?? []);
            $this->calls[] = ['name' => $name, 'arguments' => $arguments];
            if (! in_array($name, array_column($this->tools, 'name'), true)) {
                return $this->error($id, -32602, "Unknown tool: {$name}");
            }
            $answer = isset($this->answers[$name]) ? ($this->answers[$name])($arguments) : 'ok';
            if ($answer instanceof PromiseInterface) {
                return $answer;
            }
            if (is_array($answer) && isset($answer['error']['code'])) {
                return $this->error($id, (int) $answer['error']['code'], (string) $answer['error']['message']);
            }

            return $this->result($id, is_string($answer) ? ['content' => [['type' => 'text', 'text' => $answer]]] : $answer);
        }

        return $this->error($id, -32601, 'Method not found');
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, string>  $headers
     */
    private function result(mixed $id, array $result, array $headers = []): mixed
    {
        return $this->send(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result + ($this->era === 'modern' ? ['resultType' => 'complete'] : [])], 200, $headers);
    }

    /** @param  array<string, mixed>  $data */
    private function error(mixed $id, int $code, string $message, array $data = [], int $status = 200): mixed
    {
        return $this->send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message] + ($data !== [] ? ['data' => $data] : [])], $status);
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, string>  $headers
     */
    private function send(array $message, int $status, array $headers = []): mixed
    {
        $json = (string) json_encode($message, JSON_UNESCAPED_UNICODE);
        if (! $this->sse || $status !== 200) {
            return Http::response($json, $status, ['Content-Type' => 'application/json'] + $headers);
        }
        $progress = '{"jsonrpc":"2.0","method":"notifications/progress","params":{"progress":1}}';

        return Http::response(": hola\r\n\r\nevent: message\r\ndata: {$progress}\r\n\r\nevent: message\r\nid: 7\r\ndata: {$json}\r\n\r\n", 200, ['Content-Type' => 'text/event-stream; charset=utf-8'] + $headers);
    }

    private static function failure(int|string $how): mixed
    {
        return match ($how) {
            'timeout' => Http::failedConnection('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'),
            'connection' => Http::failedConnection('cURL error 7: Failed to connect to mcp.app.test port 443'),
            'html' => Http::response('<!doctype html><title>Mantenimiento</title>', 200, ['Content-Type' => 'text/html']),
            'empty' => Http::response('', 200),
            default => Http::response('no', (int) $how),
        };
    }

    private static function plain(string $header): string
    {
        return str_starts_with($header, '=?base64?') ? (string) base64_decode(substr($header, 9, -2), true) : $header;
    }
}
