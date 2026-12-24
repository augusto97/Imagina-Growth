<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Una conversación de «Entrenar» (0.38.0, inteligencia.md §6.20): una persona del equipo le enseña al agente con IA en
 * un chat. Es de quien la empezó; una persona tiene una abierta a la vez («Nueva conversación» cierra la anterior).
 * Corregir una respuesta desde el chat (0.87.0, `CorrectReply`) también es una conversación, aparte (`IN_CHAT`): no cierra la
 * que la persona tenga abierta en «Entrenar» ni aparece ahí.
 *
 * - `context.kind`: `free` (enseñar lo que quiera), `interview` (el agente pregunta), `turn` (corregir una respuesta:
 *   `turn`, `customer` y `reply` sin datos personales, y `used`, lo que leyó para responder) o `question` (una pregunta de
 *   «Te pregunta»: `question`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id
 * @property string $status open | closed | chat
 * @property array{kind?: string, turn?: string, question?: string, customer?: string, alone?: bool, reply?: string, used?: list<string>}|null $context
 * @property string|null $conversation_id
 * @property Carbon|null $last_message_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentTraining extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ats';

    public const KINDS = ['free', 'interview', 'turn', 'question'];

    /** Se corrige desde el chat (0.87.0): sigue abierta, pero no en «Entrenar». */
    public const IN_CHAT = 'chat';

    protected $table = 'ai_agent_trainings';

    protected $fillable = ['workspace_id', 'user_id', 'status', 'context', 'conversation_id', 'last_message_at'];

    protected function casts(): array
    {
        return ['context' => 'encrypted:array', 'last_message_at' => 'datetime'];
    }

    /** @return HasMany<AgentTrainingMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(AgentTrainingMessage::class, 'training_id');
    }

    public function inChat(): bool
    {
        return $this->status === self::IN_CHAT;
    }

    public function kind(): string
    {
        $kind = (string) ($this->context['kind'] ?? 'free');

        return in_array($kind, self::KINDS, true) ? $kind : 'free';
    }
}
