<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/** Lo que se sabe de una hoja ya leída: sus columnas, cuántas filas trae, cómo quedaron guardadas y qué parece ser cada columna. */
final class SheetFacts
{
    /**
     * @param  string  $name  el archivo o la hoja de la que salió
     * @param  list<array{name: string, filled: int, examples: list<string>}>  $columns
     * @param  list<string>  $guess  qué es cada columna, reconocido
     * @param  list<int>  $parts  la última fila de cada parte guardada (`StoredRows`)
     * @param  list<array{name: string, from: int}>  $sheets  las hojas que se juntaron y desde qué número van sus filas
     */
    public function __construct(
        public readonly string $name,
        public readonly array $columns,
        public readonly array $guess,
        public readonly array $parts,
        public readonly array $sheets,
        public readonly int $rows,
        public readonly bool $truncated,
        public readonly bool $untitled,
    ) {}

    public static function from(mixed $data): ?self
    {
        if (! is_array($data) || ! isset($data['columns'], $data['parts'])) {
            return null;
        }

        return new self((string) $data['name'], $data['columns'], $data['guess'], $data['parts'], $data['sheets'], (int) $data['rows'], (bool) $data['truncated'], (bool) $data['untitled']);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @return list<string> */
    public function headers(): array
    {
        return array_map(fn (array $column) => $column['name'], $this->columns);
    }

    /** El número que tiene esa fila en su archivo: «12» o, si se juntaron varias hojas, «Ventas 2025 · 12». */
    public function place(int $line): string
    {
        $sheet = null;
        foreach ($this->sheets as $candidate) {
            if ($candidate['from'] < $line) {
                $sheet = $candidate;
            }
        }

        return $sheet === null || count($this->sheets) < 2 ? (string) $line : $sheet['name'].' · '.($line - $sheet['from']);
    }
}
