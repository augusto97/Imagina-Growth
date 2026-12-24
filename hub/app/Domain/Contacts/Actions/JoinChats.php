<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Contacts\Support\ContactTables;
use App\Domain\Flows\Watches\MovedChat;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Tasks\ChatTasks;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Junta dos chats de la misma persona en uno: queda el de actividad más reciente, con los mensajes, notas y demás de los dos
 * (`ContactTables::CHATS`). Lo usan las uniones de perfiles (`MoveContactData`, 0.75.0) y la de un número que se había
 * partido en dos cuentas (`JoinSplitAccounts`, 0.77.0). Va dentro de la transacción de quien lo llama, con los dos bloqueados.
 */
final class JoinChats
{
    private const CHUNK = 500;

    /**
     * @param  array<string, mixed>  $set  lo que cambia en el que queda (de quién es, por dónde escribe)
     * @return array{kept: string, kept_contact: string, dropped: array<string, mixed>, children: array<string, list<string>>} la constancia, para deshacerlo
     */
    public static function handle(string $workspaceId, stdClass $chat, stdClass $other, array $set): array
    {
        $at = fn (stdClass $c): string => max((string) $c->last_message_at, (string) $c->last_inbound_at) ?: (string) $c->created_at;
        [$keep, $drop] = $at($chat) > $at($other) ? [$chat, $other] : [$other, $chat];
        $drop = self::endTask($workspaceId, $drop);
        $children = [];
        foreach (ContactTables::CHATS as $table => $column) {
            $ids = DB::table($table)->where('workspace_id', $workspaceId)->where($column, $drop->id)->pluck('id')->map(fn ($v) => (string) $v)->all();
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                DB::table($table)->whereIn('id', $chunk)->update([$column => $keep->id]);
            }
            if ($ids !== []) {
                $children[$table] = array_values($ids);
            }
        }
        $prefix = Conversation::ID_PREFIX.'_';
        // Los avisos del centro de avisos abren el chat que queda.
        foreach (DB::table('notices')->where('workspace_id', $workspaceId)->where('subject_type', 'conversation')->where('subject_id', $drop->id)->get(['id', 'url']) as $notice) {
            DB::table('notices')->where('id', $notice->id)->update(['subject_id' => $keep->id, 'url' => $notice->url === null ? null : str_replace($prefix.$drop->id, $prefix.$keep->id, $notice->url)]);
        }
        DB::table('conversations')->where('id', $drop->id)->delete();
        DB::table('conversations')->where('id', $keep->id)->update(self::joined($keep, $drop) + $set + ['updated_at' => now()]);
        // Lo que «Cuando algo no pasa» ya había empezado por el que desaparece sigue en este (0.93.0).
        MovedChat::follow($workspaceId, (string) $drop->id, (string) $keep->id, array_values(array_filter([$keep->contact_id, $drop->contact_id, $set['contact_id'] ?? null])), $set['contact_id'] ?? null);
        event(new InboxUpdated($workspaceId, $prefix.$drop->id, 'merged', $drop->assignee_id));
        event(new InboxUpdated($workspaceId, $prefix.$keep->id, 'merged', $keep->assignee_id));

        return ['kept' => (string) $keep->id, 'kept_contact' => (string) $keep->contact_id, 'dropped' => (array) $drop, 'children' => $children];
    }

    /**
     * La acción que corría en el chat que desaparece (0.79.0) termina antes de unirlos: la persona sigue en el otro.
     */
    public static function endTask(string $workspaceId, stdClass $drop): stdClass
    {
        if (! DB::table('chat_tasks')->where('active_conversation_id', $drop->id)->exists()) {
            return $drop;
        }
        app(CurrentWorkspace::class)->run(Workspace::query()->findOrFail($workspaceId), function () use ($drop): void {
            $task = ChatTasks::live((string) $drop->id);
            if ($task !== null) {
                app(EndChatTask::class)->handle($task, 'merged');
            }
        });
        $now = DB::table('conversations')->where('id', $drop->id)->first(['ai_mode', 'ai_hold', 'ai_resume_at']);
        $drop = clone $drop;
        foreach ((array) $now as $field => $value) {
            $drop->{$field} = $value;
        }

        return $drop;
    }

    /**
     * El chat que queda, con lo que no se puede perder del otro: quién lo atiende, etiquetas, sin leer, la ventana de 24
     * horas, la espera y si una persona había tomado el chat (la IA no vuelve a responder sola por haberlos unido). También cuando
     * solo pasa una visita de un chat a otro (0.90.0, `WebChat\Verify\HandOver`).
     *
     * @return array<string, mixed>
     */
    public static function joined(stdClass $keep, stdClass $drop): array
    {
        $latest = fn (string $field): ?string => max($keep->{$field}, $drop->{$field});
        $labels = array_values(array_unique([...(array) json_decode((string) ($keep->labels ?? '[]'), true), ...(array) json_decode((string) ($drop->labels ?? '[]'), true)]));
        $rank = ['closed' => 0, 'pending' => 1, 'open' => 2];
        $dropLive = $drop->status !== 'closed';
        $status = ($rank[$drop->status] ?? 0) > ($rank[$keep->status] ?? 0) ? $drop->status : $keep->status;
        $set = [
            'status' => $status,
            'unread_count' => min(65535, (int) $keep->unread_count + (int) $drop->unread_count),
            'labels' => $labels !== [] ? json_encode($labels, JSON_UNESCAPED_UNICODE) : null,
            'window_expires_at' => $latest('window_expires_at'),
            'last_inbound_at' => $latest('last_inbound_at'),
            'last_outbound_at' => $latest('last_outbound_at'),
            'answered_at' => $latest('answered_at'),
            'pending_since' => $status === 'pending' ? $latest('pending_since') : null,
            'last_message_at' => $latest('last_message_at'),
            'ad_entry_at' => $latest('ad_entry_at'),
            'ad_free_until' => $latest('ad_free_until'),
            'purchase_intent_at' => $latest('purchase_intent_at'),
            // Otro asistente lo atiende (0.87.0): vale lo del otro chat si se supo después de lo último que escribió en el que queda.
            'other_assistant_at' => $keep->other_assistant_at ?? ((string) $drop->other_assistant_at > (string) $keep->last_inbound_at ? $drop->other_assistant_at : null),
            'resolved_at' => $status === 'closed' ? $latest('resolved_at') : null,
            'intent' => $keep->intent ?? $drop->intent,
            'first_response_seconds' => $keep->first_response_seconds ?? $drop->first_response_seconds,
            'lead_suggested_at' => $keep->lead_suggested_at ?? $drop->lead_suggested_at,
            'ai_agent_id' => $keep->ai_agent_id ?? $drop->ai_agent_id,
        ];
        // Cómo terminó (0.88.0): el resultado del que se cerró de último, con su fecha y quién lo cerró.
        if ($drop->outcome_at !== null && ($keep->outcome_at === null || $drop->outcome_at > $keep->outcome_at)) {
            $set += ['outcome' => $drop->outcome, 'outcome_at' => $drop->outcome_at, 'outcome_by' => $drop->outcome_by];
        }
        if ($keep->assignee_id === null && $drop->assignee_id !== null) {
            $set += ['assignee_id' => $drop->assignee_id, 'team_id' => $drop->team_id ?? $keep->team_id];
        } else {
            $set += ['team_id' => $keep->team_id ?? $drop->team_id];
        }
        if ($keep->status === 'closed' && $dropLive) {
            $set += ['opened_at' => $drop->opened_at, 'ai_routed_at' => $drop->ai_routed_at];
        }
        if ($dropLive && $drop->ai_hold !== null && $keep->ai_hold === null) {
            foreach (['ai_mode', 'ai_hold', 'ai_resume_at', 'ai_review_turn_id', 'handoff_reason', 'handoff_summary', 'person_since'] as $field) {
                $set[$field] = $drop->{$field};
            }
        }
        // Lo que esperaba en el otro chat sigue esperando, salvo que ya se le haya respondido por el que queda.
        $answered = $drop->awaiting_since === null || ($keep->last_outbound_at !== null && $keep->last_outbound_at > $drop->awaiting_since);
        if (! $answered && ($keep->awaiting_since === null || $drop->awaiting_since < $keep->awaiting_since)) {
            $set += ['awaiting_since' => $drop->awaiting_since, 'response_late_at' => $drop->response_late_at];
        }
        // Si uno de los dos estaba bloqueado (0.80.0), es la misma persona: el que queda sigue bloqueado y en silencio.
        $blocked = $keep->blocked_at !== null ? $keep : ($drop->blocked_at !== null ? $drop : null);
        if ($blocked !== null) {
            $set = ['blocked_at' => $blocked->blocked_at, 'blocked_by' => $blocked->blocked_by, 'blocked_scope' => $blocked->blocked_scope,
                'status' => 'closed', 'resolved_at' => $latest('resolved_at') ?? (string) now(), 'unread_count' => 0, 'awaiting_since' => null] + $set;
        }

        return $set;
    }
}
