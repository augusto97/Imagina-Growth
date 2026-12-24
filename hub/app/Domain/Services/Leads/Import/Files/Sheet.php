<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import\Files;

use App\Domain\Contacts\Support\XlsxReader;
use Closure;
use Generator;

/**
 * Una hoja de un archivo de otro programa: cómo se llama, los títulos de sus columnas y sus filas, con el número que tienen allá. Las
 * filas se leen una por una, así una hoja grande no se guarda en memoria.
 */
final class Sheet
{
    /** Entre cuántas filas del comienzo se buscan los títulos: muchos reportes traen antes el nombre y las fechas. */
    private const HEAD = 15;

    private const HEADER_LENGTH = 120;

    /** Lo que un programa escribe cuando no hay nada. */
    private const NOTHING = '/^([-–—.]+|#?[Nn]\/[Aa]|null|NULL|None|NaN|undefined|\((en blanco|vac[ií]o|sin datos?|blank|empty|no value)\))$/u';

    /**
     * @param  list<string>  $headers
     * @param  int  $after  la última fila antes de los datos
     * @param  Closure(): Generator<int, array<int, string>>  $source  las celdas con dato de cada fila
     */
    private function __construct(public readonly string $name, public readonly array $headers, public readonly bool $untitled, private readonly int $after, private readonly Closure $source) {}

    /**
     * La hoja, con sus títulos encontrados; null si no trae nada escrito.
     *
     * @param  Closure(): Generator<int, array<int, string>>  $source
     */
    public static function from(string $name, Closure $source): ?self
    {
        $head = [];
        foreach ($source() as $line => $cells) {
            $cells = self::clean($cells);
            if ($cells === []) {
                continue;
            }
            $head[$line] = $cells;
            if (count($head) === self::HEAD) {
                break;
            }
        }
        if ($head === []) {
            return null;
        }
        // Los títulos son la primera fila casi tan ancha como la más ancha: antes puede venir «Reporte de ventas» o el rango de fechas.
        $widest = max(array_map(count(...), $head));
        $at = array_key_first($head);
        foreach ($head as $line => $cells) {
            if (count($cells) >= max(1, (int) ceil($widest * 0.6))) {
                $at = $line;
                break;
            }
        }
        // Una hoja sin títulos: la primera fila ya trae un correo, un teléfono o una fecha. Las columnas se llaman por su letra.
        $untitled = array_filter($head[$at], fn (string $cell) => preg_match('/^[^\s@]+@[^\s@]+\.[a-z]{2,}$/i', $cell) === 1 || preg_match('/^\+?[\d\s().\-]{7,}$/', $cell) === 1) !== [];
        $width = max(array_map(fn (array $cells) => (int) max(array_keys($cells)), $head)) + 1;

        return new self($name, self::headers($untitled ? [] : $head[$at], $width), $untitled, $untitled ? $at - 1 : $at, $source);
    }

    /** @return Generator<int, array<int, string>> número de la fila en su archivo → celdas con dato (0 = la primera columna) */
    public function rows(): Generator
    {
        foreach (($this->source)() as $line => $cells) {
            if ($line > $this->after) {
                $cells = self::clean($cells);
                if ($cells !== []) {
                    yield $line => $cells;
                }
            }
        }
    }

    /** @return list<array<int, string>> las primeras filas, para saber de qué es la hoja */
    public function sample(int $rows): array
    {
        $sample = [];
        foreach ($this->rows() as $cells) {
            $sample[] = $cells;
            if (count($sample) === $rows) {
                break;
            }
        }

        return $sample;
    }

    /**
     * Las celdas con algo escrito («N/A» y «-» son un vacío): sin espacios de sobra ni la envoltura con la que algunos programas guardan un teléfono para que Excel
     * no lo cambie (`="+57…"` y el apóstrofo del comienzo). Lo demás queda igual: una fórmula es solo texto, aquí nada se calcula.
     *
     * @param  array<int, string>  $cells
     * @return array<int, string>
     */
    private static function clean(array $cells): array
    {
        $clean = [];
        foreach ($cells as $i => $cell) {
            $cell = trim(str_replace(["\u{A0}", "\u{202F}", "\u{200B}", "\u{FEFF}", "\r\n", "\r"], [' ', ' ', '', '', "\n", "\n"], $cell));
            if ($cell !== '' && ($cell[0] === '=' || $cell[0] === "'")) {
                $cell = trim((string) preg_replace(['/^="([^"]*)"$/s', "/^'(?=[=+\-@])/"], ['$1', ''], $cell));
            }
            if ($cell !== '' && preg_match(self::NOTHING, $cell) !== 1) {
                $clean[$i] = $cell;
            }
        }

        return $clean;
    }

    /**
     * Un título por columna: el vacío se llama «Columna B» y el repetido suma «(2)».
     *
     * @param  array<int, string>  $cells
     * @return list<string>
     */
    private static function headers(array $cells, int $width): array
    {
        $headers = [];
        $seen = [];
        for ($i = 0; $i < $width; $i++) {
            $name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $cells[$i] ?? '')), 0, self::HEADER_LENGTH);
            $name = $name !== '' ? $name : __('Columna :c', ['c' => XlsxReader::letters($i)]);
            $key = mb_strtolower($name);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $headers[] = $seen[$key] > 1 ? "{$name} ({$seen[$key]})" : $name;
        }

        return $headers;
    }
}
