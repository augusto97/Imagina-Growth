<?php

use App\Domain\Billing\Mail\UsageAlertMail;
use App\Domain\Billing\Usage\ComputeUsage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiFailureMessage;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require_once dirname(__DIR__).'/Api/ApiHelpers.php';

/*
 * 0.70.0 (inteligencia.md §6.1, modulos.md M21): quién paga la IA. La plataforma da sus modelos (Plataforma → Ajustes →
 * IA) mientras `ai.billing` lo permita; el negocio puede conectar su propia clave (Anthropic, OpenAI, Google Gemini u
 * OpenRouter) y elegir qué modelo y qué esfuerzo usa cada cosa. Lo que gasta con su clave lo paga el negocio: no cuenta
 * en el cupo del plan ni en lo que cobra la plataforma, pero sí se ve aparte.
 */

const OWN_OPENAI = 'sk-proj-propia-openai-1234';

const OWN_CLAUDE = 'sk-ant-propia-claude-5678';

beforeEach(function () {
    Cache::flush();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-ant-plataforma-0000', 'igr-ai.billing' => AiAccess::MIXED]);
    app()->forgetInstance(AiGateway::class);
});

/** Una clave del negocio guardada como la deja «Conectar». */
function ownAiKey($test, string $provider, string $secret, array $models = []): AiProviderKey
{
    $key = ($test->in)(fn () => AiProviderKey::query()->create(['workspace_id' => $test->ws->id, 'provider' => $provider, 'secret' => $secret,
        'hint' => substr($secret, -4), 'models' => $models, 'status' => 'active', 'checked_at' => now()]));
    AiRouter::forget($test->ws->id);

    return $key;
}

/** Lo que el negocio eligió en Ajustes → IA. */
function ownAiChoices($test, array $choices): void
{
    $ws = $test->ws->fresh();
    $settings = $ws->settings ?? [];
    data_set($settings, 'ai.models', $choices + ['main' => null, 'fast' => null, 'features' => []]);
    $ws->forceFill(['settings' => $settings])->save();
    AiRouter::forget($test->ws->id);
}

/** Una respuesta de Chat Completions. */
function chatReply(?string $content, array $toolCalls = [], string $finish = 'stop', float $cost = 0.0): array
{
    return ['id' => 'chatcmpl-1', 'model' => 'gpt-5.5', 'choices' => [['index' => 0, 'finish_reason' => $finish,
        'message' => array_filter(['role' => 'assistant', 'content' => $content, 'tool_calls' => $toolCalls ?: null], fn ($v) => $v !== null)]],
        'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 10] + ($cost > 0 ? ['cost' => $cost] : [])];
}

/** Cliente HTTP que responde como la API de Anthropic y guarda las peticiones. */
function ownClaudeHttp(): object
{
    return new class implements ClientInterface
    {
        /** @var list<RequestInterface> */
        public array $requests = [];

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->requests[] = $request;

            return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant',
                'model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => 'Hola']], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 20, 'output_tokens' => 10, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]]));
        }
    };
}

it('el enrutador: la plataforma paga sus modelos; lo que eligió el negocio con su clave gana, por grupo o por función', function () {
    $router = app(AiRouter::class);
    $route = $router->route($this->ws->id, 'sales_agent');
    expect($route?->own)->toBeFalse()->and($route?->model)->toBe(AiModels::resolve('sales_agent')['model']);

    // Elegir un modelo sin la clave conectada no cambia nada.
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'high']]);
    expect($router->route($this->ws->id, 'sales_agent')?->own)->toBeFalse();

    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5', 'gpt-5.5-mini']);
    $route = $router->route($this->ws->id, 'sales_agent');
    expect($route?->own)->toBeTrue()->and($route?->provider)->toBe('openai')->and($route?->model)->toBe('gpt-5.5')
        ->and($route?->effort)->toBe('high')->and($route?->key)->toBe(OWN_OPENAI)
        // El grupo rápido sigue con la plataforma.
        ->and($router->route($this->ws->id, 'inbound_classifier')?->own)->toBeFalse();

    // Una función concreta manda sobre su grupo, también para volver a la plataforma.
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null],
        'features' => ['inbound_classifier' => ['provider' => 'openai', 'model' => 'gpt-5.5-mini', 'effort' => 'low'], 'assistant' => ['provider' => 'platform']]]);
    expect($router->route($this->ws->id, 'inbound_classifier')?->model)->toBe('gpt-5.5-mini')
        ->and($router->route($this->ws->id, 'assistant')?->own)->toBeFalse()
        ->and($router->route($this->ws->id, 'copilot')?->provider)->toBe('openai');
});

it('quién paga: solo la plataforma, solo el negocio o la IA apagada', function () {
    $router = app(AiRouter::class);
    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5']);
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null]]);

    // «Solo la plataforma»: las claves del negocio no cuentan.
    config(['igr-ai.billing' => AiAccess::PLATFORM]);
    AiRouter::forget($this->ws->id);
    expect(AiAccess::ownKeysAllowed())->toBeFalse()->and($router->route($this->ws->id)?->own)->toBeFalse();
    $this->actingAs($this->owner)->postJson("{$this->api}/ai/keys", ['provider' => 'gemini', 'key' => 'AIzaPruebaLarga123'])->assertForbidden();

    // «Cada negocio con su clave»: la plataforma no paga nada.
    config(['igr-ai.billing' => AiAccess::OWN]);
    AiRouter::forget($this->ws->id);
    expect(AiAccess::platformPays())->toBeFalse()
        ->and($router->route($this->ws->id, 'sales_agent')?->provider)->toBe('openai')
        // Sin elección para el grupo rápido y sin clave de Anthropic: falta elegir el modelo.
        ->and($router->route($this->ws->id, 'inbound_classifier'))->toBeNull()
        ->and($router->missing($this->ws->id, 'inbound_classifier'))->toBe('own_models');

    // Con una clave de Anthropic, lo que no se eligió usa el modelo de fábrica de esa función con esa clave.
    ownAiKey($this, 'anthropic', OWN_CLAUDE);
    $route = $router->route($this->ws->id, 'inbound_classifier');
    expect($route?->own)->toBeTrue()->and($route?->provider)->toBe('anthropic')->and($route?->model)->toBe(AiModels::factory('inbound_classifier')['model']);

    // Sin ninguna clave: falta la clave.
    ($this->in)(fn () => AiProviderKey::query()->delete());
    AiRouter::forget($this->ws->id);
    expect($router->route($this->ws->id))->toBeNull()->and($router->missing($this->ws->id))->toBe('own_key');

    // La plataforma paga pero le falta su clave (0.81.0): el negocio puede poner la suya, salvo «solo la plataforma».
    config(['igr-ai.billing' => AiAccess::MIXED, 'igr-ai.api_key' => null]);
    expect($router->missing($this->ws->id))->toBe('own_key')
        ->and(AiFailureMessage::for('disabled', null, null, 'sales_agent', false, $this->ws->id)['fix'])->toBe('own_ai')
        ->and(AiFailureMessage::for('disabled', null, null, 'sales_agent', true, $this->ws->id)['fix'])->toBe('platform_ai');
    config(['igr-ai.billing' => AiAccess::PLATFORM]);
    expect($router->missing($this->ws->id))->toBe('disabled');

    // Apagada: nada, aunque el negocio tenga su clave.
    ownAiKey($this, 'anthropic', OWN_CLAUDE);
    config(['igr-ai.enabled' => false]);
    expect($router->route($this->ws->id))->toBeNull()->and($router->missing($this->ws->id))->toBe('disabled');
});

it('dice por qué no hay IA: falta la clave, falta el modelo o el plan; el cupo de la plataforma no frena la clave propia', function () {
    config(['igr-ai.billing' => AiAccess::OWN]);
    $reason = fn () => app(AiAvailability::class)->reason($this->ws->id);
    expect($reason())->toBe('own_key');
    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5']);
    expect($reason())->toBe('own_models');
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null]]);
    expect($reason())->toBeNull();

    // El cupo de la plataforma está gastado: con la clave del negocio no importa.
    config(['igr-ai.monthly_budget_usd' => 1]);
    DB::table('ai_usage')->insert(['workspace_id' => $this->ws->id, 'date' => now()->toDateString(), 'feature' => 'copilot', 'model' => 'm', 'source' => 'platform', 'requests' => 1, 'cost_usd' => 5]);
    expect($reason())->toBeNull();
    // Con la plataforma pagando, sí.
    config(['igr-ai.billing' => AiAccess::MIXED]);
    ownAiChoices($this, []);
    expect($reason())->toBe('budget');

    // Un plan sin IA no la usa ni con la clave del negocio.
    apiEntitlements(['ai']);
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null]]);
    expect($reason())->toBe('plan');
});

it('el uso del mes dice lo que se gastó con la clave del negocio, con su tope, y que la IA sí está (0.84.0)', function () {
    config(['igr-ai.billing' => AiAccess::OWN]);
    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5']);
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null]]);
    DB::table('ai_usage')->insert(['workspace_id' => $this->ws->id, 'date' => now()->toDateString(), 'feature' => 'copilot', 'model' => 'gpt-5.5', 'source' => 'own', 'provider' => 'openai', 'requests' => 4, 'cost_usd' => 3.5]);
    $usage = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/ai/usage")->assertOk();
    $usage()->assertJsonPath('available', true)->assertJsonPath('reason', null)->assertJsonPath('configured', false)
        ->assertJsonPath('spent_usd', 0)->assertJsonPath('own_usd', 3.5)->assertJsonPath('own_budget_usd', null);
    $this->ws->forceFill(['settings' => ['ai' => ['own_budget_usd' => 20]] + ($this->ws->fresh()->settings ?? [])])->save();
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null]]);
    $usage()->assertJsonPath('own_budget_usd', 20);
});

it('conectar una clave lee sus modelos, la guarda cifrada y nunca la devuelve; una clave mala no se guarda', function () {
    Http::fake([
        'api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-5.5'], ['id' => 'gpt-5.5-mini'], ['id' => 'text-embedding-3-small'], ['id' => 'whisper-1']]]),
        'openrouter.ai/api/v1/key' => Http::response(['data' => ['label' => 'x']]),
        'openrouter.ai/api/v1/models' => Http::response(['data' => [['id' => 'anthropic/claude-sonnet'], ['id' => 'meta-llama/llama-4']]]),
        'generativelanguage.googleapis.com/*' => Http::response(['error' => ['code' => 401, 'message' => 'API key not valid', 'status' => 'UNAUTHENTICATED']], 401),
    ]);

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/ai/keys", ['provider' => 'openai', 'key' => OWN_OPENAI])->assertCreated()
        ->assertJsonPath('providers.1.key', 'openai')->assertJsonPath('providers.1.connected', true)->assertJsonPath('providers.1.hint', '1234');
    expect($res->json('providers.1.models'))->toBe(['gpt-5.5', 'gpt-5.5-mini'])
        ->and($res->getContent())->not->toContain(OWN_OPENAI);
    $stored = (string) DB::table('ai_provider_keys')->where('workspace_id', $this->ws->id)->value('secret');
    expect($stored)->not->toContain(OWN_OPENAI)
        ->and(($this->in)(fn () => AiProviderKey::query()->sole()->secret))->toBe(OWN_OPENAI)
        ->and(DB::table('audit_logs')->where('action', 'ai.key_connected')->value('changes'))->not->toContain(OWN_OPENAI);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/models' && $r->hasHeader('Authorization', 'Bearer '.OWN_OPENAI));

    $this->actingAs($this->owner)->postJson("{$this->api}/ai/keys", ['provider' => 'openrouter', 'key' => 'sk-or-v1-propia-9999'])->assertCreated()
        ->assertJsonPath('providers.3.models', ['anthropic/claude-sonnet', 'meta-llama/llama-4']);

    $this->actingAs($this->owner)->postJson("{$this->api}/ai/keys", ['provider' => 'gemini', 'key' => 'AIzaClaveMalaLarga'])->assertStatus(422)->assertJsonValidationErrors('key');
    $this->actingAs($this->owner)->postJson("{$this->api}/ai/keys", ['provider' => 'gemini', 'key' => 'con espacios'])->assertStatus(422);
    $this->actingAs($this->owner)->postJson("{$this->api}/ai/keys", ['provider' => 'otra', 'key' => 'AIzaClaveMalaLarga'])->assertStatus(422);
    expect(($this->in)(fn () => AiProviderKey::query()->pluck('provider')->sort()->values()->all()))->toBe(['openai', 'openrouter']);
});

it('elegir modelos: solo de una clave conectada y con un esfuerzo que el modelo admite; quitar la clave quita sus elecciones', function () {
    $put = fn (array $body) => $this->actingAs($this->owner)->putJson("{$this->api}/ai/models", $body);
    $put(['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'high']])->assertStatus(422)->assertJsonValidationErrors('main');

    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5', 'gpt-5.5-mini']);
    $res = $put(['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'high'], 'features' => ['inbound_classifier' => ['provider' => 'platform']]])
        ->assertOk()->assertJsonPath('choices.main.model', 'gpt-5.5')->assertJsonPath('choices.features.inbound_classifier.provider', 'platform');
    $features = collect($res->json('features'))->keyBy('key');
    expect($features['sales_agent']['effective'])->toMatchArray(['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'high', 'own' => true])
        ->and($features['inbound_classifier']['effective']['provider'])->toBe('platform')
        ->and(DB::table('audit_logs')->where('action', 'ai.models_updated')->exists())->toBeTrue();

    $put(['main' => ['provider' => 'openai', 'model' => 'gpt-4o', 'effort' => null]])->assertStatus(422)->assertJsonValidationErrors('main');
    $put(['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'xhigh']])->assertStatus(422)->assertJsonValidationErrors('main');
    $put(['main' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'effort' => 'high']])->assertStatus(422)->assertJsonValidationErrors('main');
    $put(['features' => ['inventada' => ['provider' => 'platform']]])->assertStatus(422)->assertJsonValidationErrors('features');

    // Sin la plataforma pagando no se puede elegir «la de la plataforma».
    config(['igr-ai.billing' => AiAccess::OWN]);
    $put(['fast' => ['provider' => 'platform']])->assertStatus(422)->assertJsonValidationErrors('fast');

    $this->actingAs($this->owner)->deleteJson("{$this->api}/ai/keys/openai")->assertOk()->assertJsonPath('choices.main', null)->assertJsonPath('providers.1.connected', false);
    expect(DB::table('audit_logs')->where('action', 'ai.key_disconnected')->exists())->toBeTrue();
});

it('solo quien administra el negocio conecta claves y elige modelos; los demás lo ven', function () {
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    $this->actingAs($marketing)->getJson("{$this->api}/ai/settings")->assertOk()->assertJsonPath('can_manage', false)->assertJsonPath('access.billing', 'mixed');
    $this->actingAs($marketing)->postJson("{$this->api}/ai/keys", ['provider' => 'openai', 'key' => OWN_OPENAI])->assertForbidden();
    $this->actingAs($marketing)->putJson("{$this->api}/ai/models", ['main' => null])->assertForbidden();
    $this->actingAs($marketing)->deleteJson("{$this->api}/ai/keys/openai")->assertForbidden();
});

it('la clave de OpenAI atiende con herramientas y JSON, y su gasto no cuenta en el cupo pero se ve aparte', function () {
    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5']);
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'high']]);
    Http::fake(['api.openai.com/v1/chat/completions' => Http::sequence()
        ->push(chatReply(null, [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'noop', 'arguments' => '{}']]], 'tool_calls'))
        ->push(chatReply('{"answer":"Listo"}', [], 'stop', 0.01)),
    ]);
    $tool = new AiTool('noop', 'Nada.', ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false], fn (array $in): array => ['ok' => true]);
    $schema = ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']], 'required' => ['answer'], 'additionalProperties' => false];

    $result = app(AiGateway::class)->withTools(AiRequest::ask($this->ws->id, 'assistant', 'Sistema.', 'Hola', $schema), [$tool], 3);

    expect($result->json)->toBe(['answer' => 'Listo'])->and($result->toolCalls)->toHaveCount(1);
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.OWN_OPENAI) && ($r->data()['model'] ?? null) === 'gpt-5.5'
        && ($r->data()['reasoning_effort'] ?? null) === 'high' && ($r->data()['response_format']['type'] ?? null) === 'json_schema'
        && ($r->data()['tools'][0]['function']['name'] ?? null) === 'noop' && ($r->data()['messages'][0]['role'] ?? null) === 'system');

    $rows = DB::table('ai_usage')->where('workspace_id', $this->ws->id)->get();
    expect($rows->pluck('source')->unique()->values()->all())->toBe(['own'])
        ->and((float) $rows->sum('cost_usd'))->toEqual(0.01)
        ->and(app(AiMeter::class)->spentThisMonth($this->ws->id))->toEqual(0.0);
    $this->actingAs($this->owner)->getJson("{$this->api}/consumption")->assertOk()->assertJsonPath('ai.own_usd', 0.01);
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/settings")->assertOk()->assertJsonPath('own_spent_usd', 0.01)->assertJsonPath('platform.spent_usd', 0);
});

it('con la clave de OpenAI, al agotar las consultas también pide una última respuesta sin herramientas (0.78.0)', function () {
    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5']);
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => 'high']]);
    Http::fake(['api.openai.com/v1/chat/completions' => Http::sequence()
        ->push(chatReply('Déjame revisar…', [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'noop', 'arguments' => '{}']]], 'tool_calls'))
        ->push(chatReply('Está disponible.')),
    ]);
    $tool = new AiTool('noop', 'Nada.', ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false], fn (array $in): array => ['ok' => true]);

    $result = app(AiGateway::class)->withTools(AiRequest::ask($this->ws->id, 'ask_data', 'Sistema.', 'Hola'), [$tool], 1);

    expect($result->text)->toBe('Está disponible.')->and($result->cut())->toBeFalse();
    Http::assertSent(fn (Request $r) => ($r->data()['tool_choice'] ?? null) === 'none' && str_contains((string) (collect($r->data()['messages'])->last()['content'] ?? ''), 'Ya no puedes consultar'));
});

it('si el modelo no acepta el esquema estricto, reintenta pidiendo JSON simple', function () {
    ownAiKey($this, 'gemini', 'AIzaPropiaGemini123', ['gemini-3-flash']);
    ownAiChoices($this, ['main' => ['provider' => 'gemini', 'model' => 'gemini-3-flash', 'effort' => 'low']]);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
        ->push(['error' => ['message' => "Invalid JSON payload: unknown field 'strict' in response_format.json_schema"]], 400)
        ->push(chatReply('```json'."\n".'{"answer":"Sí"}'."\n".'```')),
    ]);
    $schema = ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']], 'required' => ['answer'], 'additionalProperties' => false];

    $result = app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'copilot', 'Sistema.', 'Hola', $schema));

    expect($result->json)->toBe(['answer' => 'Sí']);
    $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
    expect($sent)->toHaveCount(2)
        ->and($sent[0]['response_format']['type'])->toBe('json_schema')->and($sent[0])->toHaveKey('max_tokens')
        ->and($sent[1]['response_format']['type'])->toBe('json_object')->and($sent[1])->not->toHaveKey('reasoning_effort')
        ->and($sent[1]['messages'][0]['content'])->toContain('esquema JSON')
        ->and(($this->in)(fn () => AiProviderKey::query()->sole()->status))->toBe('active');
});

it('una clave rechazada queda con el error en palabras, sin la clave, y vuelve a activa cuando funciona', function () {
    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5']);
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null]]);
    Http::fake(['api.openai.com/v1/chat/completions' => Http::sequence()
        ->push(['error' => ['message' => 'Incorrect API key provided: '.OWN_OPENAI, 'type' => 'invalid_request_error']], 401)
        ->push(chatReply('Hola')),
    ]);

    expect(fn () => app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'copilot', 'Sistema.', 'Hola')))->toThrow(AiUnavailable::class);
    $key = ($this->in)(fn () => AiProviderKey::query()->sole());
    expect($key->status)->toBe('error')->and((string) $key->last_error)->toStartWith('auth')->not->toContain(OWN_OPENAI);
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/ai/settings")->assertOk()->assertJsonPath('providers.1.error.code', 'auth');
    expect((string) $res->json('providers.1.error.message'))->not->toBe('')->and($res->getContent())->not->toContain(OWN_OPENAI);

    AiRouter::forget($this->ws->id);
    expect(app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'copilot', 'Sistema.', 'Hola'))->text)->toBe('Hola')
        ->and(($this->in)(fn () => AiProviderKey::query()->sole()->status))->toBe('active');
});

it('la clave de Anthropic del negocio va por el SDK con esa clave y se mide aparte', function () {
    config(['igr-ai.billing' => AiAccess::OWN]);
    ownAiKey($this, 'anthropic', OWN_CLAUDE);
    $http = ownClaudeHttp();
    app()->instance('igr.ai.transporter', $http);

    $result = app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'weekly_analyst', 'Sistema.', 'Hola'));

    expect($result->text)->toBe('Hola')
        ->and($http->requests[0]->getHeaderLine('authorization'))->toBe('Bearer '.OWN_CLAUDE)
        ->and(json_decode((string) $http->requests[0]->getBody(), true)['model'])->toBe(AiModels::factory('weekly_analyst')['model'])
        ->and(DB::table('ai_usage')->where('workspace_id', $this->ws->id)->value('source'))->toBe('own')
        ->and(app(AiMeter::class)->spentThisMonth($this->ws->id))->toEqual(0.0);
});

it('quien administra la plataforma elige quién paga desde Ajustes → IA', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $this->actingAs($admin)->putJson('/api/platform/settings/ai', ['values' => ['billing' => 'own']])->assertOk();
    expect(AiAccess::billing())->toBe(AiAccess::OWN)->and(AiAccess::platformPays())->toBeFalse();
    $this->actingAs($admin)->putJson('/api/platform/settings/ai', ['values' => ['billing' => 'todos']])->assertStatus(422);
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/settings")->assertOk()
        ->assertJsonPath('access.billing', 'own')->assertJsonPath('access.platform_pays', false)->assertJsonPath('access.own_keys', true);
});

test('el aviso de una falla dice qué arreglar en Ajustes → IA cuando va por la clave del negocio', function () {
    config(['igr-ai.billing' => AiAccess::OWN]);

    $sinClave = AiFailureMessage::for('disabled', null, null, 'sales_agent', false, $this->ws->id);
    expect($sinClave['reason'])->toBe('own_key')
        ->and($sinClave['fix'])->toBe('own_ai')
        ->and($sinClave['message'])->toContain('Ajustes → IA');

    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5']);
    $sinModelo = AiFailureMessage::for('disabled', null, null, 'sales_agent', false, $this->ws->id);
    expect($sinModelo['reason'])->toBe('own_models')->and($sinModelo['fix'])->toBe('own_ai');

    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null]]);
    $clave = AiFailureMessage::for('provider', 'auth', 'Incorrect API key provided: '.OWN_OPENAI, 'sales_agent', false, $this->ws->id);
    expect($clave['fix'])->toBe('own_ai')
        ->and($clave['code'])->toBe('auth')
        ->and($clave['message'])->not->toBe('')
        ->and((string) $clave['detail'])->not->toContain(OWN_OPENAI);

    // Por la IA de la plataforma, el aviso de siempre (sin «own_ai»).
    config(['igr-ai.billing' => AiAccess::MIXED]);
    ownAiChoices($this, ['main' => null]);
    expect(AiFailureMessage::for('provider', 'auth', null, 'sales_agent', false, $this->ws->id)['fix'])->toBeNull();
});

it('la clave del negocio no tiene tope hasta que alguien lo pone; al llegar se detiene, lo dice y avisa al 80 % y al 100 % (0.78.0)', function () {
    config(['igr-ai.billing' => AiAccess::OWN]);
    Mail::fake();
    ownAiKey($this, 'openai', OWN_OPENAI, ['gpt-5.5']);
    ownAiChoices($this, ['main' => ['provider' => 'openai', 'model' => 'gpt-5.5', 'effort' => null]]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6]));
    Http::fake(['api.openai.com/*' => Http::response(chatReply('Hola'))]);
    $spend = function (float $usd, ?string $workspaceId = null): void {
        DB::table('ai_usage')->updateOrInsert(['workspace_id' => $workspaceId ?? $this->ws->id, 'date' => now()->toDateString(), 'feature' => 'sales_agent', 'model' => 'gpt-5.5',
            'source' => 'own', 'provider' => 'openai'], ['requests' => 1, 'cost_usd' => $usd]);
    };
    $ask = fn () => ($this->in)(fn () => app(AiGateway::class)->generate(AiRequest::ask($this->ws->id, 'sales_agent', 'Eres un asistente.', 'Hola')));
    $alerts = function (): array {
        app(ComputeUsage::class)->handle($this->ws->fresh());

        return ($this->in)(fn () => Notice::query()->where('kind', 'ai.budget')->where('user_id', $this->owner->id)->orderBy('id')->pluck('title')->all());
    };

    // Sin tope: por mucho que gaste, sigue.
    $spend(900);
    $this->actingAs($this->owner)->getJson("{$this->api}/ai/settings")->assertOk()->assertJsonPath('own_budget_usd', null)->assertJsonPath('reason', null);
    expect($ask()->text)->toBe('Hola')->and($alerts())->toBe([]);

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->putJson("{$this->api}/ai/budget", ['monthly_usd' => 50])->assertForbidden();
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/budget", ['monthly_usd' => 0])->assertUnprocessable();
    $spend(41);
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/budget", ['monthly_usd' => 50])->assertOk()->assertJsonPath('own_budget_usd', 50)->assertJsonPath('reason', null)
        ->assertJsonPath('choices.main.model', 'gpt-5.5');
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'ai.own_budget_updated')->count())->toBe(1);
    // Lo que gasta otro negocio no cuenta.
    $spend(500, $this->workspaceFor($this->userWith2fa())->id);
    expect($ask()->text)->toBe('Hola')->and($alerts())->toBe(['Tu clave de IA ya pasó el 80 % de tu tope del mes']);
    Mail::assertSent(UsageAlertMail::class, fn (UsageAlertMail $m) => $m->threshold === 80 && str_contains($m->url, '/ia') && str_contains($m->render(), 'deja de contestar'));

    $spend(50);
    Http::fake(fn () => throw new RuntimeException('no debía llamar al proveedor'));
    expect(fn () => $ask())->toThrow(AiUnavailable::class)
        ->and(app(AiGateway::class)->available($this->ws->id))->toBeFalse()
        ->and(app(AiAvailability::class)->reason($this->ws->id))->toBe('own_budget')
        ->and($alerts())->toHaveCount(2)
        ->and($alerts()[1])->toBe('Tu clave de IA llegó al tope de este mes')
        ->and(AiFailureMessage::for('own_budget', null, null, 'sales_agent', false, $this->ws->id))->toMatchArray(['fix' => 'own_ai']);

    // Quitarlo vale al momento.
    $this->actingAs($this->owner)->putJson("{$this->api}/ai/budget", ['monthly_usd' => null])->assertOk()->assertJsonPath('own_budget_usd', null)->assertJsonPath('reason', null);
    expect(app(AiGateway::class)->available($this->ws->id))->toBeTrue();
});
