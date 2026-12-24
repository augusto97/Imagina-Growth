<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaToolUseBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Messages\Message;
use Anthropic\Messages\TextBlock;
use Anthropic\Messages\ToolUseBlock;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiResult;
use App\Domain\Intelligence\Ai\Data\AiRoute;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Data\AiUsage;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Keys\Support\AiKeyStatus;
use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Intelligence\Ai\Support\AiHealth;
use App\Domain\Intelligence\Ai\Support\AiHttpClient;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Intelligence\Ai\Support\AiProviderError;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Intelligence\Ai\Support\LooseTools;
use App\Domain\Intelligence\Ai\Support\PanelAi;
use Illuminate\Support\Facades\Log;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * `AiGateway` con el SDK oficial de Anthropic para PHP (anthropic-ai/sdk).
 *
 * - Con qué se atiende cada función sale de `AiRouter` (0.70.0): la clave y los modelos de la plataforma, o la clave del
 *   negocio con el modelo y el esfuerzo que eligió. Si la ruta es de OpenAI, Google Gemini u OpenRouter, la llamada la
 *   hace `ChatCompletionsGateway` con el mismo contrato.
 * - El `system` va como bloque con `cacheControl` (caché de prompts): las
 *   herramientas y las instrucciones son estables por función; lo variable va en
 *   los mensajes.
 * - Modelo y esfuerzo de la plataforma por función con `AiModels::resolve` (lo de la
 *   función en el panel, si no el de su grupo, si no `igr-ai.features`). Los modelos
 *   actuales piensan de forma adaptativa; el esfuerzo controla cuánto.
 * - Con `igr-ai.server_fallbacks`, la llamada usa el respaldo del lado del servidor
 *   (`fallbacks: "default"`) si el modelo se niega por política, salvo en los modelos
 *   que no lo tienen (Claude Haiku 5.5, `igr-ai.catalog`).
 * - Salidas estructuradas con `outputConfig.format` (JSON Schema) y herramientas
 *   con `strict`.
 * - Lo que paga la plataforma respeta el tope del plan; lo de la clave del negocio no (va a `ai_usage` con
 *   `source = own`), pero sí pide el módulo de IA en el plan.
 */
final class AnthropicAiGateway implements AiGateway
{
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** @var array<string, Client> un cliente por clave (su huella) y tiempo máximo: la de la plataforma y las de los negocios */
    private array $clients = [];

    public function __construct(
        private readonly AiMeter $meter,
        private readonly AiRouter $router,
        private readonly ChatCompletionsGateway $chat,
    ) {}

    public function available(string $workspaceId, ?string $feature = null): bool
    {
        $route = $this->router->route($workspaceId, $feature ?? AiRouter::PRIMARY);
        if ($route === null) {
            return false;
        }

        return $route->own ? $this->meter->planAllows($workspaceId) && $this->meter->withinOwnBudget($workspaceId) : $this->meter->withinBudget($workspaceId);
    }

    public function generate(AiRequest $request): AiResult
    {
        return $this->withTools($request, [], 1);
    }

    public function withTools(AiRequest $request, array $tools, int $maxSteps = 6): AiResult
    {
        $route = $this->router->route($request->workspaceId, $request->feature);
        if ($route === null) {
            throw new AiUnavailable('disabled', 'La IA no está configurada.');
        }
        PanelAi::enter();
        if (! $route->anthropic()) {
            return $this->chat->run($request, $tools, $maxSteps, $route, fn () => $this->guard($request->workspaceId, $route));
        }
        $model = $route->model;
        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name] = $tool;
        }
        $messages = $request->messages;
        $usage = new AiUsage;
        $calls = [];
        $response = null;
        // El último texto no vacío de una vuelta anterior: si la respuesta final llega sin texto (el modelo escribió
        // antes de llamar una herramienta y terminó después sin más), no se pierde.
        $earlierText = '';
        $limit = max(1, $maxSteps);
        for ($step = 0; $step <= $limit; $step++) {
            // Se acabaron las consultas (0.78.0): una vuelta más sin herramientas, para que conteste con lo que ya encontró
            // en lugar de quedar en un «déjame revisar…».
            $closing = $step === $limit;
            $this->guard($request->workspaceId, $route);
            $response = $this->call($request, $route, $messages, $tools, $closing);
            $u = $response->usage;
            // Lo escrito con TTL de una hora se cobra distinto (0.6.0): la API lo separa en `cache_creation`.
            $write1h = (int) ($u->cacheCreation->ephemeral1hInputTokens ?? 0);
            $cost = AiMeter::cost($model, (int) $u->inputTokens, (int) $u->outputTokens, (int) ($u->cacheReadInputTokens ?? 0), (int) ($u->cacheCreationInputTokens ?? 0), $write1h);
            // 0.71.0: un Claude de la lista de la clave del negocio que no está en `igr-ai.pricing` usa la lista pública.
            if ($cost === 0.0 && $route->own && ($listed = AiPrices::list(AiProviders::ANTHROPIC, $model)) !== null) {
                $cost = AiPrices::cost($listed, (int) $u->inputTokens, (int) $u->outputTokens, (int) ($u->cacheReadInputTokens ?? 0), (int) ($u->cacheCreationInputTokens ?? 0));
            }
            $callUsage = new AiUsage((int) $u->inputTokens, (int) $u->outputTokens, (int) ($u->cacheReadInputTokens ?? 0),
                (int) ($u->cacheCreationInputTokens ?? 0), $cost, 1);
            $usage = $usage->plus($callUsage);
            $this->meter->record($request->workspaceId, $request->feature, $model, $callUsage, $route->own, $route->provider);
            if ($closing || $response->stopReason !== 'tool_use' || $byName === []) {
                break;
            }
            $results = [];
            foreach ($response->content as $block) {
                if (! $block instanceof BetaToolUseBlock && ! $block instanceof ToolUseBlock) {
                    continue;
                }
                $input = (array) $block->input;
                $tool = $byName[$block->name] ?? null;
                try {
                    if ($tool === null) {
                        throw new \InvalidArgumentException("Herramienta desconocida: {$block->name}");
                    }
                    $output = ($tool->handler)($input);
                    $calls[] = ['name' => $block->name, 'input' => $input, 'output' => $output, 'error' => null];
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => (string) json_encode($output, JSON_UNESCAPED_UNICODE)];
                } catch (Throwable $e) {
                    $calls[] = ['name' => $block->name, 'input' => $input, 'output' => null, 'error' => $e->getMessage()];
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => mb_substr($e->getMessage(), 0, 500), 'isError' => true];
                }
            }
            $turnText = self::textOf($response);
            if (trim($turnText) !== '') {
                $earlierText = $turnText;
            }
            if ($step + 1 === $limit) {
                $results[] = ['type' => 'text', 'text' => AiResult::LAST_STEP];
            }
            $messages[] = ['role' => 'assistant', 'content' => $response->content];
            $messages[] = ['role' => 'user', 'content' => $results];
        }
        assert($response !== null);

        $text = self::textOf($response);
        if (trim($text) === '' && $request->outputSchema === null && $response->stopReason !== 'refusal') {
            $text = $earlierText;
        }
        $json = null;
        if ($request->outputSchema !== null && $response->stopReason !== 'refusal') {
            $json = json_decode($text, true);
            if (! is_array($json)) {
                throw new AiUnavailable('invalid', 'La respuesta no es el JSON pedido.');
            }
        }
        $stop = $response->stopReason === 'tool_use' || ($closing && trim(self::textOf($response)) === '' && $response->stopReason === 'end_turn') ? 'max_steps' : $response->stopReason;

        return new AiResult($text, $json, (string) $response->model, $stop, $usage, $calls);
    }

    /** El texto de una respuesta (los bloques de pensamiento no cuentan). */
    private static function textOf(BetaMessage|Message $response): string
    {
        $text = '';
        foreach ($response->content as $block) {
            if ($block instanceof BetaTextBlock || $block instanceof TextBlock) {
                $text .= $block->text;
            }
        }

        return $text;
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<AiTool>  $tools
     * @param  bool  $closing  la última vuelta: las herramientas siguen en el pedido (la caché y las vueltas anteriores las necesitan), pero no puede llamarlas
     */
    private function call(AiRequest $request, AiRoute $route, array $messages, array $tools, bool $closing = false): BetaMessage|Message
    {
        $model = $route->model;
        $effort = $request->effort !== null && AiModels::supportsEffort($model, $request->effort) ? $request->effort : $route->effort;
        $outputConfig = array_filter([
            'effort' => $effort,
            'format' => $request->outputSchema !== null ? ['type' => 'json_schema', 'schema' => $request->outputSchema] : null,
        ]);
        // Lo fijo (herramientas + system) con su punto de caché; con `cache_ttl` 1h dura una hora (0.6.0).
        $systemCache = $route->cacheTtl === '1h' ? ['type' => 'ephemeral', 'ttl' => '1h'] : ['type' => 'ephemeral'];
        $params = [
            'model' => $model,
            'maxTokens' => $request->maxTokens ?? $route->maxTokens,
            'system' => [['type' => 'text', 'text' => $request->system, 'cacheControl' => $systemCache]],
            'messages' => $messages,
        ];
        if ($outputConfig !== []) {
            $params['outputConfig'] = $outputConfig;
        }
        if ($closing) {
            $params['toolChoice'] = ['type' => 'none'];
        }
        $tools = LooseTools::accepted($request, $route, $tools);
        $optional = $tools !== [] || AiModels::serverFallbacks($model);
        // Anthropic ya rechazó lo opcional con esta clave y este modelo: se llama sin eso un rato (AiHealth).
        $key = $route->own ? $route->key : null;
        $relaxed = $optional && AiHealth::relaxed($model, $key);
        try {
            $response = $this->send($route, $params, $model, $tools, $relaxed);
        } catch (APIException $e) {
            $code = AiProviderError::code($e);
            if (AiProviderError::relaxable($code)
                && ($response = LooseTools::retry($request, $route, $messages, $tools, fn (array $own): BetaMessage|Message => $this->send($route, $params, $model, $own, $relaxed))) !== null) {
                $this->succeeded($request->workspaceId, $route);

                return $response;
            }
            if ($optional && ! $relaxed && AiProviderError::relaxable($code)) {
                // Un 400 por las herramientas `strict` (p. ej. «Schema is too complex for compilation») o por el respaldo
                // del servidor (la cuenta sin esa beta): se repite una vez sin eso. Los handlers revisan su entrada igual.
                Log::warning('igr.ai.relaxed_retry', ['feature' => $request->feature, 'model' => $model, 'code' => $code, 'detail' => AiProviderError::detail($e)]);
                try {
                    $response = $this->send($route, $params, $model, $tools, true);
                    AiHealth::relax($model, $code, AiProviderError::detail($e), $key);
                    $this->succeeded($request->workspaceId, $route);

                    return $response;
                } catch (APIException $second) {
                    [$e, $code] = [$second, AiProviderError::code($second)];
                }
            }
            $detail = AiProviderError::detail($e);
            if ($route->own) {
                // La clave del negocio: la falla queda en su clave (Ajustes → IA), no en la salud de la plataforma.
                $detail = AiProviderError::scrub(str_replace($route->key, '***', $detail));
                Log::warning('igr.ai.own_provider_error', ['feature' => $request->feature, 'provider' => $route->provider, 'model' => $model, 'code' => $code, 'detail' => $detail]);
                AiKeyStatus::failure($request->workspaceId, $route->provider, $code, $detail, $model);
            } else {
                Log::warning('igr.ai.provider_error', ['feature' => $request->feature, 'model' => $model, 'error' => class_basename($e), 'code' => $code, 'detail' => $detail]);
                AiHealth::failure($request->feature, $model, $code, $detail);
            }
            $status = $e instanceof APIStatusException ? $e->status : null;

            throw new AiUnavailable('provider', AiProviderError::message($code, $model, $status), $e, $code, $detail);
        }
        $this->succeeded($request->workspaceId, $route);

        return $response;
    }

    private function succeeded(string $workspaceId, AiRoute $route): void
    {
        if ($route->own) {
            AiKeyStatus::success($workspaceId, $route->provider, $route->model);
        } else {
            AiHealth::success();
        }
    }

    /**
     * Una llamada a la API. `relaxed`: sin `strict` en las herramientas, sin el respaldo del servidor y sin la caché
     * automática de la conversación (sigue por el endpoint beta si el modelo lo usa, para que los bloques de vueltas
     * anteriores sean del mismo tipo).
     *
     * @param  array{model: string, maxTokens: int, system: list<array<string, mixed>>, messages: list<array<string, mixed>>, outputConfig?: array<string, mixed>, toolChoice?: array{type: 'none'}}  $params
     * @param  list<AiTool>  $tools
     */
    private function send(AiRoute $route, array $params, string $model, array $tools, bool $relaxed): BetaMessage|Message
    {
        $definitions = $tools !== [] ? array_map(fn (AiTool $t) => $t->definition(! $relaxed), $tools) : null;
        $outputConfig = $params['outputConfig'] ?? null;
        // Caché automática de la conversación (0.6.0): con herramientas, cada vuelta del bucle vuelve a leer lo de las
        // anteriores a una fracción del precio. Va después del punto del system (5 minutos detrás de una hora está permitido).
        $tail = $definitions !== null && ! $relaxed ? ['type' => 'ephemeral'] : null;
        if (AiModels::serverFallbacks($model)) {
            // Los argumentos nulos no se mandan (el SDK los quita): «relajada», sin `fallbacks` ni la beta.
            return $this->client($route->key, $params['maxTokens'])->beta->messages->create(
                model: $params['model'],
                maxTokens: $params['maxTokens'],
                // @phpstan-ignore argument.type (bloques en forma de arreglo, como documenta el SDK)
                system: $params['system'],
                // @phpstan-ignore argument.type
                messages: $params['messages'],
                outputConfig: $outputConfig,
                // @phpstan-ignore argument.type
                tools: $definitions,
                toolChoice: $params['toolChoice'] ?? null,
                cacheControl: $tail,
                fallbacks: $relaxed ? null : 'default',
                betas: $relaxed ? null : [self::FALLBACK_BETA],
            );
        }

        return $this->client($route->key, $params['maxTokens'])->messages->create(
            model: $params['model'],
            maxTokens: $params['maxTokens'],
            // @phpstan-ignore argument.type
            system: $params['system'],
            // @phpstan-ignore argument.type
            messages: $params['messages'],
            outputConfig: $outputConfig,
            // @phpstan-ignore argument.type
            tools: $definitions,
            toolChoice: $params['toolChoice'] ?? null,
            cacheControl: $tail,
        );
    }

    /** Antes de cada vuelta: la plataforma paga hasta el tope del plan; con la clave del negocio basta el módulo de IA. */
    private function guard(string $workspaceId, AiRoute $route): void
    {
        if ($route->own) {
            if (! $this->meter->planAllows($workspaceId)) {
                throw new AiUnavailable('budget', 'El plan no incluye IA.');
            }
            if (! $this->meter->withinOwnBudget($workspaceId)) {
                throw new AiUnavailable('own_budget', (string) __('Se llegó al tope de este mes de tu clave de IA. Súbelo en Ajustes → IA.'));
            }

            return;
        }
        if (! $this->meter->withinBudget($workspaceId)) {
            throw new AiUnavailable('budget', 'Se alcanzó el tope de gasto en IA de este mes.');
        }
    }

    private function client(string $key, int $maxTokens): Client
    {
        $seconds = AiDeadline::forTokens($maxTokens);
        $id = sha1($key).':'.$seconds;
        if (! isset($this->clients[$id])) {
            // El tiempo máximo lo pone el cliente HTTP (0.77.0, `AiHttpClient`): el `timeout` del SDK no corta nada.
            $options = ['timeout' => $seconds, 'maxRetries' => (int) config('igr-ai.max_retries', 2), 'transporter' => new AiHttpClient($seconds)];
            // Las pruebas inyectan un cliente HTTP (PSR-18) que responde como la API.
            if (app()->bound('igr.ai.transporter')) {
                $transporter = app('igr.ai.transporter');
                if ($transporter instanceof ClientInterface) {
                    $options['transporter'] = $transporter;
                }
            }
            $this->clients[$id] = new Client(apiKey: $key, baseUrl: (string) config('igr-ai.base_url'), requestOptions: $options);
        }

        return $this->clients[$id];
    }
}
