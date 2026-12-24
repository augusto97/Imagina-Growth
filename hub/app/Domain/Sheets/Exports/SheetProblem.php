<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use RuntimeException;

/**
 * La hoja se puede abrir, pero así como está no se puede escribir en ella sin el riesgo de poner algo donde no va:
 *
 * - `column_missing`: un título que ya no está (`detail`, cuál).
 * - `column_twice`: dos columnas se llaman igual.
 * - `full`: la pestaña llegó al tope de filas.
 */
final class SheetProblem extends RuntimeException
{
    public const REASONS = ['column_missing', 'column_twice', 'full'];

    public function __construct(public readonly string $reason, public readonly ?string $detail = null)
    {
        parent::__construct('La hoja no se puede usar así: '.$reason);
    }
}
