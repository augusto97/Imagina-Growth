<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Mcp;

use App\Domain\Intelligence\Ai\Support\AiDeadline;

/**
 * Hasta cuándo se espera a una app (0.90.0): un solo plazo para todo lo que haga falta (saludar, pedir y leer la respuesta), aunque la app
 * mande señales de vida mientras tanto. Dentro de una respuesta del agente, nunca pasa del plazo de esa respuesta.
 */
final class Deadline
{
    /** Con menos que esto no se empieza nada: no alcanza a terminar. */
    private const LEAST = 0.2;

    private function __construct(private readonly float $until) {}

    public static function in(float $seconds): self
    {
        return new self(microtime(true) + AiDeadline::clamp($seconds));
    }

    /** Lo que queda. @throws AppError si ya no alcanza */
    public function left(): float
    {
        $left = $this->until - microtime(true);

        return $left >= self::LEAST ? $left : throw new AppError('timeout');
    }

    public function passed(): bool
    {
        return $this->until - microtime(true) < self::LEAST;
    }
}
