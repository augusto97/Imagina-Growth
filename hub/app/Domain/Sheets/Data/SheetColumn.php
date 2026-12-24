<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

/**
 * Una columna de una pestaña que crea la app: su título y cómo se ve lo que se escriba debajo. El formato queda puesto en la columna
 * entera al crearla: si la persona lo cambia después, se respeta.
 */
final class SheetColumn
{
    public const KINDS = ['text', 'number', 'money', 'date', 'datetime'];

    /** @param int $decimals los de la moneda (`money`) */
    public function __construct(public readonly string $title, public readonly string $kind = 'text', public readonly int $decimals = 0) {}
}
