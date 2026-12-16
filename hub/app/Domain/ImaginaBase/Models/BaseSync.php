<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Qué se sincroniza con qué lista de Base (0.64.0): una fuente (`contacts`, `leads` u `orders`) con una lista.
 *
 * - `fields`: `[{growth, field_id, direction}]` con `direction` `out` (de Growth a Base) o `both` (también de Base a
 *   Growth; solo los campos que `GrowthFields` deja editar).
 * - `field_meta`: lo que se sabe de cada campo de la lista (`{f{id}: {type, label, slug, options, target_list_id}}`),
 *   para convertir valores sin volver a pedir los campos.
 * - `options`: `segment_id` (contactos), `pipeline_id` (leads) y `only_paid` (pedidos).
 * - `cursor_at` + `cursor_id`: por dónde va el envío sobre `updated_at` (null = desde el principio).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $connection_id
 * @property string $source
 * @property int $list_id
 * @property string|null $list_name
 * @property string|null $list_slug
 * @property list<array{growth: string, field_id: int, direction: string}> $fields
 * @property array<string, mixed>|null $options
 * @property array<string, array<string, mixed>>|null $field_meta
 * @property array<string, mixed>|null $stats
 * @property bool $enabled
 * @property bool $create_from_base
 * @property string $status pending | syncing | ok | error
 * @property CarbonInterface|null $cursor_at
 * @property string|null $cursor_id
 * @property CarbonInterface|null $segment_cursor_at
 * @property CarbonInterface|null $caught_up_at
 * @property CarbonInterface|null $last_run_at
 * @property CarbonInterface|null $last_synced_at
 * @property CarbonInterface|null $paused_until
 * @property string|null $last_error
 */
class BaseSync extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ibs';

    public const CONTACTS = 'contacts';

    public const LEADS = 'leads';

    public const ORDERS = 'orders';

    public const SOURCES = [self::CONTACTS, self::LEADS, self::ORDERS];

    protected $fillable = ['workspace_id', 'connection_id', 'source', 'list_id', 'list_name', 'list_slug', 'fields', 'options', 'field_meta', 'stats', 'enabled', 'create_from_base', 'status', 'cursor_at', 'cursor_id', 'segment_cursor_at', 'caught_up_at', 'last_run_at', 'last_synced_at', 'paused_until', 'last_error'];

    protected function casts(): array
    {
        return [
            'list_id' => 'integer',
            'fields' => 'array',
            'options' => 'array',
            'field_meta' => 'array',
            'stats' => 'array',
            'enabled' => 'boolean',
            'create_from_base' => 'boolean',
            'cursor_at' => 'datetime',
            'segment_cursor_at' => 'datetime',
            'caught_up_at' => 'datetime',
            'last_run_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'paused_until' => 'datetime',
        ];
    }

    /** @return BelongsTo<BaseConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(BaseConnection::class, 'connection_id');
    }

    /** @return list<array{growth: string, field_id: int, direction: string}> */
    public function mapping(): array
    {
        $out = [];
        foreach ((array) $this->fields as $row) {
            if (is_array($row) && isset($row['growth'], $row['field_id'])) {
                $out[] = ['growth' => (string) $row['growth'], 'field_id' => (int) $row['field_id'], 'direction' => ($row['direction'] ?? 'out') === 'both' ? 'both' : 'out'];
            }
        }

        return $out;
    }

    /** El campo de Base emparejado con un dato de Growth, o null. */
    public function fieldFor(string $growth): ?int
    {
        foreach ($this->mapping() as $row) {
            if ($row['growth'] === $growth) {
                return $row['field_id'];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function meta(int $fieldId): array
    {
        $meta = $this->field_meta['f'.$fieldId] ?? [];

        return is_array($meta) ? $meta : [];
    }

    /** El enlace a la lista en Base (`/lists/{slug}/records`), o null si no se sabe su slug. */
    public function listUrl(?string $baseUrl): ?string
    {
        return $baseUrl !== null && $this->list_slug !== null && $this->list_slug !== '' ? rtrim($baseUrl, '/').'/lists/'.rawurlencode($this->list_slug).'/records' : null;
    }

    public function option(string $key): mixed
    {
        return $this->options[$key] ?? null;
    }

    /** ¿Algo vuelve de Base? (un campo de ida y vuelta o crear desde Base). */
    public function needsInbound(): bool
    {
        if ($this->create_from_base) {
            return true;
        }
        foreach ($this->mapping() as $row) {
            if ($row['direction'] === 'both') {
                return true;
            }
        }

        return false;
    }
}
