<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

/**
 * Lo que se escribe de una vez en una pestaña: celdas que se corrigen y filas que se agregan al final.
 *
 * Un valor es un texto, un número, sí o no, una `SheetDate` o null. En una fila nueva, null deja la celda como está (así se salta una
 * columna de la persona); en una corrección, la vacía.
 *
 * Al corregir nunca se toca el formato de la celda. Al agregar tampoco: la columna ya tiene el suyo (`SheetColumn`). Con
 * `styled`, para una hoja que no hizo la app, cada celda nueva dice cómo se ve: sin eso, una fecha se vería como «46380,43». Con
 * `looks`, además, lo dice la columna y no el valor: también la celda que hoy queda vacía, para cuando se llene.
 */
final class SheetChanges
{
    /**
     * @param  list<SheetCell>  $cells
     * @param  list<list<string|int|float|bool|SheetDate|null>>  $rows
     * @param  array<int, SheetColumn>  $looks  cómo se ve cada columna de las filas nuevas, por su número (con `styled`)
     */
    public function __construct(public readonly array $cells = [], public readonly array $rows = [], public readonly bool $styled = false, public readonly array $looks = []) {}

    public function isEmpty(): bool
    {
        return $this->cells === [] && $this->rows === [];
    }
}
