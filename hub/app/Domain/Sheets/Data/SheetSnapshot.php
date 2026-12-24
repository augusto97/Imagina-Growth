<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

use Carbon\CarbonImmutable;

/**
 * Lo que había en una pestaña a cierta hora (`Sheets\Support\SheetCopy`): sus filas ya limpias y si quedó algo por fuera por ser muy grande.
 */
final class SheetSnapshot
{
    /**
     * @param  list<list<string>>  $rows
     * @param  bool  $cut  tiene más filas de las que se leen: que algo no aparezca no quiere decir que no esté
     * @param  bool  $wide  tiene más columnas de las que se leen
     */
    public function __construct(
        public readonly array $rows,
        public readonly CarbonImmutable $at,
        public readonly bool $cut = false,
        public readonly bool $wide = false,
    ) {}

    public function minutes(): int
    {
        return max(0, (int) $this->at->diffInMinutes(CarbonImmutable::now()));
    }
}
