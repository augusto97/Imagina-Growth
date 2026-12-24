<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * Cómo estaba un chat antes de hacerle algo y cómo quedó (0.88.0, docs/diseno/equipo-en-orden.md §2.2): con las dos cosas, «Deshacer»
 * (`Actions\UndoBulkChats`) lo devuelve a ese punto exacto y reconoce lo que alguien cambió después. Los valores van tal como están en la
 * base (lo cifrado, cifrado): solo se guardan unos minutos en la caché.
 *
 * `COLUMNS` son las que mueven asignar, posponer, cerrar, devolver a la IA y marcar como leído. Un cambio nuevo de
 * `UpdateConversation::status` o de esos otros que escriba otra columna la agrega aquí, o «Deshacer» la deja a medias.
 */
final class ChatSnapshot
{
    public const COLUMNS = ['status', 'assignee_id', 'team_id', 'ai_mode', 'ai_hold', 'ai_resume_at', 'handoff_reason', 'handoff_summary', 'ai_transfer', 'ai_routed_at',
        'unread_count', 'awaiting_since', 'person_since', 'pending_since', 'opened_at', 'resolved_at', 'first_response_seconds', 'outcome', 'outcome_at', 'outcome_by'];

    /** Las que decide una persona: si ahora dicen otra cosa, alguien ya lo cambió. Las demás las mueve el cliente al escribir. */
    public const DECIDED = ['status', 'assignee_id', 'team_id', 'ai_mode', 'ai_hold'];

    /** Al volver a abrirlo empieza otro ciclo (`UpdateConversation::status`): deshacer un cierre también devuelve el de antes. */
    private const CYCLE = ['opened_at', 'resolved_at', 'first_response_seconds', 'ai_routed_at', 'pending_since'];

    /**
     * Lo que un chat tiene ahora, sin pasar por el modelo.
     *
     * @return array<string, int|string|null>
     */
    public static function of(string $conversationId): array
    {
        return (array) DB::table('conversations')->where('id', $conversationId)->first(self::COLUMNS);
    }

    /**
     * Antes de empezar, con el chat bloqueado.
     *
     * @return array{columns: array<string, int|string|null>, labels: list<string>, event: int, snoozes: list<string>}
     */
    public static function before(Conversation $c): array
    {
        return ['columns' => self::of($c->id), 'labels' => array_values((array) $c->labels), 'event' => (int) ConversationEvent::query()->where('conversation_id', $c->id)->max('id'),
            'snoozes' => self::snoozes($c)];
    }

    /**
     * Al terminar, en la misma transacción: lo que hace falta para deshacerlo, o null si el chat quedó igual.
     *
     * @param  array{columns: array<string, int|string|null>, labels: list<string>, event: int, snoozes: list<string>}  $before
     * @param  string|null  $lead  el lead que cambió de etapa
     * @return array<string, mixed>|null
     */
    public static function change(Conversation $c, array $before, ?string $lead = null): ?array
    {
        $after = self::of($c->id);
        $labels = array_values((array) $c->labels);
        $moved = $before['columns']['status'] !== $after['status'];
        $columns = array_values(array_filter(self::COLUMNS, fn (string $k): bool => $before['columns'][$k] !== $after[$k] || ($moved && in_array($k, self::CYCLE, true))));
        $snoozes = self::snoozes($c);
        $change = array_filter([
            'before' => array_intersect_key($before['columns'], array_flip($columns)),
            'after' => array_intersect_key($after, array_flip($columns)),
            'added' => array_values(array_diff($labels, $before['labels'])),
            'removed' => array_values(array_diff($before['labels'], $labels)),
            'snoozed' => array_values(array_diff($snoozes, $before['snoozes'])),
            'replaced' => array_values(array_diff($before['snoozes'], $snoozes)),
            'lead' => $lead,
        ], fn ($v): bool => $v !== [] && $v !== null);
        if ($change === []) {
            return null;
        }
        // Lo que se borra al cerrar (0.16.0 y 0.87.0) lo dice su línea en la historia.
        $events = ConversationEvent::query()->where('conversation_id', $c->id)->where('id', '>', $before['event'])->orderBy('id')->get(['id', 'kind', 'data']);
        $closed = $events->first(fn (ConversationEvent $e): bool => $e->kind === 'status' && ($e->data['to'] ?? null) === 'closed');

        return $change + array_filter(['notes' => $closed->data['ai_notes_cleared'] ?? null, 'questions' => $closed->data['questions_closed'] ?? null])
            + ['event' => (int) ($events->max('id') ?? $before['event'])];
    }

    /** @return list<string> */
    private static function snoozes(Conversation $c): array
    {
        return array_values(InboxReminder::query()->where('conversation_id', $c->id)->where('status', 'pending')->where('snooze', true)->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }
}
