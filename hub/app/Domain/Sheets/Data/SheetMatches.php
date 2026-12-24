<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

/**
 * Lo que se encontró en una hoja (`Sheets\Support\SheetSearch`): cómo coincidió, qué filas de la tabla y cuántas hay en total.
 *
 * `equal` y `contains` son lo que se buscaba. `similar` no: comparten palabras, y solo sirven para preguntar «¿será esta?».
 */
final class SheetMatches
{
    /**
     * @param  'equal'|'contains'|'similar'|'none'  $level
     * @param  list<int>  $items  posiciones en `SheetTable::$items`, de la mejor a la peor
     */
    public function __construct(public readonly string $level, public readonly array $items = [], public readonly int $total = 0) {}

    public function found(): bool
    {
        return $this->level === 'equal' || $this->level === 'contains';
    }
}
