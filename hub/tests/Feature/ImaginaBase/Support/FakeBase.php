<?php

declare(strict_types=1);

namespace Tests\Feature\ImaginaBase\Support;

use App\Domain\ImaginaBase\Support\GrowthFields;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Un Imagina Base en memoria para las pruebas (0.64.0): listas, campos con sus opciones, registros, lotes de crear y
 * cambiar, búsqueda por un campo y el aviso. Responde como la API real (`docs/api-publica.md` de Base): las listas y los
 * campos en `data`, el lote con `created`/`failed` y `updated`/`failed`/`cell_errors`, el aviso con su secreto.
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

    /** @var array<string, array<string, mixed>> */
    public array $webhooks = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    public array $calls = [];

    public string $scope = 'full';

    public int $tenantId = 77;

    /** Si se llena, toda llamada responde con este estado y código (401 `api_token_invalid`, 429…). */
    public ?array $failWith = null;

    /** @var callable|null fn (array): ?string — el motivo para no crear un registro */
    public $rejectCreate = null;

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

    /** @param  array<string, mixed>  $data  celdas por slug */
    public function addRecord(int $listId, array $data): int
    {
        $id = ++$this->seq;
        $cells = [];
        foreach ($data as $slug => $value) {
            $cells['f'.$this->fieldId($listId, $slug)] = $value;
        }
        $this->records[$listId][$id] = ['id' => $id, 'list_id' => $listId, 'data' => $cells];

        return $id;
    }

    /** @return array<string, mixed> las celdas por slug */
    public function cells(int $listId, int $recordId): array
    {
        $out = [];
        foreach ($this->fields[$listId] as $field) {
            $key = 'f'.$field['id'];
            if (array_key_exists($key, $this->records[$listId][$recordId]['data'] ?? [])) {
                $out[$field['slug']] = $this->records[$listId][$recordId]['data'][$key];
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
     * El cuerpo firmado de un aviso de Base como lo manda Base.
     *
     * @param  array<string, mixed>  $data  celdas por slug
     * @param  list<array{slug: string, before: mixed, after: mixed}>|null  $changes
     * @return array{0: string, 1: string} el cuerpo y la firma
     */
    public function delivery(string $secret, string $event, int $listId, int $recordId, array $data = [], ?array $changes = null, ?string $id = null): array
    {
        $cells = [];
        foreach ($data as $slug => $value) {
            $cells['f'.$this->fieldId($listId, $slug)] = $value;
        }
        $body = [
            'id' => $id ?? 'evt_'.(++$this->seq),
            'event' => $event,
            'created_at' => now()->toIso8601String(),
            'tenant' => ['id' => $this->tenantId, 'slug' => 'empresa'],
            'list' => ['id' => $listId, 'slug' => $this->lists[$listId]['slug'] ?? 'x', 'name' => $this->lists[$listId]['name'] ?? 'x'],
            'record' => $event === 'record.deleted' ? ['id' => $recordId, 'list_id' => $listId, 'deleted' => true] : ['id' => $recordId, 'list_id' => $listId, 'data' => $cells],
        ];
        if ($changes !== null) {
            $body['changes'] = array_map(fn ($c) => ['field' => 'f'.$this->fieldId($listId, $c['slug']), 'slug' => $c['slug'], 'label' => $c['slug'], 'before' => $c['before'], 'after' => $c['after']], $changes);
        }
        $raw = (string) json_encode($body);

        return [$raw, ImaginaWhatsSignature::sign($raw, $secret)];
    }

    public function handle(Request $request): PromiseInterface
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $path = (string) preg_replace('#^/api/v1#', '', $path);
        $method = $request->method();
        $body = is_array($request->data()) ? $request->data() : [];
        $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body];
        if ($this->failWith !== null) {
            return Http::response(['code' => $this->failWith['code'], 'message' => $this->failWith['message'] ?? 'x'], $this->failWith['status'], $this->failWith['headers'] ?? []);
        }
        if ($request->header('Authorization')[0] !== 'Bearer '.self::TOKEN) {
            return Http::response(['code' => 'api_token_invalid', 'message' => 'Token inválido'], 401);
        }
        if ($method !== 'GET' && $this->scope === 'read') {
            return Http::response(['code' => 'api_read_only', 'message' => 'Solo lectura'], 403);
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
                ? Http::response(['data' => array_values($this->fields[(int) $m[1]])]) : Http::response(['code' => 'not_found', 'message' => 'x'], 404),
            $method === 'POST' && preg_match('#^/lists/(\d+)/fields$#', $path, $m) === 1 => Http::response($this->makeField((int) $m[1], $body), 201),
            $method === 'POST' && preg_match('#^/lists/(\d+)/fields/(\d+)/options$#', $path, $m) === 1 => Http::response($this->addOption((int) $m[1], (int) $m[2], $body), 201),
            $method === 'GET' && preg_match('#^/lists/(\d+)/records$#', $path, $m) === 1 => Http::response(['data' => $this->find((int) $m[1], $request)]),
            $method === 'GET' && preg_match('#^/lists/(\d+)/records/(\d+)$#', $path, $m) === 1 => isset($this->records[(int) $m[1]][(int) $m[2]])
                ? Http::response(['data' => $this->records[(int) $m[1]][(int) $m[2]]]) : Http::response(['code' => 'not_found', 'message' => 'x'], 404),
            $method === 'POST' && preg_match('#^/lists/(\d+)/records/batch$#', $path, $m) === 1 => Http::response($this->createMany((int) $m[1], (array) ($body['items'] ?? []))),
            $method === 'PATCH' && preg_match('#^/lists/(\d+)/records/batch$#', $path, $m) === 1 => Http::response($this->updateMany((int) $m[1], (array) ($body['items'] ?? []))),
            $method === 'POST' && $path === '/webhooks' => Http::response($this->createWebhook($body), 201),
            $method === 'PATCH' && preg_match('#^/webhooks/(.+)$#', $path, $m) === 1 => isset($this->webhooks[$m[1]])
                ? Http::response($this->webhooks[$m[1]] = array_merge($this->webhooks[$m[1]], $body)) : Http::response(['code' => 'not_found', 'message' => 'x'], 404),
            $method === 'DELETE' && preg_match('#^/webhooks/(.+)$#', $path, $m) === 1 => $this->deleteWebhook($m[1]),
            default => Http::response(['code' => 'not_found', 'message' => 'x'], 404),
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
    private function createMany(int $listId, array $items): array
    {
        $created = [];
        $failed = [];
        foreach ($items as $index => $item) {
            $data = (array) ($item['data'] ?? []);
            $reason = $this->rejectCreate !== null ? ($this->rejectCreate)($data) : null;
            if ($reason !== null) {
                $failed[] = ['index' => $index, 'code' => 'validation_failed', 'message' => $reason];

                continue;
            }
            $id = ++$this->seq;
            $this->records[$listId][$id] = ['id' => $id, 'list_id' => $listId, 'data' => $data];
            $created[] = ['index' => $index, 'record' => $this->records[$listId][$id]];
        }

        return ['created' => $created, 'failed' => $failed];
    }

    /** @param  list<array<string, mixed>>  $items */
    private function updateMany(int $listId, array $items): array
    {
        $updated = [];
        $failed = [];
        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);
            if (! isset($this->records[$listId][$id])) {
                $failed[] = ['id' => $id, 'code' => 'not_found', 'message' => 'No existe'];

                continue;
            }
            $this->records[$listId][$id]['data'] = array_merge($this->records[$listId][$id]['data'], (array) ($item['data'] ?? []));
            $updated[] = $this->records[$listId][$id];
        }

        return ['updated' => $updated, 'failed' => $failed, 'cell_errors' => []];
    }

    /** @param  array<string, mixed>  $body */
    private function createWebhook(array $body): array
    {
        $id = 'wh_'.(++$this->seq);
        $this->webhooks[$id] = $body + ['id' => $id, 'active' => true, 'secret' => 'whsec_'.bin2hex(random_bytes(12))];

        return $this->webhooks[$id];
    }

    private function deleteWebhook(string $id): PromiseInterface
    {
        unset($this->webhooks[$id]);

        return Http::response(null, 204);
    }
}
