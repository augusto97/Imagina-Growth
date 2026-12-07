<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Un agente con una función además del principal (0.23.0, docs/diseno/varios-agentes.md, inteligencia.md §6.18):
 * ventas, soporte, cobranza, citas o uno propio. La configuración del principal (`AgentSettings`) sigue siendo la del
 * negocio; el agente solo guarda lo que personaliza (`OWN_FIELDS`, null = usa lo del principal) y cómo pasa el chat.
 *
 * Borrador y publicar (como `AgentProcedure`, 0.17.0): la fila es el borrador y `published` la foto que usan los chats
 * (`snapshot()`); un agente nuevo tiene `published = null` y no atiende hasta publicar. Borrar marca `pending_delete` y
 * desaparece al publicar. `status` (activo o en pausa) y `position` se cambian al instante, fuera del borrador.
 *
 * La mezcla con el principal **solo** la arma `AgentConfig::forAgent`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $key ^[a-z0-9_]{2,32}$, nunca `main`
 * @property string $name
 * @property string $role sales | support | collections | booking | custom
 * @property string|null $avatar
 * @property string|null $description
 * @property string|null $persona_name
 * @property array<string, mixed>|null $personality
 * @property string|null $scope
 * @property list<array<string, mixed>>|null $instruction_sections
 * @property array<string, bool>|null $skills
 * @property list<string>|null $actions claves de acciones propias; null = todas las activas
 * @property array<string, mixed>|null $discount_rules
 * @property array<string, mixed>|null $follow_up
 * @property int|null $max_steps
 * @property list<string>|null $handoff_assignees ids internos de usuarios
 * @property array<string, mixed>|null $transfer {enabled, to, when}
 * @property string $status active | paused
 * @property int $position
 * @property array<string, mixed>|null $published
 * @property bool $pending_delete
 * @property string|null $created_by
 * @property string|null $updated_by
 */
class AgentProfile extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'agp';

    /** La clave del principal en la API, los eventos y `payload.ai_agent`. */
    public const MAIN = 'main';

    public const KEY = '/^[a-z0-9_]{2,32}$/';

    public const ROLES = ['sales', 'support', 'collections', 'booking', 'custom'];

    public const STATUSES = ['active', 'paused'];

    public const NAME_MAX = 40;

    public const DESCRIPTION_MAX = 300;

    public const WHEN_MAX = 300;

    public const ASSIGNEES_MAX = 10;

    /** Claves en una lista de agentes (procedimientos, a quién pasa): los de más el techo de `igr-ai.agents.max` y el principal. */
    public const MAX_KEYS = 21;

    /** Lo que el agente puede personalizar: null = usa lo del principal. */
    public const OWN_FIELDS = ['persona_name', 'personality', 'scope', 'instruction_sections', 'skills', 'actions', 'discount_rules', 'follow_up', 'max_steps'];

    /** Lo que entra en la foto publicada (lo del borrador). */
    public const SNAPSHOT_FIELDS = ['key', 'name', 'role', 'avatar', 'description', ...self::OWN_FIELDS, 'handoff_assignees', 'transfer'];

    protected $table = 'ai_agents';

    protected $fillable = ['workspace_id', 'key', 'name', 'role', 'avatar', 'description', 'persona_name', 'personality', 'scope', 'instruction_sections', 'skills',
        'actions', 'discount_rules', 'follow_up', 'max_steps', 'handoff_assignees', 'transfer', 'status', 'position', 'published', 'pending_delete', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return [
            'personality' => 'array', 'instruction_sections' => 'array', 'skills' => 'array', 'actions' => 'array', 'discount_rules' => 'array',
            'follow_up' => 'array', 'max_steps' => 'integer', 'handoff_assignees' => 'array', 'transfer' => 'array', 'position' => 'integer',
            'published' => 'array', 'pending_delete' => 'boolean',
        ];
    }

    /**
     * Los agentes publicados (en pausa también: el estado es de ahora), como los ve un chat, en su orden.
     *
     * @return list<self>
     */
    public static function publishedFor(string $workspaceId): array
    {
        return array_values(array_filter(array_map(fn (self $a) => $a->asPublished(), self::query()->where('workspace_id', $workspaceId)
            ->whereNotNull('published')->orderBy('position')->orderBy('created_at')->get()->all())));
    }

    /**
     * Los agentes del borrador (los nuevos sin publicar incluidos; sin los que se borran al publicar), en su orden.
     *
     * @return list<self>
     */
    public static function draftFor(string $workspaceId): array
    {
        return array_values(self::query()->where('workspace_id', $workspaceId)->where('pending_delete', false)
            ->orderBy('position')->orderBy('created_at')->get()->all());
    }

    /** Una copia sin guardar con lo publicado (null si nunca se publicó). Nunca llames `save()` sobre ella. */
    public function asPublished(): ?self
    {
        if (! is_array($this->published)) {
            return null;
        }
        $copy = clone $this;
        // Lo que se borra al publicar sigue atendiendo hasta publicar: la copia no lo marca.
        $copy->forceFill(self::fieldsFrom($this->published) + ['key' => $this->key, 'pending_delete' => false]);

        return $copy;
    }

    /**
     * Los campos de una foto, como se guardan en la fila.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    public static function fieldsFrom(array $p): array
    {
        $out = [];
        foreach (self::SNAPSHOT_FIELDS as $field) {
            if (array_key_exists($field, $p)) {
                $out[$field] = $p[$field];
            }
        }
        if (isset($out['role']) && ! in_array($out['role'], self::ROLES, true)) {
            $out['role'] = 'custom';
        }

        return $out;
    }

    /**
     * Lo que dice el agente, sin estado ni orden: lo que publica el borrador y lo que versiona `AgentConfig::snapshot`.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $out = [];
        foreach (self::SNAPSHOT_FIELDS as $field) {
            $out[$field] = $this->getAttribute($field);
        }
        $out['transfer'] = $this->transferRules();
        $out['handoff_assignees'] = array_values(array_map('strval', (array) ($this->handoff_assignees ?? [])));

        return $out;
    }

    /** ¿El borrador es distinto de lo publicado (nuevo, cambiado o por borrar)? */
    public function hasPendingChange(): bool
    {
        return $this->pending_delete || ! is_array($this->published) || $this->published != $this->snapshot();
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && ! $this->pending_delete;
    }

    /**
     * Pasar a otro agente (por defecto encendido, a todos y sin «cuándo»).
     *
     * @return array{enabled: bool, to: list<string>|null, when: string|null}
     */
    public function transferRules(): array
    {
        return self::normalizeTransfer($this->transfer);
    }

    /**
     * @return array{enabled: bool, to: list<string>|null, when: string|null}
     */
    public static function normalizeTransfer(mixed $value): array
    {
        $t = is_array($value) ? $value : [];
        $to = $t['to'] ?? null;
        $to = is_array($to) ? array_values(array_unique(array_filter(array_map('strval', $to), fn (string $k) => $k === self::MAIN || preg_match(self::KEY, $k) === 1))) : null;
        $when = trim((string) ($t['when'] ?? ''));

        return ['enabled' => ! array_key_exists('enabled', $t) || (bool) $t['enabled'], 'to' => $to,
            'when' => $when !== '' ? mb_substr($when, 0, self::WHEN_MAX) : null];
    }

    /** ¿Este agente puede pasarle el chat a `$key`? */
    public function canTransferTo(string $key): bool
    {
        $rules = $this->transferRules();

        return $rules['enabled'] && $key !== $this->key && ($rules['to'] === null || in_array($key, $rules['to'], true));
    }

    /** @return array{key: string, name: string, avatar: string|null} */
    public function brief(): array
    {
        return ['key' => $this->key, 'name' => $this->name, 'avatar' => $this->avatar];
    }
}
