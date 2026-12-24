<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una acción que corre dentro de un chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7.3 y §8.6): agendar una cita o
 * pedir datos. Mientras corre, `active_conversation_id` es el chat (único en la base: una acción viva por chat) y el chat
 * queda con `ai_hold = task`; al terminar se vacía. `prior` guarda cómo estaba la IA para devolverla igual.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $contact_id
 * @property string|null $active_conversation_id
 * @property string $kind booking | questions
 * @property string $status running | done | stopped | expired | failed
 * @property string|null $end_reason booked | held | answered | team_stopped | team_wrote | taken | asked_person | upset | not_now | other_topic | not_understood | chat_closed | opt_out | merged | no_answer | too_long | send_failed | channel_down
 * @property string $step en qué paso va
 * @property array<string, mixed>|null $data lo que lleva la acción (cifrado): servicio, horarios ofrecidos, respuestas
 * @property array<string, mixed>|null $summary cómo terminó, para la nota y la barra del chat (cifrado)
 * @property string|null $question_set_id
 * @property string|null $booking_id la hora apartada o la cita que dejó
 * @property string $after team | ai quién sigue al terminar
 * @property array{ai_mode: string, ai_hold: string|null, ai_resume_at: string|null}|null $prior
 * @property int $prompts
 * @property int $misses
 * @property string|null $last_inbound_id
 * @property string|null $started_by
 * @property string|null $ended_by
 * @property CarbonInterface|null $last_prompt_at
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $ended_at
 * @property CarbonInterface|null $created_at
 */
class ChatTask extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ctk';

    public const KINDS = ['booking', 'questions'];

    public const STATUSES = ['running', 'done', 'stopped', 'expired', 'failed'];

    /** Con qué motivo puede terminar cada estado (§7.3). */
    public const END_REASONS = [
        'done' => ['booked', 'held', 'answered'],
        'stopped' => ['team_stopped', 'team_wrote', 'taken', 'asked_person', 'upset', 'not_now', 'other_topic', 'not_understood', 'chat_closed', 'opt_out', 'merged', 'other_assistant'],
        'expired' => ['no_answer', 'too_long'],
        'failed' => ['send_failed', 'channel_down'],
    ];

    protected $fillable = ['workspace_id', 'conversation_id', 'contact_id', 'active_conversation_id', 'kind', 'status', 'end_reason', 'step', 'data', 'summary',
        'question_set_id', 'booking_id', 'after', 'prior', 'prompts', 'misses', 'last_inbound_id', 'started_by', 'ended_by', 'last_prompt_at', 'expires_at', 'ended_at'];

    protected $hidden = ['data', 'summary'];

    protected function casts(): array
    {
        return ['data' => 'encrypted:array', 'summary' => 'encrypted:array', 'prior' => 'array', 'prompts' => 'integer', 'misses' => 'integer',
            'last_prompt_at' => 'datetime', 'expires_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function isRunning(): bool
    {
        return $this->status === 'running';
    }
}
