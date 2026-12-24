<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

/**
 * Lo que hace falta ver de una pestaña antes de escribir en ella: sus primeras filas, donde están los títulos, y una columna completa
 * (la del código), de arriba abajo. Una posición que falta es una celda vacía.
 */
final class SheetGlance
{
    /**
     * @param  list<list<string>>  $head
     * @param  array<int, string>  $column  por el número de la fila, solo las que tienen algo escrito
     */
    public function __construct(public readonly array $head, public readonly array $column = []) {}
}
