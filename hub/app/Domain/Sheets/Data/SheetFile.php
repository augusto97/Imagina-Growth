<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Data;

/**
 * Un archivo de Google Sheets: `url` lo abre en otra pestaña. `tabs` son las que se ven, para elegir una; `hidden`, las que la persona ocultó:
 * siguen ahí y `tab()` las encuentra, para no dar por borrada la que se ocultó después de empezar a usarla.
 */
final class SheetFile
{
    /**
     * @param  list<SheetTab>  $tabs
     * @param  list<SheetTab>  $hidden
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $url,
        public readonly array $tabs,
        public readonly array $hidden = [],
    ) {}

    public function tab(int $id): ?SheetTab
    {
        foreach ([...$this->tabs, ...$this->hidden] as $tab) {
            if ($tab->id === $id) {
                return $tab;
            }
        }

        return null;
    }
}
