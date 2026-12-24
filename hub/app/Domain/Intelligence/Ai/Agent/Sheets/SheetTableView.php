<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Sheets;

use App\Domain\Sheets\Data\SheetSnapshot;
use App\Domain\Sheets\Support\SheetTable;

/**
 * Lo que ve la persona al elegir las columnas de su hoja (0.90.0): dónde están los títulos, sus primeras filas y qué no se va a poder leer.
 * Es su hoja, así que aquí sí salen todas las columnas.
 */
final class SheetTableView
{
    /** Las primeras filas que se muestran. */
    private const ROWS = 5;

    private const TITLE_ROWS = 12;

    private const CELL_MAX = 120;

    /**
     * @param  int|null  $header  la fila de los títulos que dijo la persona, desde cero
     * @param  list<array{title: string, n: int}>  $used  las columnas que ya usa la acción: sus títulos se encuentran aunque hayan cambiado de fila
     * @return array{empty: bool, header_row: int, titled: bool, title_rows: list<array{row: int, text: string}>,
     *               columns: list<array{index: int, letter: string, title: string, n: int, of: int, filled: int, lookup: string|null, append: array{source: string|null, type: string, required: bool}}>,
     *               rows: list<array{row: int, cells: array<int, string>}>, total: int, carried: int, cut: bool, wide: bool, read_at: string}
     */
    public static function of(SheetSnapshot $copy, ?int $header, array $used = []): array
    {
        $table = SheetTable::read($copy->rows, $header, $used);
        $columns = array_map(fn (array $c): array => $c + ['lookup' => $c['title'] === '' ? null : SheetGuess::lookup($c['title']), 'append' => SheetGuess::append($c['title'])], $table->columns);
        $rows = [];
        foreach (array_slice($table->items, 0, self::ROWS) as $item) {
            $cells = [];
            foreach ($table->columns as $c) {
                $cells[$c['index']] = mb_substr($item['cells'][$c['index']] ?? '', 0, self::CELL_MAX);
            }
            $rows[] = ['row' => $item['row'] + 1, 'cells' => $cells];
        }
        // El nombre que se escribió una sola vez (o en una celda unida) y vale para las filas de abajo.
        $name = null;
        foreach ($columns as $c) {
            $name ??= $c['lookup'] === 'name' ? $c['index'] : null;
        }
        $carried = $name === null ? 0 : count(array_filter($table->items, fn (array $i): bool => ($i['cells'][$name] ?? '') === '' && ($i['above'][$name] ?? '') !== ''));

        return [
            'empty' => $table->isEmpty(), 'header_row' => $table->header, 'titled' => $table->titled, 'title_rows' => self::titleRows($copy->rows),
            'columns' => $columns, 'rows' => $rows, 'total' => count($table->items), 'carried' => $carried,
            'cut' => $copy->cut, 'wide' => $copy->wide, 'read_at' => $copy->at->toIso8601String(),
        ];
    }

    /**
     * Las filas donde pueden estar los títulos, para que la persona diga cuál.
     *
     * @param  list<list<string>>  $rows
     * @return list<array{row: int, text: string}>
     */
    private static function titleRows(array $rows): array
    {
        $out = [];
        foreach (array_slice($rows, 0, SheetTable::HEADER_ROWS) as $i => $row) {
            $text = implode(' · ', array_filter($row, fn (string $c): bool => $c !== ''));
            if ($text !== '') {
                $out[] = ['row' => $i, 'text' => mb_substr($text, 0, self::CELL_MAX)];
            }
        }

        return array_slice($out, 0, self::TITLE_ROWS);
    }
}
