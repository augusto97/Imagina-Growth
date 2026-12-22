<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Las preguntas que arma el equipo para «Pedir datos» en un chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §3.4).
 * `shortcut` es el atajo después de `/`, único en el negocio.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $shortcut
 * @property string|null $intro
 * @property string|null $outro
 * @property list<array{id: string, text: string, type: string, options: list<string>, optional: bool, field: string|null}> $questions
 * @property bool $active
 * @property string|null $created_by
 */
class ChatQuestionSet extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'qs';

    /** Texto, número, fecha, una opción de una lista, sí o no, y correo. */
    public const QUESTION_TYPES = ['text', 'number', 'date', 'choice', 'yes_no', 'email'];

    protected $fillable = ['workspace_id', 'name', 'shortcut', 'intro', 'outro', 'questions', 'active', 'created_by'];

    protected function casts(): array
    {
        return ['questions' => 'array', 'active' => 'boolean'];
    }
}
