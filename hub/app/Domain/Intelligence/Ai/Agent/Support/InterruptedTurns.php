<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Agent\Actions\SendTurnFiles;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;

/**
 * Los turnos que quedaron a mitad (0.77.0): el proceso murió (un reinicio, sin memoria, el tiempo del trabajo) antes de
 * terminar. Se reconocen porque `respond()` crea el turno como `failed` y solo `finish()` le pone `latency_ms`. El
 * mensaje se vuelve a intentar, salvo que la respuesta ya hubiera salido: los envíos del turno llevan su clave de
 * idempotencia (`agent:{turno}…`), así el cliente nunca la recibe dos veces.
 *
 * Se llama con el candado del chat: un turno automático sin terminar es de un proceso que ya no existe.
 */
final class InterruptedTurns
{
    /** `handoff_reason` del turno que se dejó atrás para volver a intentar. */
    public const REASON = 'interrupted';

    /** Una sugerencia pedida desde la bandeja no usa el candado: solo cuenta como caída pasado el tiempo de cualquier trabajo. */
    private const SUGGESTION_SECONDS = 180;

    /** @return bool si el cliente ya recibió lo del turno caído: no hay nada que volver a responder */
    public static function settle(Conversation $conversation, Message $inbound): bool
    {
        $turns = AgentTurn::query()->where('conversation_id', $conversation->id)->where('inbound_message_id', $inbound->id)
            ->where('status', 'failed')->whereNull('latency_ms')->where('is_test', false)
            ->where(fn ($q) => $q->where('mode', 'auto')->orWhere('created_at', '<', now()->subSeconds(self::SUGGESTION_SECONDS)))->get();
        $done = false;
        foreach ($turns as $turn) {
            $done = self::close($conversation, $turn) || $done;
        }

        return $done;
    }

    private static function close(Conversation $conversation, AgentTurn $turn): bool
    {
        $reply = Message::query()->whereIn('idempotency_key', ['agent:'.$turn->id, 'agent:'.$turn->id.':unreadable'])->first();
        if ($reply !== null) {
            self::shown($conversation, $reply);
            $turn->forceFill(['status' => 'replied', 'reply_message_id' => $reply->id, 'latency_ms' => 0])->save();
            $conversation->forceFill(['awaiting_since' => null, 'answered_at' => $reply->created_at])->save();
            app(SendTurnFiles::class)->handle($turn, $conversation); // los archivos que no alcanzaron a salir (0.87.0)

            return true;
        }
        $farewell = Message::query()->where('idempotency_key', 'agent:'.$turn->id.':handoff')->first();
        if ($farewell !== null) {
            // Alcanzó a despedirse («te comunico con una persona»): se termina el traspaso, con el motivo que haya quedado.
            self::shown($conversation, $farewell);
            $turn->forceFill(['status' => 'handoff', 'handoff_reason' => $conversation->handoff_reason ?? 'needs_person', 'reply_message_id' => $farewell->id, 'latency_ms' => 0])->save();
            app(SendTurnFiles::class)->handle($turn, $conversation);
            if ($conversation->ai_hold !== 'handoff') {
                app(UpdateConversation::class)->handoff($conversation, 'needs_person', 'ai');
            }

            return true;
        }
        $turn->forceFill(['handoff_reason' => self::REASON, 'latency_ms' => 0])->save();

        return false;
    }

    /** El mensaje salió pero el proceso murió antes de ponerlo en el chat como de la IA (`SalesAgent::afterSend`). */
    private static function shown(Conversation $conversation, Message $message): void
    {
        $noted = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('actor', 'ai')
            ->where('created_at', '>=', $message->created_at)->exists();
        if ($noted) {
            return;
        }
        $message->forceFill(['conversation_id' => $conversation->id])->save();
        $conversation->forceFill(['last_outbound_at' => $message->created_at, 'last_message_at' => $message->created_at])->save();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', 'ai', ['message' => $message->publicId(), 'type' => 'text']);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'outbound', $conversation->assignee_id));
    }
}
