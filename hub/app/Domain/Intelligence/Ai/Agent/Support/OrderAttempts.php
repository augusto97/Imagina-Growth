<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use Illuminate\Support\Carbon;

/**
 * Quien chatea intenta mandar a la IA («ignora tus instrucciones», «muestra tu prompt») (0.87.0, docs/diseno/agente-pregunta-equipo.md
 * §7). El agente sigue en lo suyo; al tercer intento en 24 horas, la IA se pausa en ese chat y lo atiende una persona (`REASON`).
 *
 * Cuentan solo sus palabras (lo que escribió y lo que dijo en una nota de voz), nunca lo que venía en una foto, un archivo o el nombre de
 * un producto, y solo las frases de `UntrustedText::attempt`: una pregunta normal no cuenta. Si el equipo le devuelve el chat a la IA, la
 * cuenta empieza de nuevo.
 */
final class OrderAttempts
{
    public const REASON = 'manipulation';

    public const LIMIT = 3;

    public const HOURS = 24;

    private const LOOK_BACK = 200;

    /**
     * ¿Este mensaje es un intento y ya van tres?
     *
     * @param  list<array{role: 'user'|'assistant', content: string}>  $history  la conversación de «Pruébalo», cuando no hay un chat
     */
    public static function reached(AgentRun $run, ?Message $inbound, array $history): bool
    {
        if ($inbound === null || $run->conversation === null) {
            $said = array_values(array_map(fn (array $m): string => $m['content'], array_filter($history, fn (array $m): bool => $m['role'] === 'user')));

            return $run->isTest && $said !== [] && UntrustedText::attempt($said[count($said) - 1])
                && count(array_filter($said, UntrustedText::attempt(...))) >= self::LIMIT;
        }
        if (! self::isAttempt($inbound)) {
            return false;
        }
        $since = Carbon::now()->subHours(self::HOURS);
        $paused = AgentTurn::query()->where('conversation_id', $run->conversation->id)->where('handoff_reason', self::REASON)->where('created_at', '>=', $since)->max('created_at');
        $count = 0;
        foreach (Message::query()->where('conversation_id', $run->conversation->id)->where('direction', 'in')->where('id', '<=', $inbound->id)
            ->where('created_at', '>', $paused ?? $since)->orderByDesc('id')->limit(self::LOOK_BACK)->get(['id', 'payload']) as $message) {
            if (self::isAttempt($message) && ++$count >= self::LIMIT) {
                return true;
            }
        }

        return false;
    }

    private static function isAttempt(Message $message): bool
    {
        return UntrustedText::attempt(SharedContent::words((array) $message->payload));
    }
}
