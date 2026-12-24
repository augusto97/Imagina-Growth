<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Data\SheetColumn;

/** Una columna que se puede guardar en una hoja: su clave, el título que lleva y cómo se ve. `chosen`: viene elegida de fábrica. */
final class ExportColumn
{
    /** La primera de todas: por ella se encuentra la fila aunque la persona ordene la hoja. Nunca se corrige. */
    public const CODE = 'code';

    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly string $kind = 'text',
        public readonly bool $chosen = false,
        public readonly int $decimals = 0,
    ) {}

    public static function code(): self
    {
        return new self(self::CODE, (string) __('sheets.code'), 'text', true);
    }

    /** @return array{key: string, title: string, kind: string, decimals: int} como queda en `sheet_links.columns` */
    public function toArray(): array
    {
        return ['key' => $this->key, 'title' => $this->title, 'kind' => $this->kind, 'decimals' => $this->decimals];
    }

    /** @param array<string, mixed> $saved */
    public static function sheet(array $saved): SheetColumn
    {
        return new SheetColumn((string) ($saved['title'] ?? ''), (string) ($saved['kind'] ?? 'text'), (int) ($saved['decimals'] ?? 0));
    }
}
