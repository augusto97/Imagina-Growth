<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Http;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\ImaginaBase\Actions\ConnectBase;
use App\Domain\ImaginaBase\Actions\DisconnectBase;
use App\Domain\ImaginaBase\Actions\EnsureBaseWebhook;
use App\Domain\ImaginaBase\Actions\PushToBase;
use App\Domain\ImaginaBase\Actions\SaveBaseSync;
use App\Domain\ImaginaBase\Jobs\SyncToBase;
use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaBase\Support\BaseApiException;
use App\Domain\ImaginaBase\Support\BaseClient;
use App\Domain\ImaginaBase\Support\GrowthFields;
use App\Domain\ImaginaBase\Support\RecordValues;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * La pantalla de Imagina Base (0.64.0, modulos.md M19): conectar con la llave, ver las listas y sus campos, guardar qué
 * se sincroniza con cada lista, pausar, quitar, volver a enviar lo que falló y sincronizar ahora. Solo quien puede
 * `manageApi` (dueño y administrador); los leads, con el embudo en el plan.
 */
final class BaseSyncController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET integrations/imagina-base */
    public function show(Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $workspace = $this->current->get();
        $connection = BaseConnection::query()->first();
        $syncs = BaseSync::query()->get()->keyBy('source');
        $available = $this->available($workspace, $entitlements);

        return new JsonResponse([
            'connection' => $connection !== null ? $this->presentConnection($connection) : null,
            'default_url' => rtrim((string) config('igr.imagina_base.url'), '/'),
            'sources' => array_map(fn (string $source) => [
                'source' => $source,
                'available' => $available[$source],
                'sync' => ($sync = $syncs->get($source)) instanceof BaseSync ? $this->presentSync($sync, $connection) : null,
            ], BaseSync::SOURCES),
            'catalog' => array_combine(BaseSync::SOURCES, array_map(fn (string $s) => $available[$s] ? GrowthFields::for($s) : [], BaseSync::SOURCES)),
            'choices' => [
                'segments' => Segment::query()->orderByDesc('is_system')->orderBy('name')->limit(300)->get(['id', 'name', 'member_count', 'is_system'])
                    ->map(fn (Segment $s) => ['id' => $s->publicId(), 'name' => $s->name, 'members' => (int) $s->member_count])->all(),
                'pipelines' => $available[BaseSync::LEADS]
                    ? LeadPipeline::query()->orderByDesc('is_default')->orderBy('name')->get(['id', 'name'])->map(fn (LeadPipeline $p) => ['id' => $p->publicId(), 'name' => $p->name])->all()
                    : [],
            ],
        ]);
    }

    /** POST integrations/imagina-base/connection {token, base_url?} */
    public function connect(Request $request, ConnectBase $connect): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $data = $request->validate([
            'token' => ['required', 'string', 'max:300'],
            'base_url' => ['nullable', 'string', 'max:200'],
        ]);
        $connection = $connect->handle($this->current->get(), (string) $data['token'], $data['base_url'] ?? null, $request->user()?->id);

        return new JsonResponse(['connection' => $this->presentConnection($connection)], 201);
    }

    /** DELETE integrations/imagina-base/connection */
    public function disconnect(Request $request, DisconnectBase $disconnect): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $connection = BaseConnection::query()->first() ?? abort(404);
        $disconnect->handle($connection, $request->user()?->id);

        return new JsonResponse(['disconnected' => true]);
    }

    /** POST integrations/imagina-base/connection/webhook: vuelve a registrar el aviso de Base. */
    public function webhook(EnsureBaseWebhook $webhook): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $connection = $this->activeConnection();
        $connection->forceFill(['last_error' => null])->save();
        $webhook->handle($connection);

        return new JsonResponse(['connection' => $this->presentConnection($connection->refresh())]);
    }

    /** GET integrations/imagina-base/lists */
    public function lists(): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $connection = $this->activeConnection();
        try {
            $lists = BaseClient::for($connection)->lists();
        } catch (BaseApiException $e) {
            throw ValidationException::withMessages(['connection' => $e->words()]);
        }
        $used = BaseSync::query()->get(['source', 'list_id'])->mapWithKeys(fn (BaseSync $s) => [(int) $s->list_id => $s->source])->all();

        return new JsonResponse(['data' => array_values(array_map(fn (array $l) => [
            'id' => (int) ($l['id'] ?? 0),
            'name' => (string) ($l['name'] ?? ''),
            'slug' => isset($l['slug']) ? (string) $l['slug'] : null,
            'icon' => isset($l['icon']) && is_string($l['icon']) ? $l['icon'] : null,
            'used_by' => $used[(int) ($l['id'] ?? 0)] ?? null,
        ], array_filter($lists, fn (array $l) => (int) ($l['id'] ?? 0) > 0)))]);
    }

    /** GET integrations/imagina-base/lists/{list}/fields?source= */
    public function fields(Request $request, Entitlements $entitlements, string $list): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $source = $this->source((string) $request->query('source', ''), $entitlements);
        $connection = $this->activeConnection();
        try {
            $fields = BaseClient::for($connection)->fields((int) $list);
        } catch (BaseApiException $e) {
            throw ValidationException::withMessages(['list' => $e->words()]);
        }
        $contactsList = BaseSync::query()->where('source', BaseSync::CONTACTS)->value('list_id');

        return new JsonResponse([
            'data' => array_values(array_map(fn (array $f) => [
                'id' => (int) ($f['id'] ?? 0),
                'label' => (string) ($f['label'] ?? ''),
                'slug' => (string) ($f['slug'] ?? ''),
                'type' => (string) ($f['type'] ?? ''),
                'is_unique' => (bool) ($f['is_unique'] ?? false),
                'is_primary' => (bool) ($f['is_primary'] ?? false),
                'target_list_id' => is_array($f['config'] ?? null) && isset($f['config']['target_list_id']) ? (int) $f['config']['target_list_id'] : null,
            ], array_filter($fields, fn (array $f) => (int) ($f['id'] ?? 0) > 0))),
            'suggested' => GrowthFields::suggest($source, $fields),
            'contacts_list_id' => $contactsList !== null ? (int) $contactsList : null,
        ]);
    }

    /** PUT integrations/imagina-base/syncs/{source} */
    public function save(Request $request, Entitlements $entitlements, SaveBaseSync $save, string $source): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $this->source($source, $entitlements);
        $data = $request->validate([
            'list' => ['required', 'array'],
            'list.id' => ['nullable', 'integer', 'min:1', 'required_without:list.create'],
            'list.create' => ['nullable', 'array'],
            'list.create.name' => ['nullable', 'string', 'max:120'],
            'fields' => ['required', 'array', 'min:1', 'max:80'],
            'fields.*.growth' => ['required', 'string', 'max:80'],
            'fields.*.field_id' => ['nullable', 'integer', 'min:1'],
            'fields.*.create' => ['nullable', 'boolean'],
            'fields.*.direction' => ['nullable', Rule::in(['out', 'both'])],
            'options' => ['nullable', 'array'],
            'options.segment_id' => ['nullable', 'string', 'max:40'],
            'options.pipeline_id' => ['nullable', 'string', 'max:40'],
            'options.only_paid' => ['nullable', 'boolean'],
            'create_from_base' => ['nullable', 'boolean'],
            'enabled' => ['nullable', 'boolean'],
        ]);
        foreach ($data['fields'] as $i => $field) {
            if (empty($field['field_id']) && empty($field['create'])) {
                throw ValidationException::withMessages(["fields.$i.field_id" => __('Elige un campo de la lista o «Crear en Base».')]);
            }
        }
        /** @var array{list: array{id?: int|null, create?: array{name?: string|null}|null}, fields: list<array{growth: string, field_id?: int|null, create?: bool|null, direction?: string|null}>, options?: array<string, mixed>|null, create_from_base?: bool|null, enabled?: bool|null} $data */
        $sync = $save->handle($this->current->get(), $source, $data, $request->user()?->id);

        return new JsonResponse(['sync' => $this->presentSync($sync, BaseConnection::query()->first())]);
    }

    /** PATCH integrations/imagina-base/syncs/{source} {enabled} */
    public function toggle(Request $request, SaveBaseSync $save, string $source): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $sync = $this->sync($source);
        $save->toggle($sync, (bool) $data['enabled'], $request->user()?->id);

        return new JsonResponse(['sync' => $this->presentSync($sync->refresh(), BaseConnection::query()->first())]);
    }

    /** DELETE integrations/imagina-base/syncs/{source} */
    public function destroy(Request $request, SaveBaseSync $save, string $source): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $save->delete($this->sync($source), $request->user()?->id);

        return new JsonResponse(['deleted' => true]);
    }

    /** POST integrations/imagina-base/syncs/{source}/retry: vuelve a enviar lo que falló y lo que se borró en Base. */
    public function retry(Request $request, RecordAuditLog $audit, string $source): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $sync = $this->sync($source);
        $failed = BaseRecord::query()->where('sync_id', $sync->id)->whereNotNull('failed_at')
            ->update(['failures' => 0, 'failed_at' => now()->subDay(), 'error' => null]);
        $deleted = BaseRecord::query()->where('sync_id', $sync->id)->where('error', BaseRecord::DELETED)->delete();
        $sync->forceFill(['paused_until' => null, 'cursor_at' => $deleted > 0 ? null : $sync->cursor_at, 'cursor_id' => $deleted > 0 ? null : $sync->cursor_id])->save();
        $audit->handle('imagina_base.sync_retried', $sync, ['source' => $source, 'failed' => $failed, 'deleted' => $deleted], $sync->workspace_id, userId: $request->user()?->id);
        if ($sync->enabled) {
            SyncToBase::dispatch($sync->id, $sync->workspace_id)->afterCommit();
        }

        return new JsonResponse(['sync' => $this->presentSync($sync->refresh(), BaseConnection::query()->first())]);
    }

    /** POST integrations/imagina-base/syncs/{source}/run: sincronizar ahora. */
    public function run(string $source): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $sync = $this->sync($source);
        if (! $sync->enabled) {
            throw ValidationException::withMessages(['sync' => __('Reanuda la sincronización primero.')]);
        }
        $this->activeConnection();
        $sync->forceFill(['paused_until' => null])->save();
        SyncToBase::dispatch($sync->id, $sync->workspace_id);

        return new JsonResponse(['queued' => true]);
    }

    /** @return array<string, mixed> */
    private function presentConnection(BaseConnection $connection): array
    {
        return [
            'id' => $connection->publicId(),
            'base_url' => $connection->base_url,
            'tenant_name' => $connection->tenant_name,
            'connected_as' => $connection->connected_as,
            'token_hint' => $connection->token_hint,
            'status' => $connection->status,
            'last_error' => $connection->last_error,
            'webhook' => [
                'status' => $connection->webhook_status,
                'url' => EnsureBaseWebhook::url($connection),
                'last_event_at' => $connection->last_event_at?->toIso8601String(),
            ],
            'connected_at' => $connection->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentSync(BaseSync $sync, ?BaseConnection $connection): array
    {
        $records = BaseRecord::query()->where('sync_id', $sync->id)
            ->selectRaw('SUM(record_id IS NOT NULL) as linked')
            ->selectRaw('SUM(record_id IS NOT NULL AND origin = ?) as from_base', ['base'])
            ->selectRaw('SUM(failed_at IS NOT NULL AND failures >= ?) as failed', [PushToBase::MAX_FAILURES])
            ->selectRaw('SUM(failed_at IS NOT NULL AND failures < ?) as retrying', [PushToBase::MAX_FAILURES])
            ->selectRaw('SUM(error = ?) as deleted', [BaseRecord::DELETED])
            ->first();
        $options = (array) $sync->options;
        $segment = is_string($options['segment_id'] ?? null) ? Segment::query()->whereKey($options['segment_id'])->first() : null;
        $pipeline = is_string($options['pipeline_id'] ?? null) ? LeadPipeline::query()->whereKey($options['pipeline_id'])->first() : null;

        return [
            'id' => $sync->publicId(),
            'source' => $sync->source,
            'list' => ['id' => $sync->list_id, 'name' => $sync->list_name, 'url' => $sync->listUrl($connection?->base_url)],
            'fields' => array_map(fn (array $m) => $m + ['label' => (string) ($sync->meta($m['field_id'])['label'] ?? '')], $sync->mapping()),
            'options' => [
                'segment_id' => $segment?->publicId(),
                'segment_name' => $segment?->name,
                'pipeline_id' => $pipeline?->publicId(),
                'pipeline_name' => $pipeline?->name,
                'only_paid' => (bool) ($options['only_paid'] ?? false),
            ],
            'create_from_base' => $sync->create_from_base,
            'enabled' => $sync->enabled,
            'status' => $sync->status,
            'last_error' => $sync->last_error,
            'paused_until' => $sync->paused_until?->isFuture() ? $sync->paused_until->toIso8601String() : null,
            'caught_up' => $sync->caught_up_at !== null,
            'last_synced_at' => $sync->last_synced_at?->toIso8601String(),
            'counts' => [
                'total' => RecordValues::total($sync),
                'linked' => (int) ($records->linked ?? 0),
                'from_base' => (int) ($records->from_base ?? 0),
                'failed' => (int) ($records->failed ?? 0),
                'retrying' => (int) ($records->retrying ?? 0),
                'deleted' => (int) ($records->deleted ?? 0),
            ],
        ];
    }

    /** @return array<string, bool> */
    private function available(Workspace $workspace, Entitlements $entitlements): array
    {
        return [
            BaseSync::CONTACTS => true,
            BaseSync::LEADS => $entitlements->allows($workspace, 'services'),
            BaseSync::ORDERS => true,
        ];
    }

    private function source(string $source, Entitlements $entitlements): string
    {
        if (! in_array($source, BaseSync::SOURCES, true)) {
            abort(404);
        }
        if (! $this->available($this->current->get(), $entitlements)[$source]) {
            throw ValidationException::withMessages(['source' => __('Tu plan no incluye el embudo de leads.')]);
        }

        return $source;
    }

    private function sync(string $source): BaseSync
    {
        if (! in_array($source, BaseSync::SOURCES, true)) {
            abort(404);
        }

        return BaseSync::query()->where('source', $source)->first() ?? abort(404);
    }

    private function activeConnection(): BaseConnection
    {
        $connection = BaseConnection::query()->first();
        if ($connection === null) {
            throw ValidationException::withMessages(['connection' => __('Conecta Imagina Base primero.')]);
        }
        if (! $connection->isActive()) {
            throw ValidationException::withMessages(['connection' => $connection->last_error ?: __('La conexión con Imagina Base tiene un problema. Pega la llave otra vez.')]);
        }

        return $connection;
    }
}
