<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

/** Un archivo de Google Sheets: `url` lo abre en otra pestaña. */
final class SheetFile
{
    /** @param list<SheetTab> $tabs */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $url,
        public readonly array $tabs,
    ) {}

    public function tab(int $id): ?SheetTab
    {
        foreach ($this->tabs as $tab) {
            if ($tab->id === $id) {
                return $tab;
            }
        }

        return null;
    }
}
