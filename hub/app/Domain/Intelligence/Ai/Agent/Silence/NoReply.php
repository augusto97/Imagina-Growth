<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Silence;

use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Orders\OrderChecks;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;

/**
 * Cuándo la IA no contesta un mensaje aunque atienda sola (0.96.2, docs/inteligencia.md §6.7 «Saber cuándo parar»). Antes contestaba todo lo que
 * llegaba: un «gracias» traía otro «con gusto» y, si del otro lado había otra IA, no paraban nunca.
 *
 * 1. **Antes de llamar a la IA** (`before`): lo evidente (`Farewell`, `MachineTalk`), que no cuesta nada.
 * 2. **La decide ella** (`lines` y `read`): con todo el chat a la vista, puede responder que ya no hace falta o que le escribe un bot. El código solo
 *    se lo acepta si no quedó una pregunta ni algo por decirle (`valid`).
 *
 * El chat deja de esperar respuesta: nadie del equipo recibe un aviso por un «gracias». Con un bot que insiste, le queda a una persona sin
 * escribirle nada más.
 */
final class NoReply
{
    /** La conversación ya terminó. */
    public const OVER = 'chat_over';

    /** Ese mensaje lo mandó una máquina: no se contesta, y la IA sigue por si después escribe una persona. */
    public const AUTOMATIC = 'auto_message';

    /** Un bot que insiste: la IA deja el chat. */
    public const LOOP = 'bot_loop';

    private const SAYS_OVER = 'SIN_RESPUESTA';

    private const SAYS_BOT = 'ES_UN_BOT';

    /** Si lo que el modelo quiso dejar sin respuesta sí la esperaba. */
    public const ANSWER_IT = 'Sí espera una respuesta: contéstale lo que preguntó o lo que falta decirle.';

    /** Días en los que un segundo aviso de bot en el mismo chat ya no es casualidad. */
    private const DAYS = 7;

    /** Por qué no hay que contestarle, sin preguntarle a la IA; null si se contesta. */
    public static function before(Conversation $chat, Message $inbound): ?string
    {
        $rounds = ChatRound::of($chat, $inbound);
        $text = SharedContent::describe((array) $inbound->payload);

        return match (true) {
            MachineTalk::loops($rounds) => self::LOOP,
            // Con una pregunta lo lee la IA: puede ser alguien que copió el aviso y quiere saber si es verdad.
            ! str_contains($text, '?') && MachineTalk::announces($text) => self::AUTOMATIC,
            Farewell::over($rounds) => self::OVER,
            default => null,
        };
    }

    /** @return list<string> lo que se le dice al modelo cuando puede callar */
    public static function lines(AgentRun $run): array
    {
        return ! $run->mayStaySilent ? [] : [
            'Si ya no hay nada que responder, no respondas: escribe solo '.self::SAYS_OVER.'. Es así cuando se despidió, dio las gracias, dijo «ok» o mandó un emoji, un sticker o un meme, y con eso no pregunta, '
                .'no pide nada ni contesta algo que le preguntaste. Puedes despedirte una sola vez, en una frase corta y sin preguntar nada más; si ya te despediste, '.self::SAYS_OVER.'. '
                .'Tampoco le pases el chat a una persona por eso.',
            'Si quien escribe es otro asistente automático y no una persona, no converses con él: escribe solo '.self::SAYS_BOT.'. Se nota porque se presenta así, te ofrece sus servicios como si tú fueras su cliente, '
                .'repite fórmulas de atención o te pide elegir de un menú. Una persona que trabaja como asistente virtual sí es una persona.',
        ];
    }

    /** ¿El modelo decidió no contestar? */
    public static function read(string $text): ?string
    {
        return match (true) {
            preg_match('/\bES[_ ]UN[_ ]BOT\b/', $text) === 1 => self::AUTOMATIC,
            preg_match('/\bSIN[_ ]RESPUESTA\b/', $text) === 1 => self::OVER,
            default => null,
        };
    }

    /** Esas palabras son para el código: a una persona no le llegan nunca. */
    public static function strip(string $text): string
    {
        return trim((string) preg_replace('/[\[(«"*]*\b(SIN[_ ]RESPUESTA|ES[_ ]UN[_ ]BOT)\b[\])»"*]*\.?/u', '', $text));
    }

    /**
     * ¿Se le acepta? No, si la persona preguntó algo o si en ese turno quedó algo por decirle.
     *
     * @param  string  $asked  todo lo que la persona escribió desde lo último que dijo el negocio
     */
    public static function valid(string $reason, AgentRun $run, string $asked): bool
    {
        if ($run->teamAsks !== [] || $run->files !== [] || $run->productPhotos !== [] || $run->openedCase !== null || $run->caseToConfirm !== null || $run->quote !== null || $run->charge !== null
            || $run->requiredLink !== null || $run->interactive !== null || $run->reviewRequest !== null || $run->optOutDoubt || $run->hasReceipt
            || TeamQuestions::untold($run, '') !== [] || OrderChecks::untold($run, '') !== []) {
            return false;
        }

        return $reason === self::AUTOMATIC || ! str_contains($asked, '?');
    }

    /** ¿La IA ya había reconocido a un bot en este chat? Entonces insiste. */
    public static function insists(Conversation $chat, AgentTurn $turn): bool
    {
        return AgentTurn::query()->where('conversation_id', $chat->id)->where('id', '!=', $turn->id)->where('is_test', false)->where('handoff_reason', self::AUTOMATIC)->whereNotNull('model')
            ->where('created_at', '>=', now()->subDays(self::DAYS))->exists();
    }
}
