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
 * (una persona tomó el chat) o `canceled` (el chat se cerró, la IA se apagó ahí o el cliente cambió de idea). `outcome` dice qué pasó
 * con la respuesta: null (el cliente todavía no la sabe), `doing` (la autorizaron y se está haciendo), `told` (la dio la IA), `team`
 * (la tiene que dar una persona) o `closed` (ya no hace falta).
 *
 * `kind = approval` (0.90.0, docs/diseno/conexiones-abiertas.md §5): no pregunta un dato, pide permiso para hacer algo. `question` es
 * lo que quiere hacer en palabras, `proposal` los datos con los que se hace (`Support\ProposedAction`) y `answer` cómo quedó.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string|null $contact_id
 * @property string|null $turn_id
 * @property string $kind question | approval
 * @property string $question
 * @property string|null $context
 * @property list<string>|null $options
 * @property array<string, mixed>|null $proposal lo que quiere hacer (`Support\ProposedAction`)
 * @property bool $reusable
 * @property string $status pending | answered | expired | taken | canceled
 * @property Carbon|null $due_at
 * @property string|null $answer
 * @property string|null $answered_by
 * @property Carbon|null $answered_at
 * @property string|null $run_id la ejecución (`AgentActionRun`), desde que alguien la autoriza
 * @property string|null $outcome doing | told | team | closed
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

    protected $fillable = ['workspace_id', 'conversation_id', 'contact_id', 'turn_id', 'kind', 'question', 'context', 'options', 'proposal', 'reusable', 'status', 'due_at', 'answer',
        'answered_by', 'answered_at', 'run_id', 'outcome', 'outcome_reason', 'reply_turn_id', 'learned', 'learned_id'];

    protected $hidden = ['question', 'context', 'options', 'proposal', 'answer'];

    /** @var array<string, mixed> */
    protected $attributes = ['kind' => 'question'];

    protected function casts(): array
    {
        return [
            'question' => 'encrypted',
            'context' => 'encrypted',
            'options' => 'encrypted:array',
            'proposal' => 'encrypted:array',
            'reusable' => 'boolean',
            'due_at' => 'datetime',
            'answer' => 'encrypted',
            'answered_at' => 'datetime',
        ];
    }

    /** ¿Pide permiso para hacer algo (0.90.0)? */
    public function isApproval(): bool
    {
        return $this->kind === 'approval';
    }

    /** Lo que decidió una persona: `allowed`, `denied` o null si todavía nadie. */
    public function decision(): ?string
    {
        $decision = $this->proposal['decision'] ?? null;

        return $this->isApproval() && in_array($decision, ['allowed', 'denied'], true) ? $decision : null;
    }

    /** De qué se habla: la pregunta o lo que quiere hacer, con los datos que haya cambiado quien lo autorizó. */
    public function subject(): string
    {
        $final = $this->proposal['final'] ?? null;

        return $this->isApproval() && is_string($final) && $final !== '' ? $final : $this->question;
    }

    /** El enlace que dejó lo que se hizo (un cobro, un pedido con descuento): el cliente lo tiene que recibir. */
    public function link(): ?string
    {
        $link = $this->proposal['result']['link'] ?? null;

        return $this->decision() === 'allowed' && is_string($link) && $link !== '' ? $link : null;
    }
}
