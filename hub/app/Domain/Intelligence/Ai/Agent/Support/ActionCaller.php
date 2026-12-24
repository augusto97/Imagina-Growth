<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Gallery\AppCall;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * **La** llamada de una acción propia (0.22.0, docs/diseno/acciones-revisor.md §3.1): `SafeHttp` (DNS revisado en ese
 * momento, solo IP públicas, sin redirecciones), tiempo máximo `igr-ai.actions.timeout_seconds`, respuesta de hasta
 * `igr-ai.actions.max_response_bytes`, `Accept: application/json`, `User-Agent: ImaginaGrowth-Agent`, `X-IGR-Action` y,
 * en las que cambian algo, `Idempotency-Key` con el id de la ejecución (el sistema del negocio no repite un cambio si la
 * misma ejecución llega dos veces).
 *
 * Éxito = 2xx. Lee JSON (o un texto de hasta 2.000 caracteres) y saca `response_fields` con rutas de puntos e índices
 * (`items.0.estado`); sin rutas, el JSON aplanado con hasta 40 hojas. Nunca escribe en los logs la URL con valores, el
 * cuerpo ni la respuesta.
 *
 * Con una de la lista (0.90.0, `Gallery\AppCall`) la llamada es la misma; lo que cambia es cómo van los datos y cómo se lee lo que contesta
 * esa app: qué revisar si falló y qué puede decir el agente. Lo que contestó tal cual no se guarda ni se muestra: puede traer columnas que el
 * negocio no dejó decir.
 */
final class ActionCaller
{
    private const TEXT_MAX = 2000;

    private const LEAVES_MAX = 40;

    private const VALUE_MAX = 300;

    private const PREVIEW_MAX = 600;

    /**
     * @param  array<string, mixed>  $vars  los valores de los campos (con su tipo) y las variables del contacto y la conversación
     * @param  string|null  $idempotencyKey  el id de la ejecución (las que cambian algo)
     */
    public function call(AgentAction $action, array $vars, ?string $idempotencyKey = null, bool $useTestUrl = false, ?AppCall $app = null): ActionOutcome
    {
        $response = $this->send($action, $vars, $idempotencyKey, $useTestUrl, $app);
        if ($response instanceof ActionOutcome) {
            return $response;
        }
        [$response, $ms] = $response;

        return $app !== null ? $app->answer($action, $response->status(), $response->body(), $ms) : $this->read($action, $response, $ms);
    }

    /**
     * Lo que contestó, sin leer, y cuánto tardó; o la falla, si no contestó.
     *
     * @param  array<string, mixed>  $vars
     * @return array{0: Response, 1: int}|ActionOutcome
     */
    public function send(AgentAction $action, array $vars, ?string $idempotencyKey = null, bool $useTestUrl = false, ?AppCall $app = null): array|ActionOutcome
    {
        $spec = $action->requestSpec();
        $template = $useTestUrl && $spec['test_url'] !== null ? $spec['test_url'] : $action->callUrl();
        $vars = $app === null ? $vars : $app->vars($vars, $action);
        $started = microtime(true);
        $ms = fn (): int => (int) round((microtime(true) - $started) * 1000);
        $timeout = max(1, (int) config('igr-ai.actions.timeout_seconds', 8));
        $max = self::maxBytes();
        try {
            $url = ActionTemplate::url($template, $vars);
            // El tope corta la descarga mientras llega, aunque no venga Content-Length (0.67.0, seguridad E4).
            $request = SafeHttp::for($url, maxBytes: $max)
                ->timeout($timeout)
                ->connectTimeout(min($timeout, 5))
                ->withHeaders($this->headers($action, $idempotencyKey));
            $request = $this->authenticate($request, $action);
            if ($spec['method'] === 'GET') {
                $response = $request->get($url);
            } else {
                $body = $spec['body'] !== null ? ActionTemplate::body($spec['body'], $vars) : '{}';
                $response = $request->withBody($app === null ? $body : $app->body($body), 'application/json')->send($spec['method'], $url);
            }
        } catch (UnsafeUrl) {
            return $this->failed('unsafe_url', $ms(), $app);
        } catch (ConnectionException $e) {
            return $this->failed(self::tooLarge($e) ? 'too_large' : (self::timedOut($e) ? 'timeout' : 'connection'), $ms(), $app);
        } catch (Throwable $e) {
            return $this->failed(self::tooLarge($e) ? 'too_large' : (self::timedOut($e) ? 'timeout' : 'connection'), $ms(), $app);
        }

        return strlen($response->body()) > $max ? $this->failed('too_large', $ms(), $app, $response->status()) : [$response, $ms()];
    }

    private function failed(string $error, int $ms, ?AppCall $app, ?int $status = null): ActionOutcome
    {
        return $app === null ? ActionOutcome::failed($error, $ms, $status) : $app->failed($error, $ms, $status);
    }

    private static function maxBytes(): int
    {
        return max(1024, (int) config('igr-ai.actions.max_response_bytes', 256 * 1024));
    }

    /**
     * Los valores que se sacan de un cuerpo ya leído (también para mostrar en la prueba).
     *
     * @return array<string, mixed>
     */
    public static function extract(AgentAction $action, mixed $json): array
    {
        $paths = $action->responseFieldList();
        if ($paths === []) {
            $out = [];
            self::flatten($json, '', $out);

            return $out;
        }
        $values = [];
        foreach ($paths as $field) {
            $value = self::at($json, $field['path']) ?? self::named($json, $field['path']);
            if ($value !== null) {
                $values[$field['label']] = self::clip($value);
            }
        }

        return $values;
    }

    private function read(AgentAction $action, Response $response, int $ms): ActionOutcome
    {
        $status = $response->status();
        $raw = $response->body();
        $preview = mb_substr(trim($raw), 0, self::PREVIEW_MAX);
        if ($status < 200 || $status >= 300) {
            return ActionOutcome::failed($status >= 500 ? 'http_5xx' : 'http_4xx', $ms, $status, $preview);
        }
        $values = self::values($action, $raw);

        return $values === null ? ActionOutcome::failed('not_json', $ms, $status, $preview) : new ActionOutcome(true, $status, $ms, $values, null, $preview);
    }

    /**
     * Los datos de una respuesta: los elegidos o, sin elegir, todos; de un texto corto, el texto. Null si no se entiende.
     *
     * @return array<string, mixed>|null
     */
    public static function values(AgentAction $action, string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }
        $json = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return mb_strlen($trimmed) > self::TEXT_MAX ? null : ['respuesta' => $trimmed];
        }

        return self::extract($action, $json);
    }

    /** @return array<string, string> */
    private function headers(AgentAction $action, ?string $idempotencyKey): array
    {
        $headers = $action->requestSpec()['headers'];
        $headers['Accept'] = 'application/json';
        $headers['User-Agent'] = 'ImaginaGrowth-Agent';
        $headers['X-IGR-Action'] = $action->key;
        if ($action->kind === 'write' && $idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $headers;
    }

    private function authenticate(PendingRequest $request, AgentAction $action): PendingRequest
    {
        $secret = (string) ($action->auth_secret ?? '');
        if ($secret === '') {
            return $request;
        }

        return match ($action->auth_type) {
            'bearer' => $request->withToken($secret),
            'header' => $action->auth_header !== null && $action->auth_header !== '' ? $request->withHeaders([$action->auth_header => $secret]) : $request,
            'basic' => $request->withBasicAuth(...self::basic($secret)),
            default => $request,
        };
    }

    /** @return array{0: string, 1: string} usuario y contraseña de un secreto `usuario:contraseña` */
    private static function basic(string $secret): array
    {
        $parts = explode(':', $secret, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    private static function timedOut(Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'timed out') || str_contains($message, 'curl error 28') || str_contains($message, 'timeout');
    }

    private static function tooLarge(Throwable $e): bool
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur->getMessage() === 'too_large') {
                return true;
            }
        }

        return str_contains($e->getMessage(), 'too_large');
    }

    private static function at(mixed $json, string $path): mixed
    {
        $cur = $json;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cur)) {
                return null;
            }
            if (array_key_exists($segment, $cur)) {
                $cur = $cur[$segment];
            } elseif (ctype_digit($segment) && array_key_exists((int) $segment, $cur)) {
                $cur = $cur[(int) $segment];
            } else {
                return null;
            }
        }

        return $cur;
    }

    /** Cuando el nombre de un dato lleva puntos («No. de pedido»), el camino no se puede partir ahí (0.90.0). */
    private static function named(mixed $json, string $path): mixed
    {
        if (! is_array($json)) {
            return null;
        }
        if (array_key_exists($path, $json)) {
            return $json[$path];
        }
        for ($dot = strpos($path, '.'); $dot !== false; $dot = strpos($path, '.', $dot + 1)) {
            $step = substr($path, 0, $dot);
            if (array_key_exists($step, $json) && ($value = self::named($json[$step], substr($path, $dot + 1))) !== null) {
                return $value;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $out */
    private static function flatten(mixed $value, string $prefix, array &$out): void
    {
        if (count($out) >= self::LEAVES_MAX) {
            return;
        }
        if (! is_array($value)) {
            $out[$prefix !== '' ? $prefix : 'respuesta'] = self::clip($value);

            return;
        }
        if ($value === []) {
            return;
        }
        foreach ($value as $key => $child) {
            self::flatten($child, $prefix === '' ? (string) $key : $prefix.'.'.$key, $out);
            if (count($out) >= self::LEAVES_MAX) {
                return;
            }
        }
    }

    private static function clip(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_substr($value, 0, self::VALUE_MAX);
        }
        if (is_array($value)) {
            return mb_substr((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, self::VALUE_MAX);
        }

        return $value;
    }
}
