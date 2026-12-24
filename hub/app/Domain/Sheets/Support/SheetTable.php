<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Support;

/**
 * Una pestaña como la escribió una persona, leída como tabla (0.90.0, docs/diseno/conexiones-abiertas.md §2.3): dónde están los títulos,
 * qué columnas hay y qué filas son de verdad un producto, un servicio o un cliente.
 *
 * - **Los títulos** pueden no estar arriba: debajo del nombre del negocio, de una fecha o de filas vacías. Se busca la primera fila que
 *   parece de títulos, o la que dijo la persona. Ya elegidas las columnas, manda su título: si alguien pone una fila encima o cambia el
 *   orden, se encuentran igual.
 * - **Una sección** («CEMENTOS», sola en su fila) no es un producto, pero dice de qué son los que siguen.
 * - **Celdas unidas, o un nombre que se escribió una sola vez**: Google da el texto solo en la primera fila. Las de abajo recuerdan el de
 *   arriba (`above`), y solo vale para encontrarlas y nombrarlas: un precio vacío es un precio que no está.
 * - Dos columnas con el mismo título se distinguen por cuál es (`n` de `of`) y por su letra. Si cambia cuántas hay, ya no se sabe cuál era la
 *   elegida y no se adivina: podría ser una que la persona dejó por fuera. Una sin título no se puede elegir: no hay con qué nombrarla, ni para
 *   la persona ni para el agente.
 */
final class SheetTable
{
    /** Hasta qué fila puede estar la de los títulos al elegir la hoja. */
    public const HEADER_ROWS = 30;

    /** Y hasta cuál se buscan los de una ya elegida, si alguien puso filas encima. */
    private const MOVED_ROWS = 60;

    /** Cuánto del ancho de la tabla tiene que tener título. */
    private const TITLED = 0.6;

    private const TITLE_MAX = 80;

    /**
     * @param  int  $header  la fila de los títulos, desde cero
     * @param  bool  $titled  ¿parece de títulos? Si no, la primera fila ya es un dato
     * @param  list<array{index: int, letter: string, title: string, n: int, of: int, filled: int}>  $columns  las que tienen algo
     * @param  list<array{row: int, cells: list<string>, above: array<int, string>, section: array{text: string, column: int}|null, maybe: bool}>  $items
     *                                                                                                                                                     `maybe`: está sola en su fila y puede ser una sección
     */
    private function __construct(
        public readonly int $header,
        public readonly bool $titled,
        public readonly array $columns,
        public readonly array $items,
    ) {}

    /**
     * @param  list<list<string>>  $rows  como las da `SheetsApi::rows`
     * @param  int|null  $header  la fila que dijo la persona
     * @param  list<array{title: string, n: int}>  $needed  las columnas que ya se eligieron
     */
    public static function read(array $rows, ?int $header = null, array $needed = []): self
    {
        $rows = array_map(fn (array $row): array => array_map(SheetText::cell(...), $row), $rows);
        [$at, $titled] = $needed !== [] ? [self::moved($rows, $header, $needed), true] : self::header($rows, $header);
        if ($at === null) {
            return new self(0, false, [], []);
        }
        $columns = self::columnsOf($rows, $at);

        return new self($at, $titled, $columns, self::itemsOf($rows, $at));
    }

    public function isEmpty(): bool
    {
        return $this->columns === [];
    }

    /** La posición de una columna por su título y, si hay varias iguales, por cuál es. */
    public function column(string $title, int $n = 1): ?int
    {
        $wanted = SheetText::title($title);
        foreach ($this->columns as $c) {
            if ($c['title'] !== '' && $c['n'] === $n && SheetText::title($c['title']) === $wanted) {
                return $c['index'];
            }
        }

        return null;
    }

    /**
     * Dónde están las columnas elegidas, en su orden; o el título de la primera que ya no está (`column`) o de la que ahora hay más o menos
     * que antes (`repeated`).
     *
     * @param  list<array{title: string, n: int, of: int}>  $needed
     * @return array{at: list<int>, problem: 'column'|'repeated'|null, title: string}
     */
    public function place(array $needed): array
    {
        $at = [];
        foreach ($needed as $c) {
            $title = SheetText::title($c['title']);
            $count = count(array_filter($this->columns, fn (array $o): bool => $o['title'] !== '' && SheetText::title($o['title']) === $title));
            $index = $this->column($c['title'], $c['n']);
            if ($count !== $c['of'] || $index === null) {
                return ['at' => [], 'problem' => $count === 0 ? 'column' : 'repeated', 'title' => $c['title']];
            }
            $at[] = $index;
        }

        return ['at' => $at, 'problem' => null, 'title' => ''];
    }

    /** El nombre de una fila en esa columna: lo escrito en ella o, si está vacía, lo de arriba. */
    public function name(int $item, int $column): string
    {
        $row = $this->items[$item] ?? null;
        $own = $row['cells'][$column] ?? '';

        return $own !== '' ? $own : ($row['above'][$column] ?? '');
    }

    /** A, B… Z, AA: como la nombra la hoja. */
    public static function letter(int $index): string
    {
        $out = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $out = chr(65 + ($n - 1) % 26).$out;
        }

        return $out;
    }

    /**
     * @param  list<list<string>>  $rows
     * @return array{0: int|null, 1: bool}
     */
    private static function header(array $rows, ?int $chosen): array
    {
        $top = array_slice($rows, 0, self::HEADER_ROWS);
        $filled = array_map(fn (array $row): int => count(array_filter($row, fn (string $c): bool => $c !== '')), $top);
        $width = $filled === [] ? 0 : max($filled);
        if ($width === 0) {
            return [null, false];
        }
        $enough = max(1, (int) ceil($width * self::TITLED));
        $looks = fn (int $i): bool => self::titles($top[$i]) >= $enough && self::titles($top[$i]) >= $filled[$i] * 0.8;
        if ($chosen !== null && ($filled[$chosen] ?? 0) > 0) {
            return [$chosen, $looks($chosen)];
        }
        foreach (array_keys($top) as $i) {
            if ($looks($i)) {
                return [$i, true];
            }
        }
        // Ninguna parece de títulos: la primera que tiene más de una celda (o la primera con algo).
        foreach ([min(2, $width), 1] as $least) {
            foreach ($filled as $i => $count) {
                if ($count >= $least) {
                    return [$i, self::titles($top[$i]) === $count];
                }
            }
        }

        return [null, false];
    }

    /**
     * Dónde quedaron los títulos que ya se conocían: la fila de siempre, la que los tenga todos o la que tenga más.
     *
     * @param  list<list<string>>  $rows
     * @param  list<array{title: string, n: int}>  $needed
     */
    private static function moved(array $rows, ?int $header, array $needed): ?int
    {
        $wanted = [];
        foreach ($needed as $c) {
            $title = SheetText::title($c['title']);
            $wanted[$title] = max($wanted[$title] ?? 0, $c['n']);
        }
        $score = function (int $i) use ($rows, $wanted): int {
            $here = array_count_values(array_filter(array_map(SheetText::title(...), $rows[$i]), fn (string $t): bool => $t !== ''));

            return (int) array_sum(array_map(fn (string $title, int $n): int => min($n, $here[$title] ?? 0), array_map(strval(...), array_keys($wanted)), $wanted));
        };
        $all = (int) array_sum($wanted);
        $best = null;
        $most = 0;
        foreach (array_unique([$header ?? 0, ...array_keys(array_slice($rows, 0, self::MOVED_ROWS))]) as $i) {
            $found = isset($rows[$i]) ? $score($i) : 0;
            if ($found === $all) {
                return $i;
            }
            if ($found > $most) {
                [$best, $most] = [$i, $found];
            }
        }

        return $best ?? self::header($rows, $header)[0];
    }

    /**
     * Cuántas celdas de la fila sirven de título: un texto corto, no un precio, una fecha ni un número.
     *
     * @param  list<string>  $row
     */
    private static function titles(array $row): int
    {
        return count(array_filter($row, fn (string $c): bool => $c !== '' && mb_strlen($c) <= self::TITLE_MAX && preg_match('/\pL{2,}/u', $c) === 1
            && preg_match('/^(?:\$|us\$|cop|mxn|usd)?\s*\d[\d.,\/\s:-]*(?:%|cop|mxn|usd)?$/iu', $c) !== 1));
    }

    /**
     * @param  list<list<string>>  $rows
     * @return list<array{index: int, letter: string, title: string, n: int, of: int, filled: int}>
     */
    private static function columnsOf(array $rows, int $header): array
    {
        $width = max([0, ...array_map('count', $rows)]);
        $filled = array_fill(0, $width, 0);
        foreach (array_slice($rows, $header + 1) as $row) {
            foreach ($row as $i => $cell) {
                $filled[$i] += $cell !== '' ? 1 : 0;
            }
        }
        $times = array_count_values(array_map(SheetText::title(...), $rows[$header]));
        $seen = [];
        $out = [];
        for ($i = 0; $i < $width; $i++) {
            $title = mb_substr($rows[$header][$i] ?? '', 0, self::TITLE_MAX);
            if ($title === '' && $filled[$i] === 0) {
                continue;
            }
            $key = SheetText::title($title);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $out[] = ['index' => $i, 'letter' => self::letter($i), 'title' => $title, 'n' => $title === '' ? 1 : $seen[$key], 'of' => $title === '' ? 1 : ($times[$key] ?? 1), 'filled' => $filled[$i]];
        }

        return $out;
    }

    /**
     * @param  list<list<string>>  $rows
     * @return list<array{row: int, cells: list<string>, above: array<int, string>, section: array{text: string, column: int}|null, maybe: bool}>
     */
    private static function itemsOf(array $rows, int $header): array
    {
        $titles = array_map(SheetText::title(...), $rows[$header]);
        $named = count(array_filter($titles, fn (string $t): bool => $t !== ''));
        $body = array_slice($rows, $header + 1, null, true);
        $texts = self::texts($body);
        $out = [];
        $section = null;
        $afterBlank = false;
        $above = [];
        foreach ($body as $at => $row) {
            $cells = array_filter($row, fn (string $c): bool => $c !== '');
            if ($cells === []) {
                $afterBlank = true;
                $above = [];

                continue;
            }
            // Los títulos otra vez, al comenzar otra sección o en otra hoja impresa.
            $again = count(array_filter(array_keys($cells), fn (int $i): bool => ($titles[$i] ?? '') !== '' && SheetText::title($cells[$i]) === $titles[$i]));
            if ($again >= 2 && $again >= count($cells) * self::TITLED) {
                $above = [];

                continue;
            }
            $maybe = false;
            if (count($cells) === 1 && $named > 1 && $texts !== null) {
                $column = (int) array_key_first($cells);
                $text = $cells[$column];
                $alone = preg_match('/\pL{3,}/u', $text) === 1;
                // Donde los demás tienen un texto también puede ser un producto al que le falta lo demás: solo es una sección si va en
                // mayúsculas y los productos no. Después de una fila vacía queda la duda, y se dice.
                if ($alone && (! isset($texts[$column]) || (! $texts[$column] && mb_strtoupper($text) === $text) || str_ends_with($text, ':'))) {
                    $section = ['text' => rtrim($text, ': '), 'column' => $column];
                    $afterBlank = false;
                    $above = [];

                    continue;
                }
                $maybe = $alone && $afterBlank;
                if ($maybe) {
                    $section = null;
                }
            }
            $afterBlank = false;
            // Una fila de puros números debajo de la última es casi siempre un total: no es otro precio del producto de arriba.
            $words = array_filter($cells, fn (string $c): bool => preg_match('/\pL/u', $c) === 1);
            $total = preg_match('/^\s*(?:(?:sub)?total|suma)\b/imu', implode("\n", $words)) === 1;
            $out[] = ['row' => $at, 'cells' => array_values($row), 'above' => $words === [] || $total ? [] : array_diff_key($above, $cells), 'section' => $section, 'maybe' => $maybe];
            $above = $words + $above;
        }

        return $out;
    }

    /**
     * Las columnas donde casi todas las filas con más de una celda tienen un texto, y si ahí se escribe en mayúsculas. Null si no hay
     * filas con más de una celda: no hay con qué comparar.
     *
     * @param  array<int, list<string>>  $body
     * @return array<int, bool>|null
     */
    private static function texts(array $body): ?array
    {
        $rows = 0;
        $texts = $upper = [];
        foreach ($body as $row) {
            if (count(array_filter($row, fn (string $c): bool => $c !== '')) < 2) {
                continue;
            }
            $rows++;
            foreach ($row as $i => $cell) {
                if (preg_match('/\pL{3,}/u', $cell) === 1) {
                    $texts[$i] = ($texts[$i] ?? 0) + 1;
                    $upper[$i] = ($upper[$i] ?? 0) + (mb_strtoupper($cell) === $cell ? 1 : 0);
                }
            }
        }
        if ($rows === 0) {
            return null;
        }
        $out = [];
        foreach ($texts as $i => $count) {
            if ($count >= $rows / 2) {
                $out[$i] = $upper[$i] > $count / 2;
            }
        }

        return $out;
    }
}
