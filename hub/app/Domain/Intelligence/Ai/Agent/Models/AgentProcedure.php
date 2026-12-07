<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un procedimiento del agente con IA (0.17.0, inteligencia.md §6.14): lo que hace el equipo en una situación concreta
 * (devoluciones, cambio de talla, contraentrega, agendar, cotizar…). El system lleva solo el índice (nombre, cuándo
 * aplica y su condición en palabras); el detalle lo abre el agente con `open_procedure` cuando la conversación encaja
 * (divulgación progresiva: no paga tokens por lo que no usa).
 *
 * - `key`: el nombre corto que usa la herramienta (único por espacio de trabajo, `KEY`).
 * - Se escribe como «Cuando… / Haz… / Cuidado con…»: `trigger` (cuándo aplica, en palabras del dueño), `steps` (los
 *   pasos), `cautions` (lo que no debe hacer o prometer) y `handoff` (cuándo pasar el chat a una persona).
 * - `tools`: herramientas del agente que usa (se mencionan al abrirlo, solo las que el agente tiene en el turno).
 * - `conditions`: la misma forma que las secciones de las instrucciones (`AgentConditions`).
 * - `status`: `active` (el agente lo usa) u `off` (apagado; una plantilla con algo por completar entre [corchetes]).
 * - `origin`: `own` (lo escribió el dueño), `template` (de una plantilla de su tipo de negocio) o `ai` (lo propuso la IA
 *   desde sus chats; llega apagado con `reviewed = false` a «Por revisar» y nunca se activa solo).
 * - `uses_count` y `last_used_at`: cuántas veces lo abrió un chat real (nunca la prueba del panel).
 *
 * Borrador y publicar (0.17.0, `AgentConfig`): las columnas son el borrador que edita el estudio; el agente lee
 * `published` (lo de `snapshot()` al publicar; null: nunca publicado). `pending_delete`: se borra al publicar. Su
 * contenido (`snapshot()`) es serializable: lo versiona `AgentVersion`.
 *
 * Varios agentes (0.23.0): `agents` dice para qué agentes es (claves, `main` para el principal); null = para todos, como
 * hasta hoy. Una lista vacía se guarda como null. La foto publicada lleva `agents` solo si no es null, así las fotos de
 * antes no cambian.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $key
 * @property string $name
 * @property string $trigger
 * @property string $steps
 * @property string|null $cautions
 * @property string|null $handoff
 * @property list<string>|null $tools
 * @property array<string, mixed>|null $conditions
 * @property list<string>|null $agents para qué agentes es (0.23.0; null = todos)
 * @property string $status
 * @property string $origin
 * @property string|null $template_key
 * @property string|null $example
 * @property int $position
 * @property int $uses_count
 * @property Carbon|null $last_used_at
 * @property bool $reviewed
 * @property array<string, mixed>|null $published
 * @property bool $pending_delete
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentProcedure extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'apr';

    public const STATUSES = ['active', 'off'];

    public const ORIGINS = ['own', 'template', 'ai'];

    public const KEY = '/^[a-z0-9][a-z0-9_]{0,39}$/';

    public const NAME_MAX = 80;

    public const TRIGGER_MAX = 400;

    public const STEPS_MAX = 4000;

    public const CAUTIONS_MAX = 600;

    public const HANDOFF_MAX = 600;

    public const EXAMPLE_MAX = 300;

    /** Lo que se escribe entre corchetes en una plantilla y hay que completar antes de activarla («[días]»). */
    public const PLACEHOLDER = '/\[[^\[\]\n]{1,60}\]/u';

    protected $table = 'ai_agent_procedures';

    protected $fillable = ['workspace_id', 'key', 'name', 'trigger', 'steps', 'cautions', 'handoff', 'tools', 'conditions', 'agents', 'status', 'origin', 'template_key',
        'example', 'position', 'uses_count', 'last_used_at', 'reviewed', 'published', 'pending_delete', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return [
            'tools' => 'array', 'conditions' => 'array', 'agents' => 'array', 'position' => 'integer', 'uses_count' => 'integer',
            'last_used_at' => 'datetime', 'reviewed' => 'boolean', 'published' => 'array', 'pending_delete' => 'boolean',
        ];
    }

    /**
     * Los activos **publicados**, en su orden: lo que ve el agente en un chat real. Cada uno con el contenido publicado
     * (`asPublished`), no el borrador del estudio.
     *
     * @return list<self>
     */
    public static function activeFor(string $workspaceId): array
    {
        return array_values(array_filter(array_map(fn (self $p) => $p->asPublished(), self::query()->where('workspace_id', $workspaceId)
            ->whereNotNull('published')->orderBy('position')->orderBy('created_at')->get()->all()),
            fn (?self $p) => $p !== null && $p->status === 'active'));
    }

    /**
     * Los activos del **borrador**, en su orden: lo que vería el agente si se publicara (la prueba del estudio). Sin los
     * que se borran al publicar ni las propuestas de la IA que esperan en «Por revisar».
     *
     * @return list<self>
     */
    public static function activeDraftFor(string $workspaceId): array
    {
        return array_values(self::query()->where('workspace_id', $workspaceId)->where('status', 'active')->where('pending_delete', false)
            ->where('reviewed', true)->orderBy('position')->orderBy('created_at')->get()->all());
    }

    /**
     * El procedimiento con el contenido publicado (sin guardar: es para leerlo), o null si nunca se publicó.
     */
    public function asPublished(): ?self
    {
        if (! is_array($this->published)) {
            return null;
        }
        $copy = clone $this;
        $p = $this->published;
        $copy->forceFill([
            'key' => (string) ($p['key'] ?? $this->key), 'name' => (string) ($p['name'] ?? $this->name), 'trigger' => (string) ($p['trigger'] ?? ''),
            'steps' => (string) ($p['steps'] ?? ''), 'cautions' => ($p['cautions'] ?? '') !== '' ? (string) $p['cautions'] : null,
            'handoff' => ($p['handoff'] ?? '') !== '' ? (string) $p['handoff'] : null, 'tools' => array_values(array_map('strval', (array) ($p['tools'] ?? []))),
            'conditions' => AgentConditions::isAlways((array) ($p['conditions'] ?? [])) ? null : AgentConditions::normalize($p['conditions'] ?? []),
            'status' => in_array($p['status'] ?? null, self::STATUSES, true) ? (string) $p['status'] : 'off',
            'agents' => self::normalizeAgents($p['agents'] ?? null),
        ]);

        return $copy;
    }

    /** ¿El borrador del estudio es distinto de lo publicado (nuevo, cambiado o por borrar)? Las propuestas de la IA sin revisar no cuentan. */
    public function hasPendingChange(): bool
    {
        if (! $this->reviewed) {
            return false;
        }

        return $this->pending_delete || ! is_array($this->published) || $this->published != $this->snapshot();
    }

    /**
     * Lo que dice el procedimiento, sin contadores ni fechas: lo que lee el agente, la huella para ordenar lo que sabe y
     * lo que versiona la 0.18.0.
     *
     * @return array{key: string, name: string, trigger: string, steps: string, cautions: string, handoff: string, tools: list<string>, conditions: array{hours: string, channels: list<string>, customer: string, source: string}, status: string, agents?: list<string>}
     */
    public function snapshot(): array
    {
        $out = [
            'key' => $this->key, 'name' => $this->name, 'trigger' => $this->trigger, 'steps' => $this->steps,
            'cautions' => (string) ($this->cautions ?? ''), 'handoff' => (string) ($this->handoff ?? ''), 'tools' => array_values(array_map('strval', (array) ($this->tools ?? []))),
            'conditions' => AgentConditions::normalize($this->conditions), 'status' => $this->status,
        ];
        // Para qué agentes es (0.23.0): solo si no es para todos, así la foto de los de antes queda igual.
        $agents = self::normalizeAgents($this->agents);
        if ($agents !== null) {
            $out['agents'] = $agents;
        }

        return $out;
    }

    /**
     * Para qué agentes es: claves válidas (`main` para el principal) sin repetir; null o vacío = para todos.
     *
     * @return list<string>|null
     */
    public static function normalizeAgents(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $keys = array_values(array_unique(array_filter(array_map('strval', $value),
            fn (string $k) => $k === AgentProfile::MAIN || preg_match(AgentProfile::KEY, $k) === 1)));

        return $keys === [] ? null : array_slice($keys, 0, AgentProfile::MAX_KEYS);
    }

    /** ¿Lo usa el agente `$key` (`main` para el principal)? */
    public function appliesTo(string $key): bool
    {
        $agents = self::normalizeAgents($this->agents);

        return $agents === null || in_array($key, $agents, true);
    }

    /**
     * Lo que falta completar de una plantilla («[días]», «[ciudad]»): no se activa con corchetes.
     *
     * @return list<string>
     */
    public function placeholders(): array
    {
        return self::placeholdersIn($this->name.' '.$this->trigger.' '.$this->steps.' '.($this->cautions ?? '').' '.($this->handoff ?? ''));
    }

    /** @return list<string> */
    public static function placeholdersIn(string $text): array
    {
        preg_match_all(self::PLACEHOLDER, $text, $m);

        return array_values(array_unique($m[0]));
    }

    /** El texto entero (para buscar choques con lo que ya sabe y para las cifras). */
    public function fullText(): string
    {
        return trim(implode("\n", array_filter([$this->trigger, $this->steps, (string) ($this->cautions ?? ''), (string) ($this->handoff ?? '')])));
    }
}
