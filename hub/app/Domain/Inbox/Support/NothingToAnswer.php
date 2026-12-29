<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Data\InboundClassification;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Silence\ChatRound;
use App\Domain\Intelligence\Ai\Agent\Silence\Farewell;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Un «gracias» no pone a nadie a esperar (0.96.3, docs/inteligencia.md §6.7 «Saber cuándo parar»). Antes, con la IA en pausa porque alguien del equipo ya
 * había atendido, cualquier mensaje del cliente devolvía el chat a «Necesitan a una persona», aunque solo se despidiera.
 *
 * 1. **Al llegar** (`arrives`): lo evidente (`Farewell::settled`), sin gastar IA. El chat no empieza a esperar; si estaba cerrado, sigue cerrado.
 * 2. **Al leerlo** (`read`): la clasificación que ya se hace de cada mensaje dice además si la persona espera algo, con las últimas líneas a la vista.
 * 3. **Si la IA falla o llega a su tope** justo con una despedida (`onFailure`): no le deja a una persona un chat que ya terminó.
 * 4. **Lo que quedó de antes** (`leftover`, `igr:inbox:settle`).
 *
 * Ante la duda, el chat sigue esperando. Uno que la IA ya pasó a una persona no sale de la lista porque el cliente diga «ok, gracias»: a ese le dijeron
 * que alguien le iba a escribir.
 */
final class NothingToAnswer
{
    /** El motivo del evento `ai_quiet` cuando no lo decidió el agente. */
    public const REASON = 'settled';

    /** Los traspasos por algo de la IA, no del cliente. */
    public const FAILURES = [...SalesAgent::OWN_FAILURES, 'rate_limit', SalesAgent::UNAVAILABLE];

    /** Si lleva más de esto esperando por algo que escribió antes, un «gracias» no lo resuelve. */
    private const SAME_BREATH_MINUTES = 10;

    /** ¿Con este mensaje el chat no empieza a esperar? Se llama antes de contarlo. */
    public static function arrives(Conversation $chat, Message $message): bool
    {
        return $chat->awaiting_since === null && ! in_array($chat->ai_hold, ['task', 'review'], true) && self::settled($chat, $message);
    }

    /** ¿Es solo cortesía y no queda nada por contestar ni por hacer? Lo evidente, sin IA. */
    public static function settled(Conversation $chat, Message $message): bool
    {
        return Farewell::maybe($message) && Farewell::settled(ChatRound::of($chat, $message));
    }

    /** Ya se leyó con las últimas líneas del chat: si no espera nada, sale de la lista. Con la IA contestando sola, lo decide ella. */
    public static function read(Workspace $workspace, Conversation $chat, ?Contact $contact, Message $message, InboundClassification $read): bool
    {
        $chat->refresh();
        if ($chat->status !== 'open' || $chat->awaiting_since === null || in_array($chat->ai_hold, ['task', ...WaitingChats::HOLDS], true)
            || self::last($chat)?->id !== $message->id || RunConversationAgent::answered($chat, $message)) {
            return false;
        }
        $rounds = ChatRound::of($chat, $message);
        if (! Farewell::settled($rounds) && ! self::closes($rounds[0] ?? null, $message, $read)) {
            return false;
        }
        if (ContactRelationship::contactAiReplies($contact) && AgentAttention::answersNow($chat, AgentSettings::current($workspace->id), $workspace)) {
            return false;
        }

        return self::stopWaiting($chat);
    }

    /** La IA iba a pasar el chat por una falla suya o por su tope, y lo que tenía que contestar era una despedida. */
    public static function onFailure(Conversation $chat, ?Message $message): bool
    {
        return $message !== null && $chat->ai_hold !== 'handoff' && self::settled($chat, $message) && self::stopWaiting($chat);
    }

    /** Un chat que quedó esperando antes de la 0.96.3, o que se escapó. Se mira una vez por mensaje (`InboxSettleCommand`). */
    public static function leftover(Workspace $workspace, Conversation $chat, Message $message): bool
    {
        if ($chat->status !== 'open' || in_array($chat->ai_hold, ['task', 'review'], true) || RunConversationAgent::answered($chat, $message) || ! self::settled($chat, $message)) {
            return false;
        }
        if ($chat->ai_hold !== 'handoff') {
            return $chat->awaiting_since !== null && self::stopWaiting($chat);
        }
        // La IA lo pasó por esa misma despedida: la espera empezó con ella y no con algo que el cliente había pedido antes.
        if (! in_array($chat->handoff_reason, self::FAILURES, true) || $chat->person_since === null || $message->created_at === null
            || $chat->person_since->getTimestamp() < $message->created_at->getTimestamp()) {
            return false;
        }
        $contact = $chat->contact_id !== null ? Contact::query()->find($chat->contact_id) : null;
        if (AgentAttention::refresh($chat, $contact, AgentSettings::current($workspace->id), true)) {
            ConversationEvent::record($chat->workspace_id, $chat->id, 'ai_mode', 'system', ['mode' => $chat->ai_mode, 'reason' => 'resumed']);
        }
        $chat->save();

        return self::stopWaiting($chat);
    }

    /** El chat ya quedó así y nadie ha escrito después: la IA que esperaba su turno no tiene nada que contestar. */
    public static function told(Conversation $chat): bool
    {
        return $chat->awaiting_since === null && ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'ai_quiet')->where('actor', 'system')
            ->when($chat->last_outbound_at !== null, fn ($q) => $q->where('created_at', '>=', $chat->last_outbound_at))->exists();
    }

    /** Deja de esperar, y en el chat se lee por qué (una vez, aunque se despida en tres mensajes). False si mientras tanto alguien lo cambió. */
    public static function stopWaiting(Conversation $chat): bool
    {
        $since = $chat->getRawOriginal('awaiting_since');
        if ($since !== null && Conversation::query()->whereKey($chat->id)->where('awaiting_since', $since)->update(['awaiting_since' => null]) === 0) {
            return false;
        }
        $chat->forceFill(['awaiting_since' => null])->syncOriginalAttribute('awaiting_since');
        if (! self::told($chat)) {
            ConversationEvent::record($chat->workspace_id, $chat->id, 'ai_quiet', 'system', ['reason' => self::REASON]);
        }
        event(new InboxUpdated($chat->workspace_id, $chat->publicId(), 'ai_quiet', $chat->assignee_id));

        return true;
    }

    /** El último mensaje de la persona. */
    public static function last(Conversation $chat): ?Message
    {
        return Message::query()->where('conversation_id', $chat->id)->asked()->orderByDesc('id')->first();
    }

    /** La lectura con contexto dice que no espera nada, y nada de lo que mandó la contradice. */
    private static function closes(?ChatRound $round, Message $message, InboundClassification $read): bool
    {
        if ($round === null || $round->out === [] || $read->waits !== false || in_array($read->intent, ['complaint', 'optout'], true) || $read->sentiment === 'negative'
            || str_contains($round->answered(), '?') || ($read->intent === 'purchase' && $round->asked() && ! $round->offersMore())) {
            return false;
        }
        foreach ($round->in as $m) {
            if (! self::onlyWords($m)) {
                return false;
            }
        }

        return $round->in[0]->created_at === null || $message->created_at === null
            || $round->in[0]->created_at->greaterThanOrEqualTo($message->created_at->copy()->subMinutes(self::SAME_BREATH_MINUTES));
    }

    /** Una foto, un comprobante, un pedido o una ubicación los tiene que ver alguien, aunque diga «gracias». */
    private static function onlyWords(Message $m): bool
    {
        $payload = (array) $m->payload;

        return match ($payload['type'] ?? 'text') {
            'text' => ! isset($payload['button_payload']) && ! is_array($payload['order'] ?? null),
            'audio' => SharedContent::heard($payload) !== null,
            'email' => (array) ($payload['mail']['files'] ?? []) === [],
            'sticker' => true,
            default => false,
        };
    }
}
