<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una publicación de la configuración del agente (0.17.0, inteligencia.md §6.14): la foto completa de lo que quedó
 * publicado (`AgentConfig::snapshot()`: instrucciones por secciones, procedimientos, la ficha y «Cómo atiende»), quién y
 * cuándo, y la lista de lo que cambió. La número 0 es la foto de antes de la primera publicación (para poder volver).
 * La 0.18.0 arma con esto el historial, «Volver a esta versión» y las simulaciones.
 *
 * @property string $id
 * @property string $workspace_id
 * @property int $number
 * @property array<string, mixed> $snapshot
 * @property list<array<string, mixed>>|null $changes
 * @property string|null $published_by
 * @property string $source publish | restore | undo (0.18.0: de dónde salió) | switch (0.90.0: algo que se prendió o apagó en el momento)
 * @property int|null $restored_from el número de la versión a la que se volvió
 * @property Carbon $published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentVersion extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'agv';

    protected $table = 'ai_agent_versions';

    protected $fillable = ['workspace_id', 'number', 'snapshot', 'changes', 'published_by', 'published_at', 'source', 'restored_from'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'snapshot' => 'encrypted:array', 'changes' => 'array', 'published_at' => 'datetime', 'restored_from' => 'integer'];
    }

    /** La última publicada del espacio de trabajo, o null si nunca se publicó. */
    public static function latestFor(string $workspaceId): ?self
    {
        return self::query()->where('workspace_id', $workspaceId)->orderByDesc('number')->first();
    }
}
