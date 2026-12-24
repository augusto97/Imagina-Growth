<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai;

use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiResult;
use App\Domain\Intelligence\Ai\Data\AiRoute;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Data\AiUsage;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Keys\Support\AiKeyStatus;
use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Intelligence\Ai\Keys\Support\ChatError;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\LooseTools;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * La IA con la clave del negocio en OpenAI, Google Gemini u OpenRouter (0.70.0): su API compatible con Chat Completions
 * (`POST {base}/chat/completions`), con el mismo contrato que `AnthropicAiGateway` (salida estructurada con
 * `response_format` `json_schema`, herramientas `function` con `strict`, imágenes como `image_url` en base64 y PDF como
 * `file` donde el proveedor lo admite). El `system` va como primer mensaje.
 *
 * - Un 400 por el esquema, las herramientas o el esfuerzo se repite una vez sin `strict`, sin `reasoning_effort` y con
 *   `json_object` (el esquema va dicho en el `system`): no todos los modelos de OpenRouter admiten lo estricto.
 * - El tope de tokens nunca baja de `MIN_MAX_TOKENS`: los modelos que razonan gastan parte en pensar (solo se cobra lo
 *   que se usa).
 * - El costo: OpenRouter lo dice en `usage.cost`; en OpenAI y Gemini se estima con el precio que escribió el negocio o
 *   el de la lista pública (`AiPrices`, 0.71.0), y sin precio queda en 0. Todo va a `ai_usage` con `source = own` y el
 *   proveedor.
 */
final class ChatCompletionsGateway
{
    public const MIN_MAX_TOKENS = 4000;

    public function __construct(private readonly AiMeter $meter) {}

    /**
     * @param  list<AiTool>  $tools
     * @param  Closure(): void  $guard  revisa el plan antes de cada vuelta
     */
    public function run(AiRequest $request, array $tools, int $maxSteps, AiRoute $route, Closure $guard): AiResult
    {
        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name] = $tool;
        }
        $messages = self::messages($request->messages, $route->provider);
        $usage = new AiUsage;
        $calls = [];
        $earlierText = '';
        $message = [];
        $finish = null;
        $served = $route->model;
        // 0.71.0: OpenAI y Gemini no dicen cuánto costó; se estima con el precio del negocio o el de la lista pública.
        $price = $route->provider === AiProviders::OPENROUTER ? null
            : AiPrices::for($route->provider, $route->model, Workspace::query()->find($request->workspaceId)?->settings);
        $limit = max(1, $maxSteps);
        for ($step = 0; $step <= $limit; $step++) {
            // Se acabaron las consultas (0.78.0): una vuelta más sin herramientas, igual que `AnthropicAiGateway`.
            $closing = $step === $limit;
            $guard();
            $response = $this->call($request, $route, $messages, $tools, $closing);
            $served = is_string($response['model'] ?? null) && $response['model'] !== '' ? (string) $response['model'] : $route->model;
            $callUsage = self::usage($response, $price);
            $usage = $usage->plus($callUsage);
            $this->meter->record($request->workspaceId, $request->feature, $route->model, $callUsage, true, $route->provider);
            $choice = (array) ($response['choices'][0] ?? []);
            $message = (array) ($choice['message'] ?? []);
            $finish = is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : null;
            $toolCalls = array_values(array_filter((array) ($message['tool_calls'] ?? []), 'is_array'));
            if ($closing || $toolCalls === [] || $byName === []) {
                $finish = $closing && trim(self::text($message)) === '' && $finish === 'stop' ? 'max_steps' : $finish;
                break;
            }
            $results = [];
            foreach ($toolCalls as $call) {
                $id = (string) ($call['id'] ?? '');
                $name = (string) ($call['function']['name'] ?? '');
                $input = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                $input = is_array($input) ? $input : [];
                $tool = $byName[$name] ?? null;
                try {
                    if ($tool === null) {
                        throw new \InvalidArgumentException("Herramienta desconocida: {$name}");
                    }
                    $output = ($tool->handler)($input);
                    $calls[] = ['name' => $name, 'input' => $input, 'output' => $output, 'error' => null];
                    $results[] = ['role' => 'tool', 'tool_call_id' => $id, 'content' => (string) json_encode($output, JSON_UNESCAPED_UNICODE)];
                } catch (Throwable $e) {
                    $calls[] = ['name' => $name, 'input' => $input, 'output' => null, 'error' => $e->getMessage()];
                    $results[] = ['role' => 'tool', 'tool_call_id' => $id, 'content' => mb_substr('Error: '.$e->getMessage(), 0, 500)];
                }
            }
            $turnText = self::text($message);
            if (trim($turnText) !== '') {
                $earlierText = $turnText;
            }
            $messages[] = ['role' => 'assistant', 'content' => $turnText !== '' ? $turnText : null, 'tool_calls' => $toolCalls];
            array_push($messages, ...$results);
            if ($step + 1 === $limit) {
                $messages[] = ['role' => 'user', 'content' => AiResult::LAST_STEP];
            }
            $finish = 'max_steps';
        }

        $refused = $finish === 'content_filter' || (is_string($message['refusal'] ?? null) && trim((string) $message['refusal']) !== '');
        $text = $refused ? '' : self::text($message);
        if (trim($text) === '' && $request->outputSchema === null && ! $refused) {
            $text = $earlierText;
        }
        $json = null;
        if ($request->outputSchema !== null && ! $refused) {
            $json = json_decode(self::unfence($text), true);
            if (! is_array($json)) {
                throw new AiUnavailable('invalid', 'La respuesta no es el JSON pedido.');
            }
        }
        $stop = match (true) {
            $refused => 'refusal',
            $finish === 'max_steps', $finish === 'tool_calls' => 'max_steps',
            $finish === 'length' => 'max_tokens',
            default => 'end_turn',
        };

        return new AiResult($text, $json, $served, $stop, $usage, $calls);
    }

    /**
     * Una llamada, con el reintento «relajado» si el proveedor no aceptó lo estricto.
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  list<AiTool>  $tools
     * @param  bool  $closing  la última vuelta: no puede llamar herramientas
     * @return array<string, mixed>
     */
    private function call(AiRequest $request, AiRoute $route, array $messages, array $tools, bool $closing = false): array
    {
        $tools = LooseTools::accepted($request, $route, $tools);
        try {
            $response = $this->send($request->workspaceId, $route, self::body($request, $route, $messages, $tools, false, $closing));
        } catch (AiUnavailable $e) {
            if (! in_array($e->errorCode, ['schema', 'bad_request'], true)) {
                throw $e;
            }
            $response = LooseTools::retry($request, $route, $messages, $tools, fn (array $own): array => $this->send($request->workspaceId, $route, self::body($request, $route, $messages, $own, false, $closing)));
            if ($response !== null) {
                AiKeyStatus::success($request->workspaceId, $route->provider, $route->model);

                return $response;
            }
            Log::warning('igr.ai.own_relaxed_retry', ['feature' => $request->feature, 'provider' => $route->provider, 'model' => $route->model, 'code' => $e->errorCode]);
            $response = $this->send($request->workspaceId, $route, self::body($request, $route, $messages, $tools, true, $closing));
        }
        AiKeyStatus::success($request->workspaceId, $route->provider, $route->model);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function send(string $workspaceId, AiRoute $route, array $body): array
    {
        $url = AiProviders::baseUrl($route->provider).'/chat/completions';
        // Lo que quede del plazo del trabajo (0.77.0, `AiDeadline`): 0 en Guzzle sería «sin límite».
        $seconds = AiDeadline::clamp((float) config('igr-ai.timeout', 60));
        if ($seconds < 1) {
            throw new AiUnavailable('provider', 'timeout', null, 'timeout', AiProviders::label($route->provider).' · timeout');
        }
        try {
            $response = Http::withToken($route->key)->acceptJson()->asJson()
                ->timeout((int) ceil($seconds))
                ->post($url, $body);
        } catch (ConnectionException $e) {
            $code = str_contains(mb_strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'network';

            throw new AiUnavailable('provider', $code, $e, $code, AiProviders::label($route->provider).' · '.$code);
        }
        if (! $response->successful()) {
            $body = (string) $response->body();
            $code = ChatError::code($response->status(), $body);
            $detail = ChatError::detail($response->status(), $body, $route->key);
            Log::warning('igr.ai.own_provider_error', ['provider' => $route->provider, 'model' => $route->model, 'code' => $code, 'detail' => $detail]);
            if (! in_array($code, ['schema', 'bad_request'], true)) {
                AiKeyStatus::failure($workspaceId, $route->provider, $code, $detail, $route->model);
            }

            throw new AiUnavailable('provider', $code, null, $code, $detail);
        }
        $json = $response->json();

        return is_array($json) ? $json : throw new AiUnavailable('invalid', 'El proveedor respondió algo que no es JSON.');
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<AiTool>  $tools
     * @return array<string, mixed>
     */
    private static function body(AiRequest $request, AiRoute $route, array $messages, array $tools, bool $relaxed, bool $closing = false): array
    {
        $system = $request->system;
        if ($relaxed && $request->outputSchema !== null) {
            $system .= "\n\nResponde solo con un objeto JSON válido (sin texto alrededor) que cumpla este esquema JSON:\n"
                .json_encode($request->outputSchema, JSON_UNESCAPED_UNICODE);
        }
        $body = [
            'model' => $route->model,
            'messages' => [['role' => 'system', 'content' => $system], ...$messages],
            ($route->provider === AiProviders::GEMINI ? 'max_tokens' : 'max_completion_tokens') => max(self::MIN_MAX_TOKENS, $request->maxTokens ?? $route->maxTokens),
        ];
        $effort = $request->effort !== null && in_array($request->effort, AiProviders::CHAT_EFFORTS, true) ? $request->effort : $route->effort;
        if (! $relaxed && $effort !== null && in_array($effort, AiProviders::CHAT_EFFORTS, true)) {
            $body['reasoning_effort'] = $effort;
        }
        if ($request->outputSchema !== null) {
            $body['response_format'] = $relaxed
                ? ['type' => 'json_object']
                : ['type' => 'json_schema', 'json_schema' => ['name' => 'respuesta', 'schema' => $request->outputSchema, 'strict' => true]];
        }
        if ($tools !== []) {
            $body['tools'] = array_map(fn (AiTool $t) => ['type' => 'function', 'function' => array_filter([
                'name' => $t->name, 'description' => $t->description, 'parameters' => $t->inputSchema, 'strict' => $relaxed || ! $t->strict ? null : true,
            ], fn ($v) => $v !== null)], $tools);
            if ($closing) {
                $body['tool_choice'] = 'none';
            }
        }

        return $body;
    }

    /**
     * Los mensajes del pedido (en la forma de Anthropic: texto o bloques de texto, imagen y PDF) en la forma de Chat
     * Completions.
     *
     * @param  list<array{role: 'user'|'assistant', content: string|list<array<string, mixed>>}>  $messages
     * @return list<array<string, mixed>>
     */
    public static function messages(array $messages, string $provider): array
    {
        $out = [];
        foreach ($messages as $m) {
            $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
            $content = $m['content'];
            if (is_string($content)) {
                $out[] = ['role' => $role, 'content' => $content];

                continue;
            }
            $parts = [];
            foreach ($content as $block) {
                if (! is_array($block)) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');
                $source = (array) ($block['source'] ?? []);
                $data = (string) ($source['data'] ?? '');
                if ($type === 'text') {
                    $parts[] = ['type' => 'text', 'text' => (string) ($block['text'] ?? '')];
                } elseif ($type === 'image' && $data !== '') {
                    $parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:'.(string) ($source['mediaType'] ?? 'image/jpeg').';base64,'.$data]];
                } elseif ($type === 'document' && $data !== '') {
                    if ($provider === AiProviders::GEMINI) {
                        throw new AiUnavailable('provider', 'pdf', null, 'bad_request', 'Google Gemini no lee PDF por su API compatible con OpenAI.');
                    }
                    $parts[] = ['type' => 'file', 'file' => ['filename' => 'documento.pdf', 'file_data' => 'data:application/pdf;base64,'.$data]];
                }
            }
            // El asistente responde con texto; los bloques que no son texto solo van en los mensajes de la persona.
            $out[] = $role === 'assistant'
                ? ['role' => 'assistant', 'content' => implode("\n", array_map(fn (array $p) => (string) ($p['text'] ?? ''), array_filter($parts, fn (array $p) => $p['type'] === 'text')))]
                : ['role' => 'user', 'content' => $parts];
        }

        return $out;
    }

    /** @param array<string, mixed> $message */
    private static function text(array $message): string
    {
        $content = $message['content'] ?? '';
        if (is_string($content)) {
            return $content;
        }
        $text = '';
        foreach ((array) $content as $part) {
            if (is_array($part) && ($part['type'] ?? null) === 'text') {
                $text .= (string) ($part['text'] ?? '');
            }
        }

        return $text;
    }

    /** Algunos modelos envuelven el JSON en ```json … ``` aunque se les pida solo el objeto. */
    private static function unfence(string $text): string
    {
        $trimmed = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $m) === 1) {
            return $m[1];
        }

        return $trimmed;
    }

    /**
     * Los tokens y el costo de una llamada: el que dice OpenRouter (`usage.cost`) o, si no lo dice, el estimado con el
     * precio (`AiPrices`); sin precio, 0.
     *
     * @param  array<string, mixed>  $response
     * @param  array{input: float, output: float, cache_read: float|null}|null  $price
     */
    private static function usage(array $response, ?array $price = null): AiUsage
    {
        $u = (array) ($response['usage'] ?? []);
        $prompt = (int) ($u['prompt_tokens'] ?? 0);
        $cached = (int) ($u['prompt_tokens_details']['cached_tokens'] ?? 0);
        $output = (int) ($u['completion_tokens'] ?? 0);
        $input = max(0, $prompt - $cached);
        $cost = is_numeric($u['cost'] ?? null) ? round((float) $u['cost'], 6) : null;
        if ($cost === null) {
            $cost = $price !== null ? AiPrices::cost($price, $input, $output, $cached) : 0.0;
        }

        return new AiUsage($input, $output, $cached, 0, $cost, 1);
    }
}
