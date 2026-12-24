<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

/** Una celda que se corrige: fila y columna desde cero (la fila 0 es la de los títulos) y lo que queda; null la vacía. */
final class SheetCell
{
    public function __construct(public readonly int $row, public readonly int $column, public readonly string|int|float|bool|SheetDate|null $value) {}
}
