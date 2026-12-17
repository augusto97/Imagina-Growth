<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Support\Net\SafeHttp;
use App\Support\Net\UnsafeUrl;
use App\Support\Pii\Pii;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\RateLimiter;

/**
 * La API REST de Imagina Base (0.64.0): `https://base.imagina.cloud/api/v1` con `Authorization: Bearer ib_pat_…`.
 * El token va solo en la cabecera, nunca en la URL ni en el log. Habla por `SafeHttp` (sin redirecciones, DNS fijado).
 *
 * Las colecciones vienen en `{data: [...]}`; un recurso suelto (lista, campo, registro, aviso) viene tal cual, sin sobre
 * (0.65.1, `api-rest.md` §4 de la guía de integraciones de Base): en un registro, `data` son sus valores por `f{id}` y
 * las relaciones van aparte en `relations`. Por eso aquí nunca se desenvuelve `data` de una respuesta suelta.
 *
 * Base deja 300 peticiones por minuto por token y 1.200 por empresa; aquí nos frenamos antes (`igr.imagina_base.
 * per_minute`, 240 por conexión) para que una sincronización grande no deje sin cupo al resto de la empresa.
 */
final class BaseClient
{
    /** Valores por consulta de «está en» (`in`): Base acepta más, pero la URL se hace larga. */
    public const IN_MAX = 100;

    /** Registros por lote de crear o actualizar (Base acepta hasta 500). */
    public const BATCH_MAX = 500;

    public function __construct(private readonly string $apiUrl, private readonly string $token, private readonly ?string $limiterKey = null) {}

    public static function for(BaseConnection $connection): self
    {
        return new self($connection->apiUrl(), $connection->token(), 'ibase:api:'.$connection->id);
    }

    /** @return array<string, mixed> `{user, tenant, role, token{id, scope}}` */
    public function whoami(): array
    {
        return $this->call('GET', '/whoami');
    }

    /** @return list<array<string, mixed>> */
    public function lists(): array
    {
        return self::rows($this->call('GET', '/lists'));
    }

    /** @return list<array<string, mixed>> */
    public function fields(int $listId): array
    {
        return self::rows($this->call('GET', '/lists/'.$listId.'/fields'));
    }

    /** @return array<string, mixed> */
    public function createList(string $name): array
    {
        return $this->call('POST', '/lists', ['name' => $name]);
    }

    /**
     * @param  array<string, mixed>  $body  `{label, type, config?, is_unique?, description?}`
     * @return array<string, mixed>
     */
    public function createField(int $listId, array $body): array
    {
        return $this->call('POST', '/lists/'.$listId.'/fields', $body);
    }

    /** @return array<string, mixed> el campo entero con la opción nueva en `config.options` (Base no devuelve solo la opción) */
    public function addOption(int $listId, int $fieldId, string $value, string $label): array
    {
        return $this->call('POST', '/lists/'.$listId.'/fields/'.$fieldId.'/options', ['value' => $value, 'label' => $label]);
    }

    /**
     * Registros cuyo campo vale alguno de `$values` (texto, correo o teléfono exactos).
     *
     * @param  list<string>  $values
     * @return list<array<string, mixed>>
     */
    public function findBy(int $listId, int $fieldId, array $values): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($values)), self::IN_MAX) as $chunk) {
            $tree = ['type' => 'group', 'logic' => 'and', 'children' => [['type' => 'condition', 'field_id' => $fieldId, 'op' => 'in', 'value' => $chunk]]];
            $reply = $this->call('GET', '/lists/'.$listId.'/records', null, ['filter_tree' => json_encode($tree), 'limit' => 200]);
            array_push($out, ...self::rows($reply));
        }

        return $out;
    }

    /** @return array<string, mixed>|null el registro tal cual: `{id, list_id, data: {f…}, relations: {f…: [ids]}, …}` */
    public function record(int $listId, int $recordId): ?array
    {
        try {
            return $this->call('GET', '/lists/'.$listId.'/records/'.$recordId);
        } catch (BaseApiException $e) {
            if ($e->isNotFound()) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * @param  list<array{data: array<string, mixed>}>  $items
     * @return array{created: list<array<string, mixed>>, failed: list<array<string, mixed>>}
     */
    public function createMany(int $listId, array $items): array
    {
        $reply = $this->call('POST', '/lists/'.$listId.'/records/batch', ['items' => $items]);

        return ['created' => self::listOf($reply['created'] ?? []), 'failed' => self::listOf($reply['failed'] ?? [])];
    }

    /**
     * @param  list<array{id: int, data: array<string, mixed>}>  $items
     * @return array{updated: list<array<string, mixed>>, failed: list<array<string, mixed>>, cell_errors: list<array<string, mixed>>}
     */
    public function updateMany(int $listId, array $items): array
    {
        $reply = $this->call('PATCH', '/lists/'.$listId.'/records/batch', ['items' => $items]);

        return ['updated' => self::listOf($reply['updated'] ?? []), 'failed' => self::listOf($reply['failed'] ?? []), 'cell_errors' => self::listOf($reply['cell_errors'] ?? [])];
    }

    /**
     * @param  array<string, mixed>  $body  `{name, url, events, list_ids}`
     * @return array<string, mixed> con `id` y `secret` (este último, una sola vez)
     */
    public function createWebhook(array $body): array
    {
        return $this->call('POST', '/webhooks', $body);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function updateWebhook(string $id, array $body): array
    {
        return $this->call('PATCH', '/webhooks/'.rawurlencode($id), $body);
    }

    public function deleteWebhook(string $id): void
    {
        try {
            $this->call('DELETE', '/webhooks/'.rawurlencode($id));
        } catch (BaseApiException $e) {
            if (! $e->isNotFound()) {
                throw $e;
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $this->throttle();
        $url = $this->apiUrl.$path;
        try {
            $request = SafeHttp::for($url)->withToken($this->token)->acceptJson()->asJson()
                ->connectTimeout(5)->timeout((int) config('igr.imagina_base.timeout', 25));
            /** @var Response $response */
            $response = match ($method) {
                'GET' => $request->get($url, $query),
                'POST' => $request->post($url, $body ?? []),
                'PATCH' => $request->patch($url, $body ?? []),
                default => $request->delete($url, $body ?? []),
            };
        } catch (ConnectionException) {
            throw new BaseApiException('connection', 'connection');
        } catch (UnsafeUrl) {
            throw new BaseApiException('unsafe_url', __('La dirección de Imagina Base no es válida.'));
        }
        if ($response->status() === 204) {
            return [];
        }
        $json = $response->json();
        if (! $response->successful()) {
            $error = is_array($json) ? $json : [];
            $retry = $response->header('Retry-After');
            $errors = [];
            $data = is_array($error['data'] ?? null) ? $error['data'] : [];
            foreach (is_array($data['errors'] ?? null) ? $data['errors'] : [] as $slug => $why) {
                if (is_string($slug) && is_scalar($why)) {
                    $errors[$slug] = mb_substr(Pii::scrub((string) $why), 0, 250);
                }
            }

            throw new BaseApiException(
                (string) ($error['code'] ?? 'http_'.$response->status()),
                mb_substr(Pii::scrub((string) ($error['message'] ?? '')), 0, 250),
                $response->status(),
                is_numeric($retry) ? max(1, (int) $retry) : null,
                $errors,
            );
        }
        if (! is_array($json)) {
            throw new BaseApiException('unexpected_response', __('Imagina Base respondió algo que no entendimos.'), $response->status());
        }

        return $json;
    }

    private function throttle(): void
    {
        if ($this->limiterKey === null) {
            return;
        }
        $max = max(1, (int) config('igr.imagina_base.per_minute', 240));
        if (RateLimiter::tooManyAttempts($this->limiterKey, $max)) {
            throw new BaseApiException('local_rate_limited', 'local_rate_limited', 429, max(1, RateLimiter::availableIn($this->limiterKey)));
        }
        RateLimiter::hit($this->limiterKey, 60);
    }

    /**
     * @param  array<string, mixed>  $reply
     * @return list<array<string, mixed>>
     */
    private static function rows(array $reply): array
    {
        return self::listOf($reply['data'] ?? $reply);
    }

    /** @return list<array<string, mixed>> */
    private static function listOf(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_array'));
    }
}
