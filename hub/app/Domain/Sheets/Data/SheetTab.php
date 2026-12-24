<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

/** Una pestaña: `id` es su número, que no cambia al renombrarla. `rows` y `columns` son su tamaño, no lo que tiene escrito. */
final class SheetTab
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $rows,
        public readonly int $columns,
    ) {}
}
