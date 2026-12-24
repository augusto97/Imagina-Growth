<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Outcomes\ChatOutcome;
use App\Domain\Inbox\Queries\InboxNow;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatInstructions;
use App\Domain\Inbox\Support\ChatSnapshot;
use App\Domain\Inbox\Support\ManyChats;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Services\Leads\Actions\UndoLeadMove;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Deshacer» lo que se acaba de hacer en uno o varios chats (0.88.0, docs/diseno/equipo-en-orden.md §2.2): cada uno vuelve a como estaba, con
 * lo que se borró al cerrarlo (las instrucciones y las preguntas de la IA), menos los que alguien ya cambió, y dice cuántos fueron.
 *
 * Es de quien lo hizo y dura `SECONDS`: lo de antes queda ese rato en la caché (`ChatSnapshot`). Pedirlo dos veces responde lo mismo sin
 * volver a tocar nada.
 */
final class UndoBulkChats
{
    /** El panel lo ofrece 10 segundos; el resto es para una señal que se fue y volvió. */
    public const SECONDS = 120;

    /** Lo que otra persona hizo después y ya no se le quita (una nota o una etiqueta no estorban). */
    private const MOVED = ['message', 'status', 'outcome', 'assigned', 'unassigned', 'team', 'ai_mode', 'handoff', 'chat_task', 'call', 'blocked'];

    public function __construct(private readonly UpdateConversation $update, private readonly AssignConversation $assign, private readonly UndoLeadMove $leads) {}

    /**
     * Guarda cómo estaban y devuelve con qué se deshace, o null si no cambió ninguno.
     *
     * @param  array<string, array<string, mixed>>  $changes  por chat, `ChatSnapshot::change`
     */
    public function remember(Workspace $workspace, string $userId, array $changes): ?string
    {
        if ($changes === []) {
            return null;
        }
        $token = (string) Str::uuid();
        Cache::put(self::key($workspace, $userId, $token), ['changes' => $changes], self::SECONDS);

        return $token;
    }

    /** @return array{undone: int, kept: int}|null null si ya no se puede */
    public function handle(Workspace $workspace, string $userId, string $token): ?array
    {
        $key = self::key($workspace, $userId, $token);

        return Cache::lock($key.':lock', 30)->block(10, function () use ($workspace, $userId, $token, $key): ?array {
            $kept = Cache::get($key);
            if (! is_array($kept)) {
                return null;
            }
            if (! isset($kept['result'])) {
                $kept = ['result' => $this->undo($workspace, $userId, $token, (array) $kept['changes'])];
                Cache::put($key, $kept, self::SECONDS);
            }

            return $kept['result'];
        });
    }

    /**
     * @param  array<string, array<string, mixed>>  $changes
     * @return array{undone: int, kept: int}
     */
    private function undo(Workspace $workspace, string $userId, string $token, array $changes): array
    {
        [$undone, $lost] = [0, []];
        foreach ($changes as $id => $change) {
            try {
                $back = $this->assign->quietly(fn (AssignConversation $assign): bool => DB::transaction(fn (): bool => $this->restore($workspace, (string) $id, $change, $userId, $assign)));
            } catch (Throwable $e) {
                report($e);
                $back = false;
            }
            $undone += $back ? 1 : 0;
            $had = $change['after']['assignee_id'] ?? null;
            if ($back && is_string($had)) {
                $lost[$had] = ($lost[$had] ?? 0) + 1;
            }
        }
        ManyChats::takenBack($workspace, $lost, $userId, (string) User::query()->whereKey($userId)->value('name'), $token);
        InboxNow::forget($workspace->id);

        return ['undone' => $undone, 'kept' => count($changes) - $undone];
    }

    /** @param  array<string, mixed>  $change */
    private function restore(Workspace $workspace, string $id, array $change, string $actor, AssignConversation $assign): bool
    {
        $c = Conversation::query()->whereKey($id)->lockForUpdate()->first();
        if ($c === null || $this->changedSince($c, $change, $actor)) {
            return false;
        }
        $before = $change['before'] ?? [];
        if (($before['ai_hold'] ?? null) === 'task') {
            // Una acción en curso (0.79.0) terminó y no se retoma: la IA queda como la dejó al terminar.
            $before = array_diff_key($before, ['ai_mode' => 0, 'ai_hold' => 0, 'ai_resume_at' => 0]);
        }
        // Primero por las mismas puertas de siempre, que dejan su línea en la historia y avisan a las pantallas…
        if (isset($before['status']) && $c->status !== $before['status']) {
            // Volver a cerrarlo no es cerrarlo otra vez: conserva lo que decía y no le pregunta nada al cliente.
            $this->update->status($c, (string) $before['status'], $actor, $before['status'] === 'closed' ? [ChatOutcome::UNDO => '1'] : [], survey: false);
        }
        ChatInstructions::restore($c, (array) ($change['notes'] ?? []));
        TeamQuestions::reopen($c, $change['questions'] ?? null);
        if (isset($before['ai_mode']) && $c->ai_mode !== $before['ai_mode']) {
            $this->update->aiMode($c, (string) $before['ai_mode'], $actor);
        }
        if (array_key_exists('assignee_id', $before) || array_key_exists('team_id', $before)) {
            $assign->putBack($c, array_key_exists('assignee_id', $before) ? $before['assignee_id'] : $c->assignee_id, array_key_exists('team_id', $before) ? $before['team_id'] : $c->team_id, $actor);
        }
        if (isset($change['added']) || isset($change['removed'])) {
            $this->update->changeLabels($c, array_values((array) ($change['removed'] ?? [])), array_values((array) ($change['added'] ?? [])), $actor);
        }
        $this->reminders((array) ($change['snoozed'] ?? []), $c->status === 'pending' ? (array) ($change['replaced'] ?? []) : []);
        if (isset($change['lead'])) {
            $this->lead($workspace, (string) $change['lead'], $actor);
        }
        // …y después lo que esas puertas ponen en cero: desde cuándo esperaba, sin leer, el ciclo.
        $values = array_diff_key($before, ['assignee_id' => 0, 'team_id' => 0, 'status' => 0]);
        if (isset($values['unread_count']) || isset($values['awaiting_since'])) {
            // Lo que pasó mientras tanto también cuenta: si ya le respondieron, no vuelve a esperar; si escribió otra vez, son más sin leer.
            $answered = ConversationEvent::query()->where('conversation_id', $c->id)->where('id', '>', (int) $change['event'])->where('kind', 'message')->exists();
            $values = $answered ? array_diff_key($values, ['unread_count' => 0, 'awaiting_since' => 0])
                : (isset($values['unread_count']) ? ['unread_count' => (int) $values['unread_count'] + (int) $c->unread_count] : []) + $values;
        }
        if ($values !== []) {
            DB::table('conversations')->where('id', $c->id)->update($values);
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'undo', $c->assignee_id));
        }
        if (array_key_exists('outcome', $before) || array_key_exists('outcome_at', $before)) {
            SegmentSignals::chatChanged($c->workspace_id, $c->contact_id); // los grupos de «Cómo terminó su último chat»
        }

        return true;
    }

    /**
     * ¿Alguien lo cambió después? Quién lo tiene, el estado o la IA ya no son los que dejamos ni los de antes; otra persona del equipo lo
     * atendió o lo movió; o quien lo recibió ya hizo algo en él. Que el cliente haya escrito no cuenta: el chat vuelve con su mensaje.
     * Las etiquetas y la etapa se deshacen aparte y no chocan con nada de esto.
     *
     * @param  array<string, mixed>  $change
     */
    private function changedSince(Conversation $c, array $change, string $actor): bool
    {
        $before = $change['before'] ?? [];
        if ($before === []) {
            return false;
        }
        $now = ChatSnapshot::of($c->id);
        foreach (ChatSnapshot::DECIDED as $column) {
            if (array_key_exists($column, $before) && $now[$column] !== $change['after'][$column] && $now[$column] !== $before[$column]) {
                return true;
            }
        }
        $given = $change['after']['assignee_id'] ?? null;

        return ConversationEvent::query()->where('conversation_id', $c->id)->where('id', '>', (int) $change['event'])->where('actor', '!=', $actor)->get(['kind', 'actor'])
            ->contains(fn (ConversationEvent $e): bool => $e->actor === $given
                || (in_array($e->kind, self::MOVED, true) && ($e->actor === BusinessAppMessages::ACTOR || PrefixedId::isUlid($e->actor))));
    }

    /**
     * @param  array<int, mixed>  $made
     * @param  array<int, mixed>  $replaced
     */
    private function reminders(array $made, array $replaced): void
    {
        if ($made !== []) {
            InboxReminder::query()->whereKey($made)->where('status', 'pending')->update(['status' => 'cancelled', 'cancel_reason' => 'manual', 'cancelled_at' => now(), 'updated_at' => now()]);
        }
        if ($replaced !== []) {
            InboxReminder::query()->whereKey($replaced)->where('status', 'cancelled')->where('cancel_reason', 'replaced')
                ->update(['status' => 'pending', 'cancel_reason' => null, 'cancelled_at' => null, 'updated_at' => now()]);
        }
    }

    /** La etapa vuelve si nadie lo movió después (`UndoLeadMove`): el resto del chat se deshace igual. */
    private function lead(Workspace $workspace, string $leadId, string $actor): void
    {
        $lead = Lead::query()->find($leadId);
        try {
            if ($lead !== null) {
                $this->leads->handle($workspace, $lead, $actor);
            }
        } catch (ValidationException) {
            // Ya lo movió otra persona: se queda donde ella lo dejó.
        }
    }

    private static function key(Workspace $workspace, string $userId, string $token): string
    {
        return RedisKey::for($workspace->id, 'inbox:bulk-undo:'.$userId.':'.$token);
    }
}
