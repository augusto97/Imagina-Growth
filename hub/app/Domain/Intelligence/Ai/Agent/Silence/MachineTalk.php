<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Silence;

use App\Domain\Inbox\Says\Phrase;
use App\Domain\Messaging\Models\Message;

/**
 * Del otro lado no hay una persona (0.96.2): otra IA o un mensaje automático. Dos que se contestan solas no paran nunca, y cada respuesta cuesta.
 * Los correos tienen lo suyo (`MailTraffic`).
 *
 * - **Se repite:** manda lo mismo una y otra vez aunque la IA ya le contestó.
 * - **Escribe más rápido que una persona:** varias respuestas largas seguidas, cada una a los pocos segundos.
 * - **Lo dice:** «este es un mensaje automático», «no respondas a este mensaje». Ese mensaje no se contesta, pero la IA sigue: después puede escribir
 *   una persona (la bienvenida automática de otro negocio).
 *
 * Que alguien se presente como «asistente virtual» no alcanza: también es un oficio. Eso lo decide la IA leyendo el chat (`NoReply`).
 */
final class MachineTalk
{
    /** Cuántas iguales en un día (con la de ahora) ya no son de una persona: un texto largo cada vez a los pocos segundos, o cualquiera muchas veces. */
    private const SAME_TIMES = 8;

    private const SAME_FAST_TIMES = 3;

    /** Letras de un texto largo (quien insiste repite «¿dónde va mi envío?», no un menú entero), segundos para volver a mandarlo y horas que cuentan. */
    private const LONG = 60;

    private const SHORT = 25;

    private const SAME_SECONDS = 60;

    private const SAME_HOURS = 24;

    /** Qué tanto se parecen, de 100: un número o una hora distinta no lo vuelven otro mensaje. */
    private const SAME = 92;

    /** Letras y segundos de una respuesta que una persona no alcanza a escribir, y cuántas seguidas hacen falta. */
    private const FAST_LETTERS = 80;

    private const FAST_PER_SECOND = 10;

    private const FAST_ROUNDS = 4;

    private const SAYS = [
        '/\best[ea] es (un|una) (mensaje|respuesta|notificacion) (automatic[oa]|generad[oa] automaticamente)\b/',
        '/^(mensaje|respuesta|notificacion) automatic[oa]\b/',
        '/\bno (responda|respondas|responder|conteste|contestes|contestar) (a )?est[ea] (mensaje|notificacion)\b/',
        '/\best[ea] (numero|chat|canal|linea) (no (recibe|atiende) mensajes|no es atendid[oa]|no esta habilitad[oa] para recibir|es solo informativ[oa])\b/',
        '/\bthis is an automated (message|response)\b/', '/\bdo not reply to this (message|number)\b/',
    ];

    /** @param  list<ChatRound>  $rounds */
    public static function loops(array $rounds): bool
    {
        return self::repeats($rounds) || self::rushes($rounds);
    }

    /** ¿El propio mensaje dice que es automático? Preguntarlo («¿este es un mensaje automático?») no es decirlo. */
    public static function announces(string $text): bool
    {
        foreach (preg_split('/(?<=[.!?\n])/u', $text) ?: [] as $sentence) {
            $fold = Phrase::fold($sentence);
            if (! str_contains($sentence, '?') && array_filter(self::SAYS, fn (string $says): bool => preg_match($says, $fold) === 1) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<ChatRound>  $rounds */
    private static function repeats(array $rounds): bool
    {
        $now = $rounds[0] ?? null;
        if ($now === null || ! $now->afterAi()) {
            return false;
        }
        $text = self::plain($now);
        $since = $now->in[0]->created_at?->copy()->subHours(self::SAME_HOURS);
        if (strlen($text) < self::SHORT) {
            return false;
        }
        $same = array_filter($rounds, fn (ChatRound $r): bool => $r === $now || ($r->in[0]->created_at >= $since && self::alike($text, self::plain($r))));
        $fast = array_filter($same, fn (ChatRound $r): bool => $r->out === [] || $r->seconds() <= self::SAME_SECONDS);

        return count($same) >= self::SAME_TIMES || (strlen($text) >= self::LONG && count($fast) >= self::SAME_FAST_TIMES)
            || (count($same) > 1 && self::announces($now->answered()));
    }

    /** @param  list<ChatRound>  $rounds */
    private static function rushes(array $rounds): bool
    {
        $last = array_slice($rounds, 0, self::FAST_ROUNDS);

        return count($last) === self::FAST_ROUNDS && array_filter($last, fn (ChatRound $r): bool => ! self::fast($r)) === [];
    }

    /** Escrito (no dictado en una nota de voz) después de la IA, y más rápido de lo que se alcanza a teclear. */
    private static function fast(ChatRound $round): bool
    {
        $seconds = $round->seconds();
        $payload = (array) $round->in[0]->payload;
        $text = is_string($payload['text'] ?? null) ? $payload['text'] : '';

        return $seconds !== null && $round->afterAi() && ($payload['type'] ?? 'text') === 'text' && ! isset($payload['button_payload'])
            && mb_strlen($text) >= self::FAST_LETTERS && mb_strlen($text) / max(1, $seconds) >= self::FAST_PER_SECOND;
    }

    private static function plain(ChatRound $round): string
    {
        $texts = array_map(fn (Message $m): string => is_string(((array) $m->payload)['text'] ?? null) ? ((array) $m->payload)['text'] : '', $round->in);

        return mb_substr(trim((string) preg_replace('/[^a-z]+/', ' ', Phrase::fold(implode(' ', $texts)))), 0, 600);
    }

    private static function alike(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (abs(strlen($a) - strlen($b)) > strlen($a) * 0.2) {
            return false;
        }
        similar_text($a, $b, $percent);

        return $percent >= self::SAME;
    }
}
