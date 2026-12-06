<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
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
    public function call(AgentAction $action, array $vars, ?string $idempotencyKey = null, bool $useTestUrl = false): ActionOutcome
    {
        $spec = $action->requestSpec();
        $template = $useTestUrl && $spec['test_url'] !== null ? $spec['test_url'] : $spec['url'];
        $url = ActionTemplate::url($template, $vars);
        $started = microtime(true);
        $ms = fn (): int => (int) round((microtime(true) - $started) * 1000);
        $timeout = max(1, (int) config('igr-ai.actions.timeout_seconds', 8));
        $max = max(1024, (int) config('igr-ai.actions.max_response_bytes', 256 * 1024));
        try {
            $request = SafeHttp::for($url)
                ->timeout($timeout)
                ->connectTimeout(min($timeout, 5))
                ->withHeaders($this->headers($action, $idempotencyKey))
                ->withOptions(['on_headers' => function (ResponseInterface $r) use ($max): void {
                    $length = $r->getHeaderLine('Content-Length');
                    if ($length !== '' && (int) $length > $max) {
                        throw new RuntimeException('too_large');
                    }
                }]);
            $request = $this->authenticate($request, $action);
            if ($spec['method'] === 'GET') {
                $response = $request->get($url);
            } else {
                $body = $spec['body'] !== null ? ActionTemplate::body($spec['body'], $vars) : '{}';
                $response = $request->withBody($body, 'application/json')->send($spec['method'], $url);
            }
        } catch (UnsafeUrl) {
            return ActionOutcome::failed('unsafe_url', $ms());
        } catch (ConnectionException $e) {
            return ActionOutcome::failed(self::tooLarge($e) ? 'too_large' : (self::timedOut($e) ? 'timeout' : 'connection'), $ms());
        } catch (Throwable $e) {
            return ActionOutcome::failed(self::tooLarge($e) ? 'too_large' : (self::timedOut($e) ? 'timeout' : 'connection'), $ms());
        }

        return $this->read($action, $response, $ms(), $max);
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
            $value = self::at($json, $field['path']);
            if ($value !== null) {
                $values[$field['label']] = self::clip($value);
            }
        }

        return $values;
    }

    private function read(AgentAction $action, Response $response, int $ms, int $max): ActionOutcome
    {
        $status = $response->status();
        $raw = $response->body();
        if (strlen($raw) > $max) {
            return ActionOutcome::failed('too_large', $ms, $status);
        }
        $preview = mb_substr(trim($raw), 0, self::PREVIEW_MAX);
        if ($status < 200 || $status >= 300) {
            return ActionOutcome::failed($status >= 500 ? 'http_5xx' : 'http_4xx', $ms, $status, $preview);
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return new ActionOutcome(true, $status, $ms, [], null, '');
        }
        $json = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            if (mb_strlen($trimmed) > self::TEXT_MAX) {
                return ActionOutcome::failed('not_json', $ms, $status, $preview);
            }

            return new ActionOutcome(true, $status, $ms, ['respuesta' => $trimmed], null, $preview);
        }

        return new ActionOutcome(true, $status, $ms, self::extract($action, $json), null, $preview);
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
