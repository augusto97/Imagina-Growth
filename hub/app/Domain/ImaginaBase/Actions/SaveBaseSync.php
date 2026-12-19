<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Actions;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\ImaginaBase\Jobs\SyncToBase;
use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseRecord;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaBase\Support\BaseApiException;
use App\Domain\ImaginaBase\Support\BaseClient;
use App\Domain\ImaginaBase\Support\FieldMeta;
use App\Domain\ImaginaBase\Support\GrowthFields;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Guardar qué se sincroniza con qué lista de Base (0.64.0): la lista (una que existe o una nueva), el emparejamiento de
 * campos (uno que existe o uno nuevo, «Crear en Base») y los filtros. Valida contra la lista real de Base: cada campo
 * con un tipo que sirve para ese dato, la relación «Cliente» hacia la lista de clientes, cada campo una sola vez.
 *
 * Si cambia la lista se olvidan los enlaces de registros; si cambia la lista, los campos o los filtros, el envío vuelve a
 * empezar (solo va lo que cambió, por las huellas de cada campo).
 */
final class SaveBaseSync
{
    /** Opciones que se crean de una vez en un campo de selección nuevo. */
    public const SEED_OPTIONS_MAX = 60;

    public function __construct(
        private readonly EnsureBaseWebhook $webhook,
        private readonly RecordAuditLog $audit,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * @param  array{list: array{id?: int|null, create?: array{name?: string|null}|null}, fields: list<array{growth: string, field_id?: int|null, create?: bool|null, direction?: string|null}>, options?: array<string, mixed>|null, create_from_base?: bool|null, enabled?: bool|null}  $input
     */
    public function handle(Workspace $workspace, string $source, array $input, ?string $userId): BaseSync
    {
        $connection = $this->connection();
        $this->allowed($workspace, $source);
        $this->requireGrowthId($source, $input);
        $options = $this->options($source, (array) ($input['options'] ?? []));
        $client = BaseClient::for($connection);
        $existing = BaseSync::query()->where('source', $source)->first();
        $taken = isset($input['list']['id']) ? BaseSync::query()->where('list_id', (int) $input['list']['id'])->where('source', '!=', $source)->value('source') : null;
        if ($taken !== null) {
            // Una lista lleva una sola cosa: si clientes y pedidos fueran a la misma, cada uno pisaría los registros del otro.
            throw ValidationException::withMessages(['list' => __('Esa lista ya lleva tus :what. Elige otra o crea una nueva.', ['what' => mb_strtolower((string) __('imagina_base.lists.'.$taken))])]);
        }

        try {
            [$listId, $listName, $listSlug] = $this->list($client, $source, $input['list']);
            $fields = $this->fieldsOf($client, $listId);
            $contactsList = $source === BaseSync::CONTACTS ? null : BaseSync::query()->where('source', BaseSync::CONTACTS)->value('list_id');
            $mapping = $this->mapping($workspace, $client, $source, $listId, $fields, $input['fields'], $contactsList !== null ? (int) $contactsList : null, $options);
        } catch (BaseApiException $e) {
            throw ValidationException::withMessages(['list' => $e->words()]);
        }
        $createFromBase = $source !== BaseSync::ORDERS && (bool) ($input['create_from_base'] ?? false);
        if ($createFromBase) {
            $keys = array_column($mapping, 'growth');
            $needs = $source === BaseSync::CONTACTS ? ['email', 'phone'] : ['contact', 'email', 'phone'];
            if (array_intersect($keys, $needs) === []) {
                throw ValidationException::withMessages(['create_from_base' => $source === BaseSync::CONTACTS
                    ? __('Para crear clientes desde Base, empareja el correo o el WhatsApp.')
                    : __('Para crear leads desde Base, empareja el cliente, el correo o el WhatsApp.')]);
            }
        }

        $sync = DB::transaction(function () use ($workspace, $connection, $source, $existing, $listId, $listName, $listSlug, $mapping, $options, $createFromBase, $input): BaseSync {
            $sync = $existing ?? new BaseSync(['workspace_id' => $workspace->id, 'source' => $source]);
            $listChanged = $existing === null || $existing->list_id !== $listId;
            $restart = $listChanged || $existing->mapping() !== $mapping || (array) $existing->options !== $options;
            if ($existing !== null && $listChanged) {
                BaseRecord::query()->where('sync_id', $existing->id)->delete();
            }
            $sync->fill([
                'connection_id' => $connection->id,
                'list_id' => $listId,
                'list_name' => mb_substr($listName, 0, 190),
                'list_slug' => $listSlug !== null ? mb_substr($listSlug, 0, 120) : null,
                'fields' => $mapping,
                'options' => $options,
                'create_from_base' => $createFromBase,
                'enabled' => (bool) ($input['enabled'] ?? true),
            ]);
            if ($restart) {
                $sync->fill(['status' => 'pending', 'cursor_at' => null, 'cursor_id' => null, 'segment_cursor_at' => null, 'caught_up_at' => null, 'paused_until' => null, 'last_error' => null]);
            }
            if ($listChanged) {
                $sync->stats = null;
            }
            $sync->save();

            return $sync;
        });

        try {
            FieldMeta::refresh($sync, $client);
        } catch (BaseApiException) {
            // La primera vuelta del envío los vuelve a leer.
        }
        $this->webhook->handle($connection->refresh());
        $this->audit->handle('imagina_base.sync_saved', $sync, [
            'source' => $source, 'list' => $sync->list_name, 'fields' => count($mapping),
            'create_from_base' => $createFromBase, 'enabled' => $sync->enabled,
        ], $workspace->id, userId: $userId);
        if ($sync->enabled) {
            SyncToBase::dispatch($sync->id, $workspace->id)->afterCommit();
        }

        return $sync->refresh();
    }

    /** Pausar o reanudar una sincronización. */
    public function toggle(BaseSync $sync, bool $enabled, ?string $userId): BaseSync
    {
        $sync->forceFill(['enabled' => $enabled, 'paused_until' => null])->save();
        $connection = BaseConnection::query()->find($sync->connection_id);
        if ($connection !== null) {
            $this->webhook->handle($connection);
        }
        $this->audit->handle($enabled ? 'imagina_base.sync_resumed' : 'imagina_base.sync_paused', $sync, ['source' => $sync->source], $sync->workspace_id, userId: $userId);
        if ($enabled) {
            SyncToBase::dispatch($sync->id, $sync->workspace_id)->afterCommit();
        }

        return $sync;
    }

    /** Dejar de sincronizar una fuente. Los registros que ya están en Base se quedan allá. */
    public function delete(BaseSync $sync, ?string $userId): void
    {
        BaseRecord::query()->where('sync_id', $sync->id)->delete();
        $sync->delete();
        $connection = BaseConnection::query()->find($sync->connection_id);
        if ($connection !== null) {
            $this->webhook->handle($connection);
        }
        $this->audit->handle('imagina_base.sync_removed', $sync, ['source' => $sync->source, 'list' => $sync->list_name], $sync->workspace_id, userId: $userId);
    }

    private function connection(): BaseConnection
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

    private function allowed(Workspace $workspace, string $source): void
    {
        if (! in_array($source, BaseSync::SOURCES, true)) {
            throw ValidationException::withMessages(['source' => __('Eso no se puede sincronizar.')]);
        }
        if ($source === BaseSync::LEADS && ! $this->entitlements->allows($workspace, 'services')) {
            throw ValidationException::withMessages(['source' => __('Tu plan no incluye el embudo de leads.')]);
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function options(string $source, array $raw): array
    {
        if ($source === BaseSync::CONTACTS) {
            $id = $raw['segment_id'] ?? null;
            if ($id === null || $id === '') {
                return [];
            }
            $segment = Segment::findByPublicId(is_string($id) ? $id : null);
            if ($segment === null) {
                throw ValidationException::withMessages(['options.segment_id' => __('Ese grupo ya no existe.')]);
            }

            return ['segment_id' => $segment->id];
        }
        if ($source === BaseSync::LEADS) {
            $id = $raw['pipeline_id'] ?? null;
            if ($id === null || $id === '') {
                return [];
            }
            $pipeline = LeadPipeline::findByPublicId(is_string($id) ? $id : null);
            if ($pipeline === null) {
                throw ValidationException::withMessages(['options.pipeline_id' => __('Ese embudo ya no existe.')]);
            }

            return ['pipeline_id' => $pipeline->id];
        }

        return (bool) ($raw['only_paid'] ?? false) ? ['only_paid' => true] : [];
    }

    /**
     * @param  array{id?: int|null, create?: array{name?: string|null}|null}  $list
     * @return array{0: int, 1: string, 2: string|null}
     */
    private function list(BaseClient $client, string $source, array $list): array
    {
        if (isset($list['create'])) {
            $name = trim((string) ($list['create']['name'] ?? ''));
            $created = $client->createList(mb_substr($name !== '' ? $name : (string) __('imagina_base.lists.'.$source), 0, 120));
            if (! isset($created['id'])) {
                throw new BaseApiException('unexpected_response', __('Imagina Base no devolvió la lista nueva.'));
            }

            return [(int) $created['id'], (string) ($created['name'] ?? $name), isset($created['slug']) ? (string) $created['slug'] : null];
        }
        $id = (int) ($list['id'] ?? 0);
        foreach ($client->lists() as $row) {
            if ((int) ($row['id'] ?? 0) === $id && $id > 0) {
                return [$id, (string) ($row['name'] ?? ''), isset($row['slug']) ? (string) $row['slug'] : null];
            }
        }
        throw ValidationException::withMessages(['list' => __('Esa lista ya no está en Imagina Base.')]);
    }

    /** @return array<int, array<string, mixed>> */
    private function fieldsOf(BaseClient $client, int $listId): array
    {
        $out = [];
        foreach ($client->fields($listId) as $field) {
            if (isset($field['id'])) {
                $out[(int) $field['id']] = $field;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @param  list<array{growth: string, field_id?: int|null, create?: bool|null, direction?: string|null}>  $rows
     * @param  array<string, mixed>  $options
     * @return list<array{growth: string, field_id: int, direction: string}>
     */
    private function mapping(Workspace $workspace, BaseClient $client, string $source, int $listId, array $fields, array $rows, ?int $contactsList, array $options): array
    {
        $out = [];
        $seen = [];
        $used = [];
        foreach (array_values($rows) as $i => $row) {
            $key = (string) ($row['growth'] ?? '');
            $catalog = GrowthFields::find($source, $key);
            if ($catalog === null) {
                throw ValidationException::withMessages(["fields.$i.growth" => __('Ese dato no existe en Imagina Growth.')]);
            }
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["fields.$i.growth" => __(':field está emparejado dos veces.', ['field' => $catalog['label']])]);
            }
            $seen[$key] = true;
            if ($catalog['kind'] === 'relation' && $contactsList === null) {
                throw ValidationException::withMessages(["fields.$i.field_id" => __('Para llevar el cliente, sincroniza primero tus clientes con una lista de Base.')]);
            }
            if ((bool) ($row['create'] ?? false)) {
                $created = $client->createField($listId, $this->newField($workspace, $source, $catalog, $contactsList, $options));
                if (! isset($created['id'])) {
                    throw new BaseApiException('unexpected_response', __('Imagina Base no devolvió el campo nuevo.'));
                }
                $fieldId = (int) $created['id'];
                $fields[$fieldId] = $created;
            } else {
                $fieldId = (int) ($row['field_id'] ?? 0);
                $field = $fields[$fieldId] ?? null;
                if ($field === null) {
                    throw ValidationException::withMessages(["fields.$i.field_id" => __('Ese campo ya no está en la lista.')]);
                }
                $type = (string) ($field['type'] ?? '');
                if (! GrowthFields::accepts($catalog['kind'], $type)) {
                    throw ValidationException::withMessages(["fields.$i.field_id" => __('El campo «:base» no sirve para :field.', ['base' => (string) ($field['label'] ?? ''), 'field' => $catalog['label']])]);
                }
                if ($type === 'relation' && FieldMeta::of($field)['target_list_id'] !== $contactsList) {
                    throw ValidationException::withMessages(["fields.$i.field_id" => __('El campo «:base» apunta a otra lista: debe apuntar a la lista de tus clientes.', ['base' => (string) ($field['label'] ?? '')])]);
                }
            }
            if (isset($used[$fieldId])) {
                throw ValidationException::withMessages(["fields.$i.field_id" => __('Ese campo de Base ya está emparejado con otro dato.')]);
            }
            $used[$fieldId] = true;
            $out[] = ['growth' => $key, 'field_id' => $fieldId, 'direction' => $catalog['both'] && ($row['direction'] ?? 'out') === 'both' ? 'both' : 'out'];
        }
        if ($out === []) {
            throw ValidationException::withMessages(['fields' => __('Empareja al menos un dato.')]);
        }

        return $out;
    }

    /**
     * Toda sincronización lleva el «ID en Imagina Growth» (revisión 2026-12). Base no tiene clave de idempotencia: un
     * alta que se corta (tiempo de espera) pudo quedar creada sin que lo sepamos, y la guía de su API pide buscar por la
     * clave externa antes de reintentar y tener ese campo «Sin repetidos» como red. `PushToBase::match` busca por él y el
     * campo que crea el hub nace único. Se revisa antes de tocar Base: así no queda una lista a medias.
     *
     * @param  array{fields: list<array{growth: string}>, create_from_base?: bool|null}  $input
     */
    private function requireGrowthId(string $source, array $input): void
    {
        if (in_array('growth_id', array_column($input['fields'], 'growth'), true)) {
            return;
        }
        $field = __('imagina_base.fields.'.$source.'.growth_id');
        if ($source !== BaseSync::ORDERS && (bool) ($input['create_from_base'] ?? false)) {
            throw ValidationException::withMessages(['create_from_base' => __('Para crear desde Base, empareja también «:field»: así se sabe qué registros vienen de Growth.', ['field' => $field])]);
        }

        throw ValidationException::withMessages(['fields' => __('Empareja «:field»: con ese dato, un envío que se corta no duplica registros en Base.', ['field' => $field])]);
    }

    /**
     * Lo que se manda a Base para crear el campo de un dato: su nombre, el tipo de fábrica y su configuración.
     *
     * @param  array{key: string, kind: string, label: string, both: bool, match: bool, suggest: list<string>, options?: list<string>}  $catalog
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function newField(Workspace $workspace, string $source, array $catalog, ?int $contactsList, array $options): array
    {
        $type = GrowthFields::defaultType($catalog['kind']);
        $body = ['label' => mb_substr($catalog['label'], 0, 190), 'type' => $type];
        $config = match ($type) {
            'currency' => ['currency' => strtoupper((string) ($workspace->currency ?: 'COP')), 'precision' => in_array(strtoupper((string) $workspace->currency), ['COP', 'VES'], true) ? 0 : 2],
            'relation' => ['target_list_id' => $contactsList],
            'select', 'multi_select' => ['options' => self::seedOptions($this->words($source, $catalog, $options))],
            default => null,
        };
        if ($config !== null) {
            $body['config'] = $config;
        }
        if ($catalog['key'] === 'growth_id') {
            $body['is_unique'] = true;
            $body['is_indexed'] = true;
        } elseif ($catalog['match']) {
            $body['is_indexed'] = true;
        }

        return $body;
    }

    /**
     * Las palabras que ya se conocen de un dato de selección (para que el campo nazca con sus opciones).
     *
     * @param  array{key: string, kind: string, label: string, both: bool, match: bool, suggest: list<string>, options?: list<string>}  $catalog
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function words(string $source, array $catalog, array $options): array
    {
        if (isset($catalog['options'])) {
            return $catalog['options'];
        }
        $group = match ([$source, $catalog['key']]) {
            [BaseSync::CONTACTS, 'lifecycle'] => 'lifecycle',
            [BaseSync::CONTACTS, 'rfm'] => 'rfm',
            [BaseSync::CONTACTS, 'churn'] => 'churn',
            [BaseSync::LEADS, 'temperature'] => 'temperature',
            [BaseSync::ORDERS, 'status'] => 'order_status',
            default => null,
        };
        if ($group !== null) {
            $words = __('imagina_base.'.$group);

            return is_array($words) ? array_values(array_map('strval', $words)) : [];
        }
        if ($source === BaseSync::LEADS && $catalog['key'] === 'stage') {
            $pipelines = LeadPipeline::query()->when(isset($options['pipeline_id']), fn ($q) => $q->whereKey($options['pipeline_id']))->get();
            $words = [];
            foreach ($pipelines as $pipeline) {
                foreach ((array) $pipeline->stages as $stage) {
                    $words[] = (string) ($stage['label'] ?? '');
                }
            }

            return $words;
        }
        if ($source === BaseSync::CONTACTS && $catalog['key'] === 'tags') {
            return [];
        }
        if (str_starts_with($catalog['key'], GrowthFields::CUSTOM_PREFIX)) {
            $field = ContactField::query()->where('key', substr($catalog['key'], strlen(GrowthFields::CUSTOM_PREFIX)))->first();

            return $field !== null ? array_values(array_map(fn ($o) => is_array($o) ? (string) ($o['label'] ?? $o['value'] ?? '') : (string) $o, (array) $field->options)) : [];
        }

        return [];
    }

    /**
     * @param  list<string>  $words
     * @return list<array{value: string, label: string}>
     */
    public static function seedOptions(array $words): array
    {
        $out = [];
        $seen = [];
        foreach ($words as $word) {
            $word = trim(mb_substr($word, 0, 190));
            $value = GrowthFields::slug($word);
            if ($word === '' || $value === '' || isset($seen[$value])) {
                continue;
            }
            $seen[$value] = true;
            $out[] = ['value' => mb_substr($value, 0, 190), 'label' => $word];
            if (count($out) >= self::SEED_OPTIONS_MAX) {
                break;
            }
        }

        return $out;
    }
}
