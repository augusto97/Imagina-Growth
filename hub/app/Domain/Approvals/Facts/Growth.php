<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Facts;

/**
 * Cuándo son muchas más personas de las que alguien aprobó (0.94.0): **más de una cuarta parte y más de 50**. Un grupo cambia solo cada día, así
 * que un poco más no molesta a nadie; el doble, sí. Con menos personas la campaña sale igual. El costo, que es un estimado, sigue la misma
 * regla: una cuarta parte más y más de lo que cuestan 50 mensajes.
 */
final class Growth
{
    public const RATIO = 0.25;

    public const PEOPLE = 50;

    /**
     * @param  array{people: int|null, cost: float|null}  $seen  lo que aprobó
     * @param  array{people: int|null, cost: float|null}  $now  lo que hay ahora
     * @return array{people?: array{0: int, 1: int}, cost?: array{0: float, 1: float}}|null null si no creció tanto
     */
    public static function of(array $seen, array $now): ?array
    {
        $grew = [];
        if ($seen['people'] !== null && $now['people'] !== null && $now['people'] - $seen['people'] > self::PEOPLE && $now['people'] > $seen['people'] * (1 + self::RATIO)) {
            $grew['people'] = [$seen['people'], $now['people']];
        }
        $each = $now['cost'] !== null && ($now['people'] ?? 0) > 0 ? $now['cost'] / $now['people'] : 0.0;
        if ($seen['cost'] !== null && $seen['cost'] > 0 && $now['cost'] !== null && self::PEOPLE * $each < $now['cost'] - $seen['cost'] && $now['cost'] > $seen['cost'] * (1 + self::RATIO)) {
            $grew['cost'] = [$seen['cost'], $now['cost']];
        }

        return $grew === [] ? null : $grew;
    }
}
