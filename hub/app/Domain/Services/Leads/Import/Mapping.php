<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/** Qué columna trae cada cosa, ya decidido por la persona. */
final class Mapping
{
    /** @param  array<string, list<int>>  $at */
    private function __construct(private readonly array $at) {}

    /** @param  list<string>  $columns  qué es cada columna, en su orden */
    public static function from(array $columns): self
    {
        $at = [];
        foreach ($columns as $i => $field) {
            $at[$field][] = $i;
        }

        return new self($at);
    }

    public function has(string $field): bool
    {
        return isset($this->at[$field]);
    }

    /** @return list<int> */
    public function columns(string $field): array
    {
        return $this->at[$field] ?? [];
    }

    /** @param  array<int, string>  $cells */
    public function one(array $cells, string $field): string
    {
        return $this->all($cells, $field)[0] ?? '';
    }

    /**
     * Lo que trae esa fila en las columnas de ese campo, sin las vacías.
     *
     * @param  array<int, string>  $cells
     * @return list<string>
     */
    public function all(array $cells, string $field): array
    {
        $found = [];
        foreach ($this->at[$field] ?? [] as $i) {
            if (isset($cells[$i])) {
                $found[] = $cells[$i];
            }
        }

        return $found;
    }
}
