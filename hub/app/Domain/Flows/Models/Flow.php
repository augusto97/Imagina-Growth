<?php

declare(strict_types=1);

namespace App\Domain\Flows\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Automatización (modulos.md M09, hub/CLAUDE.md §7). El disparador, la meta,
 * la reentrada, las exclusiones y el grupo de control son del flujo; el grafo
 * es de cada versión (FlowVersion). `current_version_id` es la versión
 * publicada con la que entran los runs nuevos. En una ya publicada, lo de `DRAFTED` se edita en el borrador
 * (`flow_versions.settings`) y pasa aquí al publicar (0.78.0).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $description
 * @property string $status draft | active | paused | archived
 * @property array<string, mixed> $trigger
 * @property string|null $inbound_secret token aleatorio del webhook de entrada, cifrado (0.67.0; null: el derivado de antes)
 * @property string|null $current_version_id
 * @property string|null $template_key
 * @property array<string, mixed>|null $goal
 * @property array<string, mixed>|null $reentry_policy
 * @property list<string>|null $exclusions IDs internos de flujos excluyentes
 * @property int $holdout_pct
 * @property array<string, mixed>|null $test_recipients {user_ids: list<string>} (sin datos personales)
 * @property array<string, mixed>|null $stats
 * @property string|null $created_by
 * @property CarbonInterface|null $activated_at la primera vez que se encendió
 * @property CarbonInterface|null $resumed_at la última vez que se encendió (0.89.0)
 * @property CarbonInterface|null $waiting_since esperando que Meta apruebe sus textos de WhatsApp para activarse solo (0.28.0)
 * @property string|null $waiting_reason por qué todavía no se activa, en palabras
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class Flow extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'fl';

    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const ARCHIVED = 'archived';

    /** Los ajustes que deciden quién entra y cuándo termina: en una publicada esperan en el borrador hasta publicar. */
    public const DRAFTED = ['trigger', 'goal', 'reentry_policy', 'exclusions'];

    protected $hidden = ['inbound_secret'];

    protected $fillable = [
        'workspace_id', 'name', 'description', 'status', 'trigger', 'current_version_id', 'template_key', 'goal',
        'reentry_policy', 'exclusions', 'holdout_pct', 'test_recipients', 'stats', 'created_by', 'activated_at',
        'resumed_at', 'waiting_since', 'waiting_reason',
    ];

    protected function casts(): array
    {
        return [
            'trigger' => 'array',
            // 0.67.0: el token aleatorio del webhook de entrada después de «Regenerar la URL» (FlowSecrets).
            'inbound_secret' => 'encrypted',
            'goal' => 'array',
            'reentry_policy' => 'array',
            'exclusions' => 'array',
            'test_recipients' => 'array',
            'stats' => 'array',
            'holdout_pct' => 'integer',
            'activated_at' => 'datetime',
            'resumed_at' => 'datetime',
            'waiting_since' => 'datetime',
        ];
    }

    /** @return HasMany<FlowVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(FlowVersion::class)->orderByDesc('version');
    }

    public function currentVersion(): ?FlowVersion
    {
        return $this->current_version_id === null ? null : FlowVersion::query()->find($this->current_version_id);
    }

    /** La versión en edición (sin publicar), si hay. */
    public function draftVersion(): ?FlowVersion
    {
        return FlowVersion::query()->where('flow_id', $this->id)->whereNull('published_at')->orderByDesc('version')->first();
    }

    /**
     * Los ajustes que se están editando: los del borrador sobre los publicados (0.78.0).
     *
     * @return array<string, mixed>
     */
    public function editing(): array
    {
        return array_intersect_key((array) ($this->draftVersion()->settings ?? []), array_flip(self::DRAFTED)) + $this->only(self::DRAFTED);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /** Evento del disparador (los de segmento se traducen a segment.entered/exited). */
    public function triggerEvent(): ?string
    {
        $type = $this->trigger['type'] ?? null;

        return match ($type) {
            'event' => is_string($this->trigger['event'] ?? null) ? $this->trigger['event'] : null,
            'segment' => ($this->trigger['on'] ?? 'entered') === 'exited' ? 'segment.exited' : 'segment.entered',
            default => null,
        };
    }

    /**
     * Lo que tiene que cumplir el evento para que alguien entre: las condiciones del disparador y, si empieza por un grupo, que sea ese.
     *
     * @return list<mixed>
     */
    public function triggerFilters(): array
    {
        $filters = array_values((array) ($this->trigger['filters'] ?? []));
        if (($this->trigger['type'] ?? null) === 'segment') {
            $filters[] = ['prop' => 'segment_id', 'operator' => 'eq', 'value' => (string) ($this->trigger['segment_id'] ?? '')];
        }

        return $filters;
    }

    public function goalEvent(): ?string
    {
        $event = $this->goal['event'] ?? null;

        return is_string($event) && $event !== '' ? $event : null;
    }
}
