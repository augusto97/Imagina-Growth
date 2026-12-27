<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Conversación de WhatsApp de un contacto con un número (la bandeja llega en la
 * Fase 4). En la Fase 2 sirve para la ventana de 24 h: cada mensaje entrante la
 * abre por 24 horas más.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $channel_account_id
 * @property string $thread_key el hilo de un correo (0.96.0, `Email\Mailbox\MailThread`); vacío en los demás canales, que tienen un solo chat por persona
 * @property string|null $subject el asunto con el que empezó, en el correo (cifrado)
 * @property string $status
 * @property CarbonInterface|null $window_expires_at
 * @property CarbonInterface|null $ad_entry_at
 * @property CarbonInterface|null $ad_free_until
 * @property CarbonInterface|null $last_inbound_at
 * @property CarbonInterface|null $last_outbound_at
 * @property string|null $assignee_id
 * @property string|null $team_id el equipo del chat (0.39.0, `inbox_teams`): sin dueño, el chat queda en la cola de ese equipo
 * @property list<string>|null $labels
 * @property string $ai_mode off | assist | auto: lo que hace la IA en este chat ahora
 * @property string|null $ai_hold por qué no sigue los ajustes del agente (0.8.0): person | team | handoff | review (0.22.0) | task (0.79.0); null: los sigue.
 *                                Con `handoff` y `ai_mode = auto` (0.24.1), la IA lo pasó por una falla suya y sigue respondiendo
 *                                Con `task`, corre una acción que inició un asesor (`Inbox\Models\ChatTask`): la IA espera a que termine
 * @property string|null $ai_review_turn_id el turno del agente que espera la revisión de una persona (0.22.0, con `ai_hold = review`)
 * @property CarbonInterface|null $ai_resume_at con `ai_hold = team`: desde cuándo la IA puede volver (null: al cerrar el chat)
 * @property int $unread_count
 * @property CarbonInterface|null $last_message_at
 * @property CarbonInterface|null $resolved_at
 * @property int|null $first_response_seconds
 * @property string|null $intent
 * @property string|null $handoff_reason
 * @property string|null $handoff_summary lo que la IA le dejó al equipo al pasarle el chat (cifrado, 0.8.0)
 * @property CarbonInterface|null $opened_at
 * @property CarbonInterface|null $awaiting_since
 * @property CarbonInterface|null $person_since con `ai_hold = handoff`: desde cuándo espera a una persona, aunque la IA le siga
 *                                              contestando (0.88.0). Fuera de un traspaso no dice nada: se lee con `WaitingChats::clock`
 * @property CarbonInterface|null $answered_at cuándo le contestó de verdad una persona o el agente (0.93.0): lo que sale solo (la bienvenida, «¿Sigues
 *                                             ahí?», una automatización) mueve `last_outbound_at` y no esta. Desde ahí el cliente «no ha vuelto a escribir»
 * @property CarbonInterface|null $pending_since con `status = pending`: desde cuándo está en espera (0.93.0)
 * @property float|null $intent_confidence confianza de la intención con contexto (ClassifyInboundMessage, lote 0.4.2)
 * @property CarbonInterface|null $purchase_intent_at último mensaje con intención de compra clara (0.50.0, LostSales)
 * @property CarbonInterface|null $lead_suggested_at chat por confirmar como lead («Crear leads de los chats» en sugerir)
 * @property string|null $ai_agent_id el agente que atiende el chat (0.23.0, `ai_agents.id`; null = el principal)
 * @property array{from: string, to: string, reason: string, summary: string, at: string, message: string|null}|null $ai_transfer el último traspaso entre agentes (cifrado; se borra al cerrar)
 * @property CarbonInterface|null $ai_routed_at cuándo se decidió el agente del ciclo (0.23.0: antes de `opened_at` = falta decidir)
 * @property CarbonInterface|null $response_late_at cuándo se pasó del tiempo máximo de respuesta (0.47.0, `WatchResponseTime`):
 *                                                  cuenta mientras sea igual o posterior a `WaitingChats::clock`
 * @property CarbonInterface|null $idle_reminded_at cuándo se le preguntó «¿Sigues ahí?» (0.47.0, `CloseIdleChats`)
 * @property CarbonInterface|null $blocked_at desde cuándo está bloqueado (0.80.0, `ChatBlock`); null = no lo está
 * @property string|null $blocked_by quién lo bloqueó
 * @property string|null $blocked_scope hasta dónde llega el bloqueo: provider | window | here | failed
 * @property string|null $outcome cómo terminó la última vez que se cerró (0.88.0): una clave de `Inbox\Outcomes\CloseOutcomes`. Lo escribe solo
 *                                `UpdateConversation`, al cerrar o al corregirlo, y se conserva si el chat se vuelve a abrir
 * @property CarbonInterface|null $outcome_at cuándo fue ese cierre; null = nunca se ha cerrado contando su resultado
 * @property string|null $outcome_by quién lo cerró: una persona, `ai`, `system` (la inactividad) o `flow` (una automatización, 0.93.0)
 * @property CarbonInterface|null $other_assistant_at la última vez que se supo que otro asistente tiene el chat en Meta (0.87.0);
 *                                                    vence: se pregunta con `OtherAssistant::holds`
 */
class Conversation extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cnv';

    protected $fillable = ['workspace_id', 'contact_id', 'channel_account_id', 'thread_key', 'subject', 'status', 'assignee_id', 'team_id', 'labels', 'ai_mode', 'ai_hold', 'ai_resume_at', 'ai_review_turn_id', 'window_expires_at', 'last_inbound_at', 'last_outbound_at', 'first_response_seconds',
        'unread_count', 'last_message_at', 'resolved_at', 'intent', 'intent_confidence', 'purchase_intent_at', 'lead_suggested_at', 'handoff_reason', 'handoff_summary', 'opened_at', 'awaiting_since', 'person_since', 'answered_at', 'pending_since',
        'ai_agent_id', 'ai_transfer', 'ai_routed_at', 'ad_entry_at', 'ad_free_until'];

    protected $hidden = ['handoff_summary', 'ai_transfer', 'subject'];

    protected function casts(): array
    {
        return [
            'labels' => 'array',
            'window_expires_at' => 'datetime',
            'ad_entry_at' => 'datetime',
            'ad_free_until' => 'datetime',
            'last_inbound_at' => 'datetime',
            'last_outbound_at' => 'datetime',
            'last_message_at' => 'datetime',
            'resolved_at' => 'datetime',
            'opened_at' => 'datetime',
            'awaiting_since' => 'datetime',
            'person_since' => 'datetime',
            'answered_at' => 'datetime',
            'pending_since' => 'datetime',
            'ai_resume_at' => 'datetime',
            'subject' => 'encrypted',
            'handoff_summary' => 'encrypted',
            'ai_transfer' => 'encrypted:array',
            'ai_routed_at' => 'datetime',
            'response_late_at' => 'datetime',
            'idle_reminded_at' => 'datetime',
            'blocked_at' => 'datetime',
            'other_assistant_at' => 'datetime',
            'outcome_at' => 'datetime',
            'lead_suggested_at' => 'datetime',
            'intent_confidence' => 'float',
            'purchase_intent_at' => 'datetime',
            'unread_count' => 'integer',
            'first_response_seconds' => 'integer',
        ];
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    /** ¿Es un hilo de correo? Son los únicos con `thread_key` (0.96.0). */
    public function isMail(): bool
    {
        return (string) $this->thread_key !== '';
    }
}
