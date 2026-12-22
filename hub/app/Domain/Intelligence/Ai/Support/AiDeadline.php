<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

/**
 * Hasta cuándo puede esperar a la IA el trabajo que corre ahora (0.77.0). Una respuesta del agente son varias llamadas
 * con sus reintentos: el plazo es uno para todas, así el trabajo de la cola no muere a mitad y queda tiempo para pasar
 * el chat a una persona. Sin plazo, cada llamada espera lo suyo (`forTokens`).
 */
final class AiDeadline
{
    /** Tokens por segundo de un modelo lento: una respuesta larga necesita más que el tiempo base. */
    private const SLOW_TOKENS_PER_SECOND = 40;

    private static ?float $until = null;

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function within(float $seconds, callable $fn): mixed
    {
        $previous = self::$until;
        $until = microtime(true) + $seconds;
        self::$until = $previous === null ? $until : min($previous, $until);
        try {
            return $fn();
        } finally {
            self::$until = $previous;
        }
    }

    /** Lo que puede tardar una llamada: `$seconds`, o lo que quede del plazo (0 si ya se acabó). */
    public static function clamp(float $seconds): float
    {
        return self::$until === null ? $seconds : max(0.0, min($seconds, self::$until - microtime(true)));
    }

    /** El tiempo de una llamada según lo largo que puede ser su respuesta: nunca menos que `igr-ai.timeout`. */
    public static function forTokens(int $maxTokens): float
    {
        return max((float) config('igr-ai.timeout', 60), $maxTokens / self::SLOW_TOKENS_PER_SECOND);
    }
}
