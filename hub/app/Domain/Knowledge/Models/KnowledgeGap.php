<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una pregunta que el agente no pudo responder con lo que sabe (M11 «Preguntas sin responder»). La pregunta va cifrada
 * y sin correos ni teléfonos; las repetidas se unen por `question_hash` y suman `times`. El dueño la responde (se vuelve
 * una fuente de pregunta y respuesta, `source_id`) o la descarta.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $question
 * @property string $question_hash
 * @property int $times
 * @property Carbon $last_asked_at
 * @property string $status open | answered | dismissed
 * @property string|null $source_id
 * @property Carbon|null $created_at
 */
class KnowledgeGap extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'kng';

    protected $table = 'knowledge_gaps';

    protected $fillable = ['workspace_id', 'question', 'question_hash', 'times', 'last_asked_at', 'status', 'source_id'];

    protected function casts(): array
    {
        return ['question' => 'encrypted', 'times' => 'integer', 'last_asked_at' => 'datetime'];
    }
}
