<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Data\SheetDate;

/**
 * Lo que dice hoy un registro, columna por columna. `enters`: ¿entra a la hoja si todavía no está? Uno que ya está se sigue corrigiendo
 * aunque hoy no entraría (un pedido devuelto, un cliente interesado que pasó a otro embudo).
 */
final class ExportRecord
{
    /** @param array<string, string|int|float|bool|SheetDate|null> $values por la clave de la columna */
    public function __construct(public readonly array $values, public readonly ?string $contactId, public readonly bool $enters) {}
}
