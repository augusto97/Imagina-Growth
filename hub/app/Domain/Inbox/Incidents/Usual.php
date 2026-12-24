<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Incidents;

/** Cuántas personas escriben por eso un día cualquiera a esta hora (0.93.0) y si lo de ahora se sale de lo normal. */
final class Usual
{
    /** Con menos horas para comparar, el negocio es nuevo y no se sabe qué es normal. */
    public const KNOWN_WINDOWS = 5;

    /** Un negocio nuevo solo se entera de lo que falla, y con más gente. */
    private const MIN_NEW = 8;

    private const TIMES = 3;

    private const OVER_PEAK = 5;

    /**
     * Lo que preguntan muchos es noticia si además es una parte de los chats así de veces más grande: un día con diez veces más gente trae diez
     * veces las preguntas de siempre. Lo que falla no lo mira: que le falle a diez veces más personas se quiere saber ese día también.
     */
    private const SHARE = 2.0;

    /**
     * @param  float  $people  lo normal
     * @param  int  $peak  la hora en la que más escribieron por eso
     * @param  float  $share  qué parte de los que escribieron preguntaba eso (0 a 1); 0 si fueron muy pocos para saberlo
     * @param  int  $windows  con cuántas horas se comparó
     */
    public function __construct(public readonly float $people, public readonly int $peak, public readonly float $share, public readonly int $windows) {}

    /** Desde cuántas personas ya no es lo de siempre. */
    public function needs(bool $failing): int
    {
        $least = $this->windows < self::KNOWN_WINDOWS ? self::MIN_NEW : ($failing ? IncidentGroups::MIN_FAILING : IncidentGroups::MIN_ASKING);

        return max($least, (int) ceil($this->people * self::TIMES), $this->peak > 0 ? $this->peak + self::OVER_PEAK : 0);
    }

    public function unusual(int $people, int $writers, bool $failing): bool
    {
        if ($people < $this->needs($failing)) {
            return false;
        }

        return $failing || ($this->windows >= self::KNOWN_WINDOWS && $people / max(1, $writers) >= $this->share * self::SHARE);
    }
}
