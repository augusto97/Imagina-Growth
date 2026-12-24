<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Lo que el agente le preguntó al equipo sin soltar el chat (0.87.0, docs/diseno/agente-pregunta-equipo.md §2). No es
 * `AgentQuestion`: esa es para el dueño y no espera nada; esta tiene a un cliente esperando.
 *
 * `status`: `pending` (espera a alguien), `answered`, `expired` (nadie contestó a tiempo: el chat pasó a una persona), `taken`
 * (una persona tomó el chat) o `canceled` (el chat se cerró o la IA se apagó ahí). `outcome` dice qué pasó con la respuesta:
 * null (el cliente todavía no la sabe), `told` (la dio la IA), `team` (la tiene que dar una persona) o `closed` (ya no hace falta).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string|null $contact_id
 * @property string|null $turn_id
 * @property string $question
 * @property string|null $context
 * @property list<string>|null $options
 * @property bool $reusable
 * @property string $status pending | answered | expired | taken | canceled
 * @property Carbon|null $due_at
 * @property string|null $answer
 * @property string|null $answered_by
 * @property Carbon|null $answered_at
 * @property string|null $outcome told | team | closed
 * @property string|null $outcome_reason window | ai | channel | taken
 * @property string|null $reply_turn_id
 * @property string|null $learned saved | proposed
 * @property string|null $learned_id
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 */
class TeamQuestion extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'atq';

    /** La pregunta se contesta en una línea: ni ella ni lo que la explica son un texto largo. */
    public const QUESTION_MAX = 200;

    public const CONTEXT_MAX = 300;

    public const OPTIONS_MAX = 3;

    public const OPTION_MAX = 60;

    public const ANSWER_MAX = 1000;

    protected $table = 'ai_team_questions';

    protected $fillable = ['workspace_id', 'conversation_id', 'contact_id', 'turn_id', 'question', 'context', 'options', 'reusable', 'status', 'due_at', 'answer',
        'answered_by', 'answered_at', 'outcome', 'outcome_reason', 'reply_turn_id', 'learned', 'learned_id'];

    protected $hidden = ['question', 'context', 'options', 'answer'];

    protected function casts(): array
    {
        return [
            'question' => 'encrypted',
            'context' => 'encrypted',
            'options' => 'encrypted:array',
            'reusable' => 'boolean',
            'due_at' => 'datetime',
            'answer' => 'encrypted',
            'answered_at' => 'datetime',
        ];
    }
}
