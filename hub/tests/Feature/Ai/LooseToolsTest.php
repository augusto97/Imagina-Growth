<?php

use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiHealth;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Intelligence\Ai\Support\LooseTools;
use App\Support\Tenancy\CurrentWorkspace;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
 * Lo que pide la herramienta de otra app no lo escribimos nosotros (0.90.0): va sin el modo estricto y, si el proveedor de IA rechaza el pedido por
 * ella, el agente contesta igual, sin ella, y a nadie más le cambia nada. Prefijo de las ayudas: «alt».
 */

beforeEach(function () {
    Cache::flush();
    $this->ws = $this->workspaceFor($this->userWith2fa());
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-ant-plataforma-0000', 'igr-ai.billing' => AiAccess::MIXED, 'igr-ai.max_retries' => 0]);
    app()->forgetInstance(AiGateway::class);
});

function altTool(string $name, bool $strict = true): AiTool
{
    return new AiTool($name, 'Busca.', ['type' => 'object', 'properties' => ['q' => ['type' => 'string']], 'required' => $strict ? ['q'] : [], 'additionalProperties' => false],
        fn (array $in): array => ['ok' => true], $strict);
}

/** El proveedor de la plataforma: `$answer` recibe el pedido y devuelve [código, cuerpo]. */
function altPlatform(Closure $answer): object
{
    $http = new class($answer) implements ClientInterface
    {
        /** @var list<array<string, mixed>> */
        public array $bodies = [];

        public function __construct(private readonly Closure $answer) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->bodies[] = $body = json_decode((string) $request->getBody(), true);
            [$status, $answer] = ($this->answer)($body);

            return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($answer));
        }
    };
    app()->instance('igr.ai.transporter', $http);
    app()->forgetInstance(AiGateway::class);

    return $http;
}

/** @return array{0: int, 1: array<string, mixed>} */
function altOk(): array
{
    return [200, ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'stop_sequence' => null, 'content' => [['type' => 'text', 'text' => 'Listo.']],
        'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]];
}

/** @return array{0: int, 1: array<string, mixed>} */
function altRejected(): array
{
    return [400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'tools.1.custom.input_schema: JSON schema is invalid.']]];
}

/** @param  list<AiTool>  $tools */
function altAsk($test, array $tools): string
{
    return app(AiGateway::class)->withTools(AiRequest::ask($test->ws->id, 'sales_agent', 'Eres el asesor.', 'Hola'), $tools)->text;
}

it('la de otra app va sin modo estricto y las nuestras, con él', function () {
    $http = altPlatform(fn (): array => altOk());
    altAsk($this, [altTool('get_product'), altTool('action_buscar', false)]);
    expect(array_column($http->bodies[0]['tools'], 'strict', 'name'))->toBe(['get_product' => true, 'action_buscar' => false]);
});

it('si el proveedor no la acepta, contesta sin ella, lo recuerda y no toca nada más', function () {
    $http = altPlatform(fn (array $body): array => in_array('action_buscar', array_column($body['tools'], 'name'), true) ? altRejected() : altOk());
    $tools = [altTool('get_product'), altTool('action_buscar', false)];
    expect(altAsk($this, $tools))->toBe('Listo.')->and($http->bodies)->toHaveCount(2)
        ->and(array_column($http->bodies[1]['tools'], 'strict', 'name'))->toBe(['get_product' => true])->and($http->bodies[1]['fallbacks'])->toBe('default')
        ->and(LooseTools::failing($this->ws->id))->toBeTrue();
    // La siguiente ya no la prueba; a la plataforma no se le quitó el modo estricto.
    expect(altAsk($this, $tools))->toBe('Listo.')->and($http->bodies)->toHaveCount(3)->and(array_column($http->bodies[2]['tools'], 'name'))->toBe(['get_product'])
        ->and($http->bodies[2]['tools'][0]['strict'])->toBeTrue();
    foreach (config('igr-ai.models', []) as $model) {
        expect(is_string($model) && AiHealth::relaxed($model))->toBeFalse();
    }
    // Con otra herramienta, sí se vuelve a intentar.
    expect(altAsk($this, [altTool('get_product'), altTool('action_otra', false)]))->toBe('Listo.')->and(array_column($http->bodies[3]['tools'], 'name'))->toBe(['get_product', 'action_otra']);
});

it('si no era por ella, sigue lo de siempre', function () {
    $http = altPlatform(fn (array $body): array => ($body['tools'][0]['strict'] ?? false) ? altRejected() : altOk());
    expect(altAsk($this, [altTool('get_product'), altTool('action_buscar', false)]))->toBe('Listo.')->and($http->bodies)->toHaveCount(3)
        ->and(array_column($http->bodies[2]['tools'], 'strict', 'name'))->toBe(['get_product' => false, 'action_buscar' => false])
        ->and(LooseTools::failing($this->ws->id))->toBeFalse();
});

it('sin herramientas de otras apps, un rechazo se atiende como antes', function () {
    $http = altPlatform(fn (): array => altRejected());
    expect(fn () => altAsk($this, [altTool('get_product')]))->toThrow(AiUnavailable::class)->and($http->bodies)->toHaveCount(2);
});

it('también con la clave del negocio en otro proveedor', function () {
    app(CurrentWorkspace::class)->run($this->ws, fn () => AiProviderKey::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'gemini', 'secret' => 'AIzaPropiaGemini123', 'hint' => 'i123',
        'models' => ['modelo-propio'], 'status' => 'active', 'checked_at' => now()]));
    $settings = $this->ws->settings ?? [];
    data_set($settings, 'ai.models', ['main' => ['provider' => 'gemini', 'model' => 'modelo-propio', 'effort' => 'low'], 'fast' => null, 'features' => []]);
    $this->ws->forceFill(['settings' => $settings])->save();
    AiRouter::forget($this->ws->id);
    Http::fake(['generativelanguage.googleapis.com/*' => fn (Request $r) => in_array('action_buscar', array_map(fn (array $t): string => $t['function']['name'], $r->data()['tools']), true)
        ? Http::response(['error' => ['message' => 'Invalid JSON payload: parameters schema']], 400)
        : Http::response(['model' => 'modelo-propio', 'choices' => [['message' => ['role' => 'assistant', 'content' => 'Listo.'], 'finish_reason' => 'stop']], 'usage' => []])]);
    expect(altAsk($this, [altTool('get_product'), altTool('action_buscar', false)]))->toBe('Listo.');
    $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->data()['tools'])->values();
    expect($sent)->toHaveCount(2)->and($sent[0][0]['function'])->toHaveKey('strict')->and($sent[0][1]['function'])->not->toHaveKey('strict')->and($sent[1])->toHaveCount(1);
});
