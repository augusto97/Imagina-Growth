<?php

declare(strict_types=1);

namespace Tests\Feature\ImaginaBase\Support;

use App\Domain\ImaginaBase\Support\BaseSignature;
use App\Domain\ImaginaBase\Support\GrowthFields;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Un Imagina Base en memoria para las pruebas (0.64.0): listas, campos con sus opciones, registros, lotes de crear y
 * cambiar, búsqueda por un campo y el aviso. Responde como la API real (0.65.1, guía `imagina-base-integraciones` de
 * Base y su código):
 *
 * - las colecciones en `{data: [...]}`; un recurso suelto (lista, campo, registro, aviso) **sin sobre**;
 * - un registro con `data` por `f{id}` y las relaciones aparte en `relations` (al escribir van en `data` como IDs y
 *   reemplazan el conjunto);
 * - `POST …/options` devuelve el campo entero;
 * - un campo `is_unique` rechaza un valor repetido (400 `validation_failed`, `errors.<slug>` «… no admite valores
 *   repetidos»), el lote de altas se rechaza entero si pasa del límite del plan (403 `plan_limit_reached`) y crear
 *   listas o campos pide `manage_lists`/`manage_fields` (403 `forbidden`);
 * - los errores en `{code, message, data: {status, errors?}}`;
 * - los avisos con ID numérico y su secreto una sola vez.
 */
final class FakeBase
{
    public const URL = 'https://base.imagina.cloud';

    public const TOKEN = 'ib_pat_prueba0123456789abcdefABCDEF';

    /** @var array<int, array<string, mixed>> */
    public array $lists = [];

    /** @var array<int, array<int, array<string, mixed>>> lista → campos */
    public array $fields = [];

    /** @var array<int, array<int, array<string, mixed>>> lista → registros */
    public array $records = [];

    /** @var array<int, array<string, mixed>> */
    public array $webhooks = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    public array $calls = [];

    public string $scope = 'full';

    public int $tenantId = 77;

    /** Si se llena, toda llamada responde con este estado y código (401 `api_token_invalid`, 429…). */
    public ?array $failWith = null;

    /** @var callable|null fn (array): ?string — el motivo para no crear un registro */
    public $rejectCreate = null;

    /** @var callable|null fn (self, int): void — corre una vez antes del próximo lote de altas (otra vuelta que se adelantó) */
    public $beforeCreate = null;

    /** El límite de registros del plan (null = sin límite). */
    public ?int $recordLimit = null;

    /** @var list<string> lo que puede el rol de quien creó la llave */
    public array $capabilities = ['manage_lists', 'manage_fields'];

    /** La próxima alta en lote se crea en Base, pero la respuesta no llega (se corta la conexión). */
    public bool $cutNextCreate = false;

    private int $seq = 1000;

    public static function install(): self
    {
        $fake = new self;
        Http::fake([self::URL.'/*' => fn (Request $request) => $fake->handle($request)]);

        return $fake;
    }

    /** Una lista con sus campos `[{label, type, slug?, config?}]`. */
    public function addList(string $name, array $fields = []): int
    {
        $id = ++$this->seq;
        $this->lists[$id] = ['id' => $id, 'slug' => GrowthFields::slug($name) ?: 'lista_'.$id, 'name' => $name, 'icon' => null];
        $this->fields[$id] = [];
        $this->records[$id] = [];
        foreach ($fields as $field) {
            $this->makeField($id, $field);
        }

        return $id;
    }

    public function fieldId(int $listId, string $slug): int
    {
        foreach ($this->fields[$listId] ?? [] as $field) {
            if ($field['slug'] === $slug) {
                return (int) $field['id'];
            }
        }
        throw new \RuntimeException("No hay campo {$slug}");
    }

    /** @param  array<string, mixed>  $data  celdas por slug (las relaciones, como IDs) */
    public function addRecord(int $listId, array $data): int
    {
        $id = ++$this->seq;
        $this->records[$listId][$id] = ['id' => $id, 'list_id' => $listId, 'data' => [], 'relations' => (object) [], 'parent_id' => null];
        $this->write($listId, $id, $this->byKey($listId, $data));

        return $id;
    }

    /** @return array<string, mixed> las celdas por slug (con las relaciones) */
    public function cells(int $listId, int $recordId): array
    {
        $record = $this->records[$listId][$recordId] ?? [];
        $all = (array) ($record['data'] ?? []) + (array) ($record['relations'] ?? []);
        $out = [];
        foreach ($this->fields[$listId] as $field) {
            $key = 'f'.$field['id'];
            if (array_key_exists($key, $all)) {
                $out[$field['slug']] = $all[$key];
            }
        }

        return $out;
    }

    /** @return list<array{method: string, path: string, body: array<string, mixed>}> */
    public function callsTo(string $method, string $pathPattern): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === $method && preg_match($pathPattern, $c['path']) === 1));
    }

    /**
     * El cuerpo firmado de un aviso de Base como lo manda Base: el registro como está al entregarlo (con `relations`),
     * `values` por slug, `fields` y, en un cambio, `changes`. `$data` cambia el registro antes de armar el aviso.
     *
     * @param  array<string, mixed>  $data  celdas por slug (las relaciones, como IDs)
     * @param  list<array{slug: string, before: mixed, after: mixed}>|null  $changes
     * @return array{0: string, 1: string} el cuerpo y la firma
     */
    public function delivery(string $secret, string $event, int $listId, int $recordId, array $data = [], ?array $changes = null, ?string $id = null): array
    {
        $body = [
            'id' => $id ?? 'evt_'.(++$this->seq),
            'event' => $event,
            'created_at' => now()->toIso8601String(),
            'tenant' => ['id' => $this->tenantId, 'slug' => 'empresa'],
            'list' => ['id' => $listId, 'slug' => $this->lists[$listId]['slug'] ?? 'x', 'name' => $this->lists[$listId]['name'] ?? 'x'],
        ];
        if ($event === 'record.deleted') {
            $body['record'] = ['id' => $recordId, 'list_id' => $listId, 'deleted' => true];
        } else {
            // Un registro que el Base de mentira no tiene (otra empresa, otra lista) se arma solo para el aviso.
            $known = isset($this->records[$listId][$recordId]);
            $this->records[$listId][$recordId] ??= ['id' => $recordId, 'list_id' => $listId, 'data' => [], 'relations' => (object) [], 'parent_id' => null];
            if ($data !== []) {
                $this->write($listId, $recordId, $this->byKey($listId, $data));
            }
            $body['record'] = $this->records[$listId][$recordId];
            if (! $known) {
                unset($this->records[$listId][$recordId]);
            }
            $body['values'] = [];
            $body['fields'] = [];
            foreach ($this->fields[$listId] ?? [] as $field) {
                $key = 'f'.$field['id'];
                $body['fields'][$key] = ['id' => $field['id'], 'slug' => $field['slug'], 'label' => $field['label'], 'type' => $field['type']];
                if (array_key_exists($key, $body['record']['data'])) {
                    $body['values'][$field['slug']] = $body['record']['data'][$key];
                }
            }
        }
        if ($changes !== null) {
            $body['changes'] = array_map(fn ($c) => ['field' => 'f'.$this->fieldId($listId, $c['slug']), 'slug' => $c['slug'], 'label' => $c['slug'], 'before' => $c['before'], 'after' => $c['after']], $changes);
        }
        $raw = (string) json_encode($body);

        return [$raw, BaseSignature::sign($raw, $secret)];
    }

    /** La prueba de Ajustes → API → Webhooks («Enviar una prueba»). */
    public function ping(string $secret, int $webhookId): array
    {
        $raw = (string) json_encode([
            'id' => 'evt_'.(++$this->seq), 'event' => 'ping', 'created_at' => now()->toIso8601String(),
            'webhook' => ['id' => $webhookId, 'name' => 'Growth', 'events' => ['record.created']], 'message' => 'Prueba de Imagina Base',
        ]);

        return [$raw, BaseSignature::sign($raw, $secret)];
    }

    public function handle(Request $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $path = (string) preg_replace('#^/api/v1#', '', $path);
        $method = $request->method();
        $body = is_array($request->data()) ? $request->data() : [];
        $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body];
        if ($this->failWith !== null) {
            return self::error($this->failWith['status'], $this->failWith['code'], $this->failWith['message'] ?? 'x', $this->failWith['errors'] ?? [], $this->failWith['headers'] ?? []);
        }
        if ($request->header('Authorization')[0] !== 'Bearer '.self::TOKEN) {
            return self::error(401, 'api_token_invalid', 'Token de API inválido, vencido o revocado.');
        }
        if ($method !== 'GET' && $this->scope === 'read') {
            return self::error(403, 'api_read_only', 'Este token es de solo lectura.');
        }
        if ($method === 'POST' && $path === '/lists' && ! in_array('manage_lists', $this->capabilities, true)) {
            return self::error(403, 'forbidden', 'Tu rol no tiene ninguna de: manage_lists');
        }
        if ($method === 'POST' && preg_match('#^/lists/\d+/fields(/\d+/options)?$#', $path) === 1 && ! in_array('manage_fields', $this->capabilities, true)) {
            return self::error(403, 'forbidden', 'Tu rol no tiene ninguna de: manage_fields');
        }

        return match (true) {
            $method === 'GET' && $path === '/whoami' => Http::response([
                'user' => ['id' => 5, 'name' => 'Laura Gómez', 'email' => 'laura@empresa.co'],
                'tenant' => ['id' => $this->tenantId, 'slug' => 'empresa', 'name' => 'Empresa Demo'],
                'role' => 'owner', 'token' => ['id' => 9, 'scope' => $this->scope],
            ]),
            $method === 'GET' && $path === '/lists' => Http::response(['data' => array_values($this->lists)]),
            $method === 'POST' && $path === '/lists' => Http::response($this->lists[$this->addList((string) ($body['name'] ?? 'Lista'))], 201),
            $method === 'GET' && preg_match('#^/lists/(\d+)/fields$#', $path, $m) === 1 => isset($this->fields[(int) $m[1]])
                ? Http::response(['data' => array_values($this->fields[(int) $m[1]])]) : self::error(404, 'not_found', 'La lista no existe'),
            $method === 'POST' && preg_match('#^/lists/(\d+)/fields$#', $path, $m) === 1 => Http::response($this->makeField((int) $m[1], $body), 201),
            $method === 'POST' && preg_match('#^/lists/(\d+)/fields/(\d+)/options$#', $path, $m) === 1 => Http::response($this->addOption((int) $m[1], (int) $m[2], $body), 201),
            $method === 'GET' && preg_match('#^/lists/(\d+)/records$#', $path, $m) === 1 => Http::response(['data' => $this->find((int) $m[1], $request), 'meta' => ['next_cursor' => null]]),
            $method === 'GET' && preg_match('#^/lists/(\d+)/records/(\d+)$#', $path, $m) === 1 => isset($this->records[(int) $m[1]][(int) $m[2]])
                ? Http::response($this->records[(int) $m[1]][(int) $m[2]]) : self::error(404, 'record_not_found', 'El registro no existe'),
            $method === 'POST' && preg_match('#^/lists/(\d+)/records/batch$#', $path, $m) === 1 => $this->createMany((int) $m[1], (array) ($body['items'] ?? []), $request),
            $method === 'PATCH' && preg_match('#^/lists/(\d+)/records/batch$#', $path, $m) === 1 => Http::response($this->updateMany((int) $m[1], (array) ($body['items'] ?? []))),
            $method === 'POST' && $path === '/webhooks' => Http::response($this->createWebhook($body), 201),
            $method === 'PATCH' && preg_match('#^/webhooks/(\d+)$#', $path, $m) === 1 => isset($this->webhooks[(int) $m[1]])
                ? Http::response(array_diff_key($this->webhooks[(int) $m[1]] = array_merge($this->webhooks[(int) $m[1]], $body), ['secret' => 1])) : self::error(404, 'not_found', 'El webhook no existe'),
            $method === 'DELETE' && preg_match('#^/webhooks/(\d+)$#', $path, $m) === 1 => $this->deleteWebhook((int) $m[1]),
            default => self::error(404, 'not_found', 'No existe'),
        };
    }

    /** @param  array<string, mixed>  $body */
    private function makeField(int $listId, array $body): array
    {
        $id = ++$this->seq;
        $slug = (string) ($body['slug'] ?? '') ?: (GrowthFields::slug((string) ($body['label'] ?? 'campo')) ?: 'campo_'.$id);
        $field = [
            'id' => $id, 'list_id' => $listId, 'slug' => $slug, 'label' => (string) ($body['label'] ?? $slug), 'type' => (string) ($body['type'] ?? 'text'),
            'config' => (array) ($body['config'] ?? []), 'is_required' => false, 'is_unique' => (bool) ($body['is_unique'] ?? false),
            'is_indexed' => (bool) ($body['is_indexed'] ?? false), 'is_primary' => false, 'position' => count($this->fields[$listId] ?? []),
        ];
        $this->fields[$listId][$id] = $field;

        return $field;
    }

    /** @param  array<string, mixed>  $body */
    private function addOption(int $listId, int $fieldId, array $body): array
    {
        $options = (array) ($this->fields[$listId][$fieldId]['config']['options'] ?? []);
        $options[] = ['value' => (string) $body['value'], 'label' => (string) $body['label']];
        $this->fields[$listId][$fieldId]['config']['options'] = $options;

        return $this->fields[$listId][$fieldId];
    }

    /** @return list<array<string, mixed>> */
    private function find(int $listId, Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $tree = json_decode((string) ($query['filter_tree'] ?? '{}'), true);
        $condition = $tree['children'][0] ?? null;
        if (! is_array($condition)) {
            return array_values($this->records[$listId] ?? []);
        }
        $wanted = array_map(fn ($v) => mb_strtolower(trim((string) $v)), (array) $condition['value']);

        return array_values(array_filter($this->records[$listId] ?? [], function ($record) use ($condition, $wanted) {
            $value = $record['data']['f'.$condition['field_id']] ?? null;

            return is_scalar($value) && in_array(mb_strtolower(trim((string) $value)), $wanted, true);
        }));
    }

    /** @param  list<array<string, mixed>>  $items */
    private function createMany(int $listId, array $items, Request $request): PromiseInterface
    {
        if ($this->beforeCreate !== null) {
            $hook = $this->beforeCreate;
            $this->beforeCreate = null;
            $hook($this, $listId);
        }
        // Base revisa el límite del plan para el lote entero antes de crear nada.
        $total = array_sum(array_map('count', $this->records));
        if ($this->recordLimit !== null && $total + count($items) > $this->recordLimit) {
            return self::error(403, 'plan_limit_reached', "Alcanzaste el límite de {$this->recordLimit} registros del plan Gratis.");
        }
        $created = [];
        $failed = [];
        foreach ($items as $index => $item) {
            $data = (array) ($item['data'] ?? []);
            $reason = $this->rejectCreate !== null ? ($this->rejectCreate)($data) : null;
            if ($reason !== null) {
                $failed[] = ['index' => $index, 'code' => 'validation_failed', 'message' => $reason];

                continue;
            }
            $errors = $this->repeated($listId, $data, null);
            if ($errors !== []) {
                $failed[] = ['index' => $index, 'code' => 'validation_failed', 'message' => 'Datos del registro inválidos', 'errors' => $errors];

                continue;
            }
            $id = ++$this->seq;
            $this->records[$listId][$id] = ['id' => $id, 'list_id' => $listId, 'data' => [], 'relations' => (object) [], 'parent_id' => null];
            $this->write($listId, $id, $data);
            $created[] = ['index' => $index, 'record' => $this->records[$listId][$id]];
        }

        if ($this->cutNextCreate) {
            $this->cutNextCreate = false;

            // Base guardó las altas pero la respuesta no llegó (lo mismo que hace `Http::failedConnection()`).
            return Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out', $request->toPsrRequest()));
        }

        return Http::response(['created' => $created, 'failed' => $failed]);
    }

    /** @param  list<array<string, mixed>>  $items */
    private function updateMany(int $listId, array $items): array
    {
        $updated = [];
        $failed = [];
        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);
            if (! isset($this->records[$listId][$id])) {
                $failed[] = ['id' => $id, 'code' => 'record_not_found', 'message' => 'El registro no existe', 'status' => 404];

                continue;
            }
            $data = (array) ($item['data'] ?? []);
            $errors = $this->repeated($listId, $data, $id);
            if ($errors !== []) {
                $failed[] = ['id' => $id, 'code' => 'validation_failed', 'message' => 'Datos del registro inválidos'.' '.implode(' ', $errors)];

                continue;
            }
            $this->write($listId, $id, $data);
            $updated[] = $this->records[$listId][$id];
        }

        return ['updated' => $updated, 'failed' => $failed, 'cell_errors' => []];
    }

    /**
     * Escribe las celdas de un registro: las relaciones van a `relations` (reemplazan el conjunto) y lo demás a `data`.
     *
     * @param  array<string, mixed>  $data  por `f{id}`
     */
    private function write(int $listId, int $recordId, array $data): void
    {
        $relations = (array) $this->records[$listId][$recordId]['relations'];
        foreach ($data as $key => $value) {
            $field = $this->fields[$listId][(int) substr((string) $key, 1)] ?? null;
            if (($field['type'] ?? null) === 'relation') {
                $relations[$key] = array_values(array_map('intval', array_filter((array) $value, 'is_numeric')));
            } else {
                $this->records[$listId][$recordId]['data'][$key] = $value;
            }
        }
        $this->records[$listId][$recordId]['relations'] = (object) $relations;
    }

    /**
     * Los campos «Sin repetidos» cuyo valor ya está en otro registro, con el texto de Base, por slug.
     *
     * @param  array<string, mixed>  $data  por `f{id}`
     * @return array<string, string>
     */
    private function repeated(int $listId, array $data, ?int $self): array
    {
        $errors = [];
        foreach ($this->fields[$listId] ?? [] as $field) {
            $key = 'f'.$field['id'];
            $value = $data[$key] ?? null;
            if (! $field['is_unique'] || ! (is_string($value) || is_int($value) || is_float($value)) || trim((string) $value) === '') {
                continue;
            }
            $norm = mb_strtolower(trim((string) $value));
            foreach ($this->records[$listId] ?? [] as $id => $record) {
                $other = $record['data'][$key] ?? null;
                if ($id !== $self && is_scalar($other) && mb_strtolower(trim((string) $other)) === $norm) {
                    $errors[$field['slug']] = '«'.trim((string) $value).'» ya está en otro registro: «'.$field['label'].'» no admite valores repetidos.';
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $data  por slug
     * @return array<string, mixed> por `f{id}`
     */
    private function byKey(int $listId, array $data): array
    {
        $out = [];
        foreach ($data as $slug => $value) {
            $out['f'.$this->fieldId($listId, $slug)] = $value;
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $errors
     * @param  array<string, string>  $headers
     */
    private static function error(int $status, string $code, string $message, array $errors = [], array $headers = []): PromiseInterface
    {
        return Http::response(['code' => $code, 'message' => $message, 'data' => ['status' => $status] + ($errors !== [] ? ['errors' => $errors] : [])], $status, $headers);
    }

    /** @param  array<string, mixed>  $body */
    private function createWebhook(array $body): array
    {
        $id = ++$this->seq;
        $this->webhooks[$id] = $body + ['id' => $id, 'active' => true, 'secret' => 'whsec_'.bin2hex(random_bytes(12)), 'created_by_api' => true];

        return $this->webhooks[$id];
    }

    private function deleteWebhook(int $id): PromiseInterface
    {
        if (! isset($this->webhooks[$id])) {
            return self::error(404, 'not_found', 'El webhook no existe');
        }
        unset($this->webhooks[$id]);

        return Http::response(null, 204);
    }
}
