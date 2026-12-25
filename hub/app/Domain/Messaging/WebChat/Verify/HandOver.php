<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Cases\Support\CaseMark;
use App\Domain\Contacts\Actions\JoinChats;
use App\Domain\Contacts\Support\ContactTables;
use App\Domain\Flows\Watches\MovedChat;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\WebChat\WebChatPresence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * El chat pasa a la persona que comprobó quién es (0.90.0, docs/diseno/conexiones-abiertas.md §6). No une perfiles: el visitante
 * anónimo sigue siendo otro contacto, y en el mismo computador pudo escribir más de una persona. Solo pasa **esta visita**: lo que se
 * escribió sin una pausa larga (`visit_gap_minutes`; lo que el equipo tardó en contestar no cuenta como pausa).
 *
 * - Todo el chat es de esta visita: el chat entero pasa a ser suyo. Si ella ya tenía uno en este sitio, se juntan (`JoinChats`).
 * - Trae mensajes de otro día: los de antes se quedan con el visitante y lo de hoy pasa al chat de ella, el que tenía o uno nuevo.
 * - En ese navegador ya había comprobado quién es **otra** persona: no pasa nada de lo escrito; ella empieza en su propio chat.
 *
 * Lo que se agendó, se compró o se pidió en esta visita la sigue. Va dentro de la transacción de quien lo llama.
 */
final class HandOver
{
    /** Hasta cuánto puede tardar el equipo en contestar sin que cuente como otra visita. */
    private const ANSWER_HOURS = 6;

    /** Cuántos mensajes hacia atrás se miran para saber dónde empezó. */
    private const LOOK_BACK = 400;

    /** Lo que nació en la visita y no cuelga del chat. */
    private const BORN = ['leads', 'appointments', 'package_purchases'];

    /**
     * @param  bool  $someoneElse  en este navegador ya había comprobado quién es otra persona
     * @return array{chat: string, from: string|null, left: string|null} en qué chat queda, desde qué mensaje lo ve ese navegador (null:
     *                                                                   todo) y el chat donde se quedó lo de antes
     */
    public function handle(string $workspaceId, Conversation $chat, string $personId, bool $someoneElse = false): array
    {
        $rows = DB::table('conversations')->where('workspace_id', $workspaceId)->where('channel_account_id', $chat->channel_account_id)
            ->where(fn ($q) => $q->where('id', $chat->id)->orWhere('contact_id', $personId))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        /** @var stdClass $own */
        $own = $rows->get($chat->id);
        if ($own->contact_id === $personId) {
            return ['chat' => $chat->id, 'from' => null, 'left' => null];
        }
        /** @var stdClass|null $theirs */
        $theirs = $rows->first(fn (stdClass $c): bool => $c->contact_id === $personId);
        [$first, $whole] = $someoneElse ? [null, false] : self::visit($workspaceId, $chat->id);
        if ($first === null) {
            // Nada de lo escrito es suyo: ve su chat desde ahora.
            return ['chat' => $theirs->id ?? $this->start($own, $personId), 'from' => strtoupper((string) Str::ulid()), 'left' => $chat->id];
        }
        $since = (string) $first->created_at;
        $this->follow($workspaceId, $own, $personId, $since);
        if ($whole) {
            $this->children($workspaceId, $own, $personId, null, null);
            if ($theirs !== null) {
                $kept = JoinChats::handle($workspaceId, $own, $theirs, ['contact_id' => $personId])['kept'];
                self::moveSeen($workspaceId, $chat->id, $kept);

                return ['chat' => $kept, 'from' => (string) $first->id, 'left' => null];
            }
            DB::table('conversations')->where('id', $chat->id)->update(['contact_id' => $personId, 'updated_at' => now()]);
            MovedChat::follow($workspaceId, $chat->id, $chat->id, [(string) $own->contact_id], $personId);

            return ['chat' => $chat->id, 'from' => (string) $first->id, 'left' => null];
        }
        // Lo de hoy pasa al suyo; lo de antes se queda. Con dos chats, la acción que corría en este (agendar, pedir un dato) termina.
        $own = $theirs !== null ? JoinChats::endTask($workspaceId, $own) : $own;
        $visit = $this->visitState($own, $since);
        $target = $theirs->id ?? $this->start($own, $personId, $visit);
        $this->children($workspaceId, $own, $personId, $target, $since);
        if ($theirs !== null) {
            DB::table('conversations')->where('id', $target)->update(JoinChats::joined($theirs, $visit) + ['updated_at' => now()]);
        }
        if (! $this->leaveBehind($own, $since)) {
            // Lo que «Cuando algo no pasa» ya había empezado por esta visita también pasa (0.93.0).
            MovedChat::follow($workspaceId, $own->id, $target, [(string) $own->contact_id], $personId);
        }
        self::moveSeen($workspaceId, $chat->id, $target);
        event(new InboxUpdated($workspaceId, Conversation::ID_PREFIX.'_'.$target, 'merged', $visit->assignee_id));

        return ['chat' => $target, 'from' => (string) $first->id, 'left' => $chat->id];
    }

    /**
     * El primer mensaje de esta visita y si es todo el chat.
     *
     * @return array{0: stdClass|null, 1: bool}
     */
    private static function visit(string $workspaceId, string $chatId): array
    {
        $gap = CheckRules::get('visit_gap_minutes', 30) * 60;
        $first = null;
        $messages = DB::table('messages')->where('workspace_id', $workspaceId)->where('conversation_id', $chatId)->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::LOOK_BACK)->get(['id', 'direction', 'created_at']);
        foreach ($messages as $m) {
            if ($first !== null) {
                $pause = CarbonImmutable::parse((string) $first->created_at)->getTimestamp() - CarbonImmutable::parse((string) $m->created_at)->getTimestamp();
                if ($pause > ($m->direction === 'in' && $first->direction === 'out' ? self::ANSWER_HOURS * 3600 : $gap)) {
                    return [$first, false];
                }
            }
            $first = $m;
        }

        return [$first, $first !== null && $messages->count() < self::LOOK_BACK];
    }

    /** Lo que agendó, compró o pidió en esta visita queda a nombre de quien comprobó que es. */
    private function follow(string $workspaceId, stdClass $own, string $personId, string $since): void
    {
        $leads = DB::table('leads')->where('workspace_id', $workspaceId)->where('contact_id', $own->contact_id)->where('created_at', '>=', $since)->pluck('id')->all();
        if ($leads !== []) {
            DB::table('lead_tasks')->where('workspace_id', $workspaceId)->whereIn('lead_id', $leads)->update(['contact_id' => $personId]);
        }
        foreach (self::BORN as $table) {
            DB::table($table)->where('workspace_id', $workspaceId)->where('contact_id', $own->contact_id)->where('created_at', '>=', $since)
                ->update(['contact_id' => $personId, 'updated_at' => now()]);
        }
    }

    /**
     * Lo que cuelga del chat: a nombre de la persona y, si cambia de chat (`$target`), en el nuevo. Con `$since`, solo lo de la visita.
     */
    private function children(string $workspaceId, stdClass $own, string $personId, ?string $target, ?string $since): void
    {
        foreach (ContactTables::CHATS as $table => $column) {
            $rows = fn () => DB::table($table)->where('workspace_id', $workspaceId)->where($column, $own->id)
                ->when($since !== null, fn ($q) => $q->where($table === 'ad_chat_arrivals' ? 'arrived_at' : 'created_at', '>=', $since));
            if (in_array($table, ContactTables::MOVE, true)) {
                $rows()->where('contact_id', $own->contact_id)->update(['contact_id' => $personId]);
            }
            if ($target !== null) {
                $rows()->update([$column => $target]);
            }
        }
        if ($target !== null) {
            // La acción que corre en el chat (agendar, pedir un dato) sigue en el nuevo, y sus avisos lo abren.
            DB::table('chat_tasks')->where('workspace_id', $workspaceId)->where('active_conversation_id', $own->id)->where('conversation_id', $target)->update(['active_conversation_id' => $target]);
            $prefix = Conversation::ID_PREFIX.'_';
            foreach (DB::table('notices')->where('workspace_id', $workspaceId)->where('subject_type', 'conversation')->where('subject_id', $own->id)->where('created_at', '>=', (string) $since)->get(['id', 'url']) as $notice) {
                DB::table('notices')->where('id', $notice->id)->update(['subject_id' => $target, 'url' => $notice->url === null ? null : str_replace($prefix.$own->id, $prefix.$target, $notice->url)]);
            }
        }
        CaseMark::handedOver($workspaceId, (string) ($target ?? $own->id), (string) $own->contact_id, $personId); // el caso que abrió en este chat (0.93.0)
    }

    /** Cómo queda un chat que solo tiene esta visita: quién atiende y la IA, como estaban; lo demás, de sus mensajes. */
    private function visitState(stdClass $own, string $since): stdClass
    {
        $visit = clone $own;
        $in = DB::table('messages')->where('conversation_id', $own->id)->where('direction', 'in')->where('created_at', '>=', $since);
        $out = DB::table('messages')->where('conversation_id', $own->id)->where('direction', 'out')->where('created_at', '>=', $since);
        $visit->last_inbound_at = (clone $in)->max('created_at');
        $visit->last_outbound_at = (clone $out)->max('created_at');
        $visit->last_message_at = max((string) $visit->last_inbound_at, (string) $visit->last_outbound_at) ?: $since;
        $visit->unread_count = min((int) $own->unread_count, $in->count());
        $visit->awaiting_since = $own->awaiting_since !== null && (string) $own->awaiting_since < $since ? $since : $own->awaiting_since;
        $visit->person_since = $own->person_since !== null && (string) $own->person_since < $since ? $since : $own->person_since;
        $visit->opened_at = max((string) $own->opened_at, $since);
        // Cómo terminó una visita anterior en ese navegador tampoco es de esta persona (0.88.0).
        foreach (['labels', 'first_response_seconds', 'response_late_at', 'idle_reminded_at', 'resolved_at', 'ad_entry_at', 'ad_free_until', 'lead_suggested_at', 'outcome', 'outcome_at', 'outcome_by'] as $field) {
            $visit->{$field} = null;
        }

        return $visit;
    }

    /** Un chat nuevo de esa persona en este sitio. */
    private function start(stdClass $own, string $personId, ?stdClass $state = null): string
    {
        $id = strtoupper((string) Str::ulid());
        $row = $state !== null ? (array) $state : ['workspace_id' => $own->workspace_id, 'channel_account_id' => $own->channel_account_id, 'status' => 'open'];
        DB::table('conversations')->insert(['id' => $id, 'contact_id' => $personId, 'created_at' => now(), 'updated_at' => now()] + $row);

        return $id;
    }

    /** El chat del visitante, sin esta visita: vuelve a como estaba. Si no quedó nadie esperando, se cierra. Devuelve si alguien espera ahí. */
    private function leaveBehind(stdClass $own, string $since): bool
    {
        $last = fn (string $direction): ?string => DB::table('messages')->where('conversation_id', $own->id)->where('direction', $direction)->max('created_at');
        [$in, $out] = [$last('in'), $last('out')];
        $waits = $own->awaiting_since !== null && (string) $own->awaiting_since < $since;
        DB::table('conversations')->where('id', $own->id)->update([
            'last_inbound_at' => $in, 'last_outbound_at' => $out, 'last_message_at' => max((string) $in, (string) $out) ?: $own->created_at,
            'updated_at' => now(),
        ] + ($waits ? [] : ['status' => 'closed', 'resolved_at' => now(), 'unread_count' => 0, 'awaiting_since' => null]));
        event(new InboxUpdated((string) $own->workspace_id, Conversation::ID_PREFIX.'_'.$own->id, 'merged', $own->assignee_id));

        return $waits;
    }

    /** Dónde está mirando y de dónde llegó: la bandeja lo sigue mostrando «en línea». */
    private static function moveSeen(string $workspaceId, string $from, string $to): void
    {
        if ($from === $to) {
            return;
        }
        $seen = WebChatPresence::lastSeen($workspaceId, $from);
        WebChatPresence::seen($workspaceId, $to, $seen['page']['url'] ?? null, $seen['page']['title'] ?? null, $seen['page']['type'] ?? null, $seen['page']['product_id'] ?? null, $seen['live'] ?? false, $seen['page']['key'] ?? null);
        $source = WebChatPresence::source($workspaceId, $from);
        if ($source !== null && ! WebChatPresence::sourceKnown($workspaceId, $to)) {
            WebChatPresence::rememberSource($workspaceId, $to, $source);
        }
    }
}
