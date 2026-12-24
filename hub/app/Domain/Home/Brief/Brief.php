<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

/** «Para hoy» de una persona (0.89.0): los tres primeros, los demás en su orden y lo que solo va en el aviso de la mañana. Lo arma `MorningBrief`. */
final readonly class Brief
{
    /**
     * @param  list<BriefPoint>  $top  hasta tres, de grupos distintos
     * @param  list<BriefPoint>  $more  «Ver los otros»
     * @param  list<BriefPoint>  $noticeOnly  en el Inicio ya se ven en otra parte
     * @param  array<string, string>  $requested  los que alguien le dejó a quien administra: clave del punto => quién (`users.id`)
     */
    public function __construct(public array $top, public array $more = [], public array $noticeOnly = [], public array $requested = []) {}

    /** @return list<BriefPoint> los del Inicio, en orden */
    public function all(): array
    {
        return [...$this->top, ...$this->more];
    }

    /** @return list<BriefPoint> los del aviso de la mañana: los tres primeros y lo que en el Inicio ya dice otra tarjeta, en el mismo orden */
    public function notice(): array
    {
        $points = [...$this->noticeOnly, ...$this->top];
        usort($points, MorningBrief::compare(...));

        return $points;
    }

    public function find(string $key): ?BriefPoint
    {
        foreach ([...$this->all(), ...$this->noticeOnly] as $point) {
            if ($point->key === $key) {
                return $point;
            }
        }

        return null;
    }
}
