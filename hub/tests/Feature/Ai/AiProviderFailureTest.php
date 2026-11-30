<?php

use App\Domain\Billing\Platform\InstallationDoctor;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiHealth;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
 * Lote 0.5.1: cuando Anthropic rechaza una llamada, el motivo se sabe (clave estable y detalle sin secretos), un 400
 * por las herramientas `strict` o por el respaldo del servidor se repite sin eso, y el chat de prueba del agente dice
 * por qué no respondió en lugar de «Pasaría la conversación a una persona: » con el motivo vacío.
 */

/** Cliente HTTP con un guion de respuestas (cuerpo y código) que guarda lo que se le pidió. */
function providerHttp(array $responses): object
{
    return new class($responses) implements ClientInterface
    {
        /** @var list<array<string, mixed>> */
        public array $bodies = [];

        /** @var list<RequestInterface> */
        public array $requests = [];

        public function __construct(private array $responses) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->requests[] = $request;
            $this->bodies[] = json_decode((string) $request->getBody(), true);
            $next = array_shift($this->responses) ?? providerOk('Listo.');

            return new Response($next['status'] ?? 200, ['Content-Type' => 'application/json'], (string) json_encode($next['body']));
        }
    };
}

function providerOk(string $text): array
{
    return ['body' => ['id' => 'msg_'.uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_sequence' => null,
        'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 10, 'output_tokens' => 10, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]];
}

function providerError(int $status, string $type, string $message, ?string $errorCode = null): array
{
    $error = ['type' => $type, 'message' => $message];
    if ($errorCode !== null) {
        $error['details'] = ['error_code' => $errorCode];
    }

    return ['status' => $status, 'body' => ['type' => 'error', 'error' => $error]];
}

function providerTool(): AiTool
{
    return new AiTool('get_product', 'Precio y stock en vivo', ['type' => 'object', 'properties' => ['product_id' => ['type' => ['string', 'null']]],
        'required' => ['product_id'], 'additionalProperties' => false], fn (array $in) => ['id' => $in['product_id'] ?? null]);
}

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    config(['igr-ai.api_key' => 'sk-ant-clave-secreta-de-prueba', 'igr-ai.enabled' => true, 'igr-ai.max_retries' => 0]);
    app()->forgetInstance(AiGateway::class);
    AiHealth::forget();
});

it('un 400 por las herramientas strict se repite sin strict ni respaldo del servidor y se recuerda unas horas', function () {
    $http = providerHttp([providerError(400, 'invalid_request_error', 'Schema is too complex for compilation.'), providerOk('Hola, ¿en qué te ayudo?')]);
    app()->instance('igr.ai.transporter', $http);

    $r = app(AiGateway::class)->withTools(AiRequest::ask($this->ws->id, 'sales_agent', 'Eres el asesor.', 'Hola'), [providerTool()]);
    expect($r->text)->toBe('Hola, ¿en qué te ayudo?')->and($http->bodies)->toHaveCount(2)
        // La primera con todo; la segunda sin strict, sin fallbacks y sin la beta.
        ->and($http->bodies[0]['tools'][0]['strict'])->toBeTrue()->and($http->bodies[0]['fallbacks'])->toBe('default')
        ->and($http->bodies[1]['tools'][0]['strict'])->toBeFalse()->and($http->bodies[1])->not->toHaveKey('fallbacks')
        ->and($http->requests[1]->getHeaderLine('anthropic-beta'))->not->toContain('server-side-fallback')
        ->and(AiHealth::relaxed('claude-sonnet-5-5'))->toBeTrue();

    // La siguiente llamada ya sale sin lo opcional, sin perder un intento.
    app()->forgetInstance(AiGateway::class);
    $again = providerHttp([providerOk('Sí, hay.')]);
    app()->instance('igr.ai.transporter', $again);
    app(AiGateway::class)->withTools(AiRequest::ask($this->ws->id, 'sales_agent', 'Eres el asesor.', '¿Hay?'), [providerTool()]);
    expect($again->bodies)->toHaveCount(1)->and($again->bodies[0]['tools'][0]['strict'])->toBeFalse();

    // La revisión de la instalación lo cuenta, con el detalle.
    $relaxed = collect(app(InstallationDoctor::class)->run())->firstWhere('key', 'ai.relaxed');
    expect($relaxed)->not->toBeNull()->and($relaxed->items[0])->toContain('Schema is too complex');
});

it('una cuenta sin la beta del respaldo del servidor sigue sin ella', function () {
    $http = providerHttp([providerError(400, 'invalid_request_error', 'Your organization is not enrolled in this beta.', 'organization_not_enrolled_in_beta'), providerOk('{"resumen":"Bien"}')]);
    app()->instance('igr.ai.transporter', $http);
    $schema = ['type' => 'object', 'properties' => ['resumen' => ['type' => 'string']], 'required' => ['resumen'], 'additionalProperties' => false];

    $r = app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'weekly_analyst', 'Eres el analista.', 'Hola', $schema));
    expect($r->json)->toBe(['resumen' => 'Bien'])->and($http->bodies[1])->not->toHaveKey('fallbacks')
        ->and($http->bodies[1]['output_config']['format']['type'])->toBe('json_schema');
});

it('sin saldo, con la clave mala o con el modelo que no existe no repite y dice el motivo sin la clave', function (array $error, string $code) {
    $http = providerHttp([$error]);
    app()->instance('igr.ai.transporter', $http);

    try {
        app(AiGateway::class)->withTools(AiRequest::ask($this->ws->id, 'sales_agent', 'Eres el asesor.', 'Hola'), [providerTool()]);
        $this->fail('Debió fallar');
    } catch (AiUnavailable $e) {
        expect($e->reason)->toBe('provider')->and($e->errorCode)->toBe($code)->and($http->bodies)->toHaveCount(1)
            ->and($e->detail)->toBeString()->not->toContain('sk-ant-clave-secreta-de-prueba')
            ->and($e->getMessage())->not->toBe('');
    }
    $failure = AiHealth::state()['failure'];
    expect($failure['code'])->toBe($code)->and($failure['feature'])->toBe('sales_agent');
    $check = collect(app(InstallationDoctor::class)->run())->firstWhere('key', 'ai.calls');
    expect($check?->status)->toBe('warning')->and($check?->link)->toBe('pestana=ajustes&seccion=ai');

    // Una llamada buena después la deja atrás.
    app()->forgetInstance(AiGateway::class);
    app()->instance('igr.ai.transporter', providerHttp([providerOk('Listo.')]));
    $this->travel(1)->seconds();
    app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'content', 's', 'p'));
    expect(collect(app(InstallationDoctor::class)->run())->firstWhere('key', 'ai.calls'))->toBeNull();
})->with([
    'sin saldo' => [providerError(400, 'invalid_request_error', 'Your credit balance is too low to access the Anthropic API. Key sk-ant-clave-secreta-de-prueba'), 'billing'],
    'clave mala' => [providerError(401, 'authentication_error', 'invalid x-api-key'), 'auth'],
    'modelo' => [providerError(404, 'not_found_error', 'model: claude-sonnet-5-5'), 'model'],
]);

it('el chat de prueba del agente dice por qué no respondió: al administrador con el detalle y al equipo sin él', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->ws->users()->attach($admin->id, ['role' => WorkspaceRole::Admin->value]);
    $manager = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    app(CurrentWorkspace::class)->run($this->ws, fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'assist',
        'max_steps' => 4, 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    app()->instance('igr.ai.transporter', providerHttp([providerError(400, 'invalid_request_error', 'Your credit balance is too low to access the Anthropic API.'),
        providerError(400, 'invalid_request_error', 'Your credit balance is too low to access the Anthropic API.')]));
    $api = "/api/w/{$this->ws->publicId()}/agent/sandbox";
    $ask = ['messages' => [['role' => 'user', 'content' => '¿Qué servicios tienen?']]];

    $res = $this->actingAs($admin)->postJson($api, $ask)->assertOk();
    expect($res->json('status'))->toBe('failed')->and($res->json('error.reason'))->toBe('provider')
        ->and($res->json('error.code'))->toBe('billing')->and($res->json('error.fix'))->toBe('platform_ai')
        ->and($res->json('error.message'))->toContain('saldo')
        ->and($res->json('error.detail'))->toContain('credit balance')
        ->and($res->json('validation.error_code'))->toBe('billing');

    $res = $this->actingAs($manager)->postJson($api, $ask)->assertOk();
    expect($res->json('status'))->toBe('failed')->and($res->json('error.detail'))->toBeNull()->and($res->json('error.fix'))->toBeNull()
        ->and($res->json('error.message'))->toContain('plataforma')->and($res->json('validation'))->not->toHaveKey('error_detail')
        ->and($res->getContent())->not->toContain('credit balance');
});

it('el chat de prueba con la IA apagada lo dice y lleva a los ajustes de la IA', function () {
    config(['igr-ai.api_key' => '']);
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->ws->users()->attach($admin->id, ['role' => WorkspaceRole::Admin->value]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'assist',
        'max_steps' => 4, 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);

    $res = $this->actingAs($admin)->postJson("/api/w/{$this->ws->publicId()}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => 'Hola']]])->assertOk();
    expect($res->json('status'))->toBe('failed')->and($res->json('error.reason'))->toBe('disabled')
        ->and($res->json('error.fix'))->toBe('platform_ai')->and($res->json('error.message'))->toContain('Ajustes');
});
