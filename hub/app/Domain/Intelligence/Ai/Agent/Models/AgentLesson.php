<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Algo que el agente con IA aprendió del equipo (0.12.0, inteligencia.md §6.9): una regla corta («Cuando pregunten por
 * envíos a otra ciudad, ofrece primero la entrega en tienda») que va en sus instrucciones mientras esté `active`.
 *
 * - `kind`: `behavior` (cómo responder) o `fact` (un dato del negocio; con cifras, siempre pide aprobación y sus cifras
 *   cuentan como hechos para `ReplyGuard`).
 * - `status`: `active` (la usa), `pending` (espera que alguien la apruebe) o `dismissed` (descartada: no se vuelve a
 *   aprender igual, por `lesson_hash`).
 * - `source`: `correction` («Corregir y enseñar»), `team_reply` (el equipo respondió en lugar de la IA), `edited` (el
 *   equipo cambió la sugerencia antes de enviarla), `manual`, `question` (el dueño respondió una pregunta del agente, 0.13.0)
 *   o `review` (salió de ordenar lo que sabe, 0.14.0).
 * - `example`: lo que escribió el cliente, lo que dijo la IA y lo que respondió el equipo, cifrado (se borra a los 180
 *   días y con el contacto).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $lesson
 * @property string $kind
 * @property string $status
 * @property string $source
 * @property string|null $turn_id
 * @property string|null $conversation_id
 * @property array{customer?: string, ai?: string, team?: string}|null $example
 * @property string $lesson_hash
 * @property int $times
 * @property string|null $created_by
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentLesson extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'agl';

    public const KINDS = ['behavior', 'fact'];

    public const STATUSES = ['active', 'pending', 'dismissed'];

    public const SOURCES = ['correction', 'team_reply', 'edited', 'manual', 'question', 'review', 'training'];

    /** El largo de una lección: una o dos frases. */
    public const MAX_CHARS = 280;

    protected $table = 'ai_agent_lessons';

    protected $fillable = ['workspace_id', 'lesson', 'kind', 'status', 'source', 'turn_id', 'conversation_id', 'example', 'lesson_hash', 'times',
        'created_by', 'reviewed_by', 'reviewed_at'];

    protected function casts(): array
    {
        return ['example' => 'encrypted:array', 'times' => 'integer', 'reviewed_at' => 'datetime'];
    }
}
