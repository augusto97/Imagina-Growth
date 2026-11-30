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
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Data\AiUsage;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiHealth;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiModels;
use App\Domain\Intelligence\Ai\Support\AiProviderError;
use Illuminate\Support\Facades\Log;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * `AiGateway` con el SDK oficial de Anthropic para PHP (anthropic-ai/sdk).
 *
 * - El `system` va como bloque con `cacheControl` (caché de prompts): las
 *   herramientas y las instrucciones son estables por función; lo variable va en
 *   los mensajes.
 * - Modelo y esfuerzo por función con `AiModels::resolve` (lo de la función en el
 *   panel, si no el de su grupo, si no `igr-ai.features`). Los modelos actuales
 *   piensan de forma adaptativa; el esfuerzo controla cuánto.
 * - Con `igr-ai.server_fallbacks`, la llamada usa el respaldo del lado del servidor
 *   (`fallbacks: "default"`) si el modelo se niega por política, salvo en los modelos
 *   que no lo tienen (Claude Haiku 5.5, `igr-ai.catalog`).
 * - Salidas estructuradas con `outputConfig.format` (JSON Schema) y herramientas
 *   con `strict`.
 */
final class AnthropicAiGateway implements AiGateway
{
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private ?Client $client = null;

    public function __construct(private readonly AiMeter $meter) {}

    public function available(string $workspaceId): bool
    {
        return (bool) config('igr-ai.enabled') && (string) config('igr-ai.api_key') !== '' && $this->meter->withinBudget($workspaceId);
    }

    public function generate(AiRequest $request): AiResult
    {
        return $this->withTools($request, [], 1);
    }

    public function withTools(AiRequest $request, array $tools, int $maxSteps = 6): AiResult
    {
        $feature = AiModels::resolve($request->feature);
        $model = $feature['model'];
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
        for ($step = 0; $step < max(1, $maxSteps); $step++) {
            $this->guard($request->workspaceId);
            $response = $this->call($request, $model, $feature, $messages, $tools);
            $u = $response->usage;
            // Lo escrito con TTL de una hora se cobra distinto (0.6.0): la API lo separa en `cache_creation`.
            $write1h = (int) ($u->cacheCreation->ephemeral1hInputTokens ?? 0);
            $callUsage = new AiUsage((int) $u->inputTokens, (int) $u->outputTokens, (int) ($u->cacheReadInputTokens ?? 0),
                (int) ($u->cacheCreationInputTokens ?? 0), AiMeter::cost($model, (int) $u->inputTokens, (int) $u->outputTokens,
                    (int) ($u->cacheReadInputTokens ?? 0), (int) ($u->cacheCreationInputTokens ?? 0), $write1h), 1);
            $usage = $usage->plus($callUsage);
            $this->meter->record($request->workspaceId, $request->feature, $model, $callUsage);
            if ($response->stopReason !== 'tool_use' || $byName === []) {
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
        $stop = $response->stopReason === 'tool_use' ? 'max_steps' : $response->stopReason;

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
     * @param  array<string, mixed>  $feature  lo de `AiModels::resolve`
     * @param  list<array<string, mixed>>  $messages
     * @param  list<AiTool>  $tools
     */
    private function call(AiRequest $request, string $model, array $feature, array $messages, array $tools): BetaMessage|Message
    {
        $effort = $request->effort !== null && AiModels::supportsEffort($model, $request->effort) ? $request->effort : ($feature['effort'] ?? null);
        $outputConfig = array_filter([
            'effort' => $effort,
            'format' => $request->outputSchema !== null ? ['type' => 'json_schema', 'schema' => $request->outputSchema] : null,
        ]);
        // Lo fijo (herramientas + system) con su punto de caché; con `cache_ttl` 1h dura una hora (0.6.0).
        $systemCache = ($feature['cache_ttl'] ?? null) === '1h' ? ['type' => 'ephemeral', 'ttl' => '1h'] : ['type' => 'ephemeral'];
        $params = [
            'model' => $model,
            'maxTokens' => $request->maxTokens ?? (int) ($feature['max_tokens'] ?? 4000),
            'system' => [['type' => 'text', 'text' => $request->system, 'cacheControl' => $systemCache]],
            'messages' => $messages,
        ];
        if ($outputConfig !== []) {
            $params['outputConfig'] = $outputConfig;
        }
        $optional = $tools !== [] || AiModels::serverFallbacks($model);
        // Anthropic ya rechazó lo opcional con esta clave y este modelo: se llama sin eso un rato (AiHealth).
        $relaxed = $optional && AiHealth::relaxed($model);
        try {
            $response = $this->send($params, $model, $tools, $relaxed);
        } catch (APIException $e) {
            $code = AiProviderError::code($e);
            if ($optional && ! $relaxed && AiProviderError::relaxable($code)) {
                // Un 400 por las herramientas `strict` (p. ej. «Schema is too complex for compilation») o por el respaldo
                // del servidor (la cuenta sin esa beta): se repite una vez sin eso. Los handlers revisan su entrada igual.
                Log::warning('igr.ai.relaxed_retry', ['feature' => $request->feature, 'model' => $model, 'code' => $code, 'detail' => AiProviderError::detail($e)]);
                try {
                    $response = $this->send($params, $model, $tools, true);
                    AiHealth::relax($model, $code, AiProviderError::detail($e));
                    AiHealth::success();

                    return $response;
                } catch (APIException $second) {
                    [$e, $code] = [$second, AiProviderError::code($second)];
                }
            }
            $detail = AiProviderError::detail($e);
            Log::warning('igr.ai.provider_error', ['feature' => $request->feature, 'model' => $model, 'error' => class_basename($e), 'code' => $code, 'detail' => $detail]);
            AiHealth::failure($request->feature, $model, $code, $detail);
            $status = $e instanceof APIStatusException ? $e->status : null;

            throw new AiUnavailable('provider', AiProviderError::message($code, $model, $status), $e, $code, $detail);
        }
        AiHealth::success();

        return $response;
    }

    /**
     * Una llamada a la API. `relaxed`: sin `strict` en las herramientas, sin el respaldo del servidor y sin la caché
     * automática de la conversación (sigue por el endpoint beta si el modelo lo usa, para que los bloques de vueltas
     * anteriores sean del mismo tipo).
     *
     * @param  array{model: string, maxTokens: int, system: list<array<string, mixed>>, messages: list<array<string, mixed>>, outputConfig?: array<string, mixed>}  $params
     * @param  list<AiTool>  $tools
     */
    private function send(array $params, string $model, array $tools, bool $relaxed): BetaMessage|Message
    {
        $definitions = $tools !== [] ? array_map(fn (AiTool $t) => $t->definition(! $relaxed), $tools) : null;
        $outputConfig = $params['outputConfig'] ?? null;
        // Caché automática de la conversación (0.6.0): con herramientas, cada vuelta del bucle vuelve a leer lo de las
        // anteriores a una fracción del precio. Va después del punto del system (5 minutos detrás de una hora está permitido).
        $tail = $definitions !== null && ! $relaxed ? ['type' => 'ephemeral'] : null;
        if (AiModels::serverFallbacks($model)) {
            // Los argumentos nulos no se mandan (el SDK los quita): «relajada», sin `fallbacks` ni la beta.
            return $this->client()->beta->messages->create(
                model: $params['model'],
                maxTokens: $params['maxTokens'],
                // @phpstan-ignore argument.type (bloques en forma de arreglo, como documenta el SDK)
                system: $params['system'],
                // @phpstan-ignore argument.type
                messages: $params['messages'],
                outputConfig: $outputConfig,
                // @phpstan-ignore argument.type
                tools: $definitions,
                cacheControl: $tail,
                fallbacks: $relaxed ? null : 'default',
                betas: $relaxed ? null : [self::FALLBACK_BETA],
            );
        }

        return $this->client()->messages->create(
            model: $params['model'],
            maxTokens: $params['maxTokens'],
            // @phpstan-ignore argument.type
            system: $params['system'],
            // @phpstan-ignore argument.type
            messages: $params['messages'],
            outputConfig: $outputConfig,
            // @phpstan-ignore argument.type
            tools: $definitions,
            cacheControl: $tail,
        );
    }

    private function guard(string $workspaceId): void
    {
        if (! (bool) config('igr-ai.enabled') || (string) config('igr-ai.api_key') === '') {
            throw new AiUnavailable('disabled', 'La IA no está configurada.');
        }
        if (! $this->meter->withinBudget($workspaceId)) {
            throw new AiUnavailable('budget', 'Se alcanzó el tope de gasto en IA de este mes.');
        }
    }

    private function client(): Client
    {
        if ($this->client === null) {
            $options = ['timeout' => (float) config('igr-ai.timeout', 60), 'maxRetries' => (int) config('igr-ai.max_retries', 2)];
            // Las pruebas inyectan un cliente HTTP (PSR-18) que responde como la API.
            if (app()->bound('igr.ai.transporter')) {
                $transporter = app('igr.ai.transporter');
                if ($transporter instanceof ClientInterface) {
                    $options['transporter'] = $transporter;
                }
            }
            $this->client = new Client(apiKey: (string) config('igr-ai.api_key'), baseUrl: (string) config('igr-ai.base_url'), requestOptions: $options);
        }

        return $this->client;
    }
}
