<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un turno del agente de ventas (inteligencia.md §6.7): qué respondió o sugirió,
 * con qué herramientas, la validación de sus cifras y la revisión humana.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $conversation_id
 * @property string|null $inbound_message_id
 * @property string $mode assist | auto
 * @property bool $is_test
 * @property string $status replied | suggested | handoff | blocked | failed | awaiting_approval (0.22.0: espera la revisión de una persona) | transferred (0.23.0: pasó el chat a otro agente sin enviar nada)
 * @property string|null $ai_agent_id el agente que atendió el turno (0.23.0, `ai_agents.id`; null = el principal)
 * @property string|null $handoff_reason
 * @property string|null $friction_id por qué se quedó sin respuesta (0.89.0, «Lo que más te frena»): la pregunta del agente o el servicio sin espacio; con ceros, ya se miró (`FrictionSignals`)
 * @property string|null $reply_message_id
 * @property string|null $cart_id
 * @property string|null $suggestion
 * @property list<array<string, mixed>>|null $tool_calls
 * @property array<string, mixed>|null $validation
 * @property array{items: list<array<string, mixed>>, memory: list<string>, base: array{profile: bool, instructions: bool, rules: int}|null}|null $basis en qué se basó la IA (0.87.0, `ReplyBasis`); null en un mensaje fijo y en los turnos de antes
 * @property string|null $model
 * @property int $tokens_in
 * @property int $tokens_out
 * @property int $tokens_cached tokens leídos de la caché (0.6.0)
 * @property string|null $cost_usd lo que costó la respuesta, con las correcciones (0.6.0)
 * @property int|null $latency_ms
 * @property bool $flagged
 * @property string|null $review_status ok | wrong | needs_fix
 * @property string|null $reviewed_by
 * @property string|null $approval_status revisor (0.22.0): pending | approved | edited | discarded | expired | replaced
 * @property string|null $approval_topic el tema delicado que pidió la revisión (complaint, refund, legal, health o uno propio)
 * @property Carbon|null $approval_due_at cuándo vence la revisión
 * @property string|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $created_at
 */
class AgentTurn extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'agt';

    protected $table = 'ai_agent_turns';

    protected $fillable = [
        'workspace_id', 'conversation_id', 'inbound_message_id', 'mode', 'is_test', 'status', 'handoff_reason', 'reply_message_id', 'cart_id',
        'suggestion', 'tool_calls', 'validation', 'basis', 'model', 'tokens_in', 'tokens_out', 'tokens_cached', 'cost_usd', 'latency_ms', 'flagged', 'review_status', 'reviewed_by',
        'approval_status', 'approval_topic', 'approval_due_at', 'approved_by', 'approved_at', 'ai_agent_id', 'friction_id',
    ];

    protected $hidden = ['suggestion', 'basis'];

    protected function casts(): array
    {
        return [
            'is_test' => 'boolean',
            'suggestion' => 'encrypted',
            'tool_calls' => 'array',
            'validation' => 'array',
            'basis' => 'encrypted:array',
            'flagged' => 'boolean',
            'tokens_in' => 'integer',
            'tokens_out' => 'integer',
            'tokens_cached' => 'integer',
            'latency_ms' => 'integer',
            'approval_due_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }
}
