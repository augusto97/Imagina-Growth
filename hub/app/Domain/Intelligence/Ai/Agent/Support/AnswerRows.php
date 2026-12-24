<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

/**
 * Las filas que encontró una búsqueda, como las recibe la IA (0.90.0): con una, cada dato con el título de su columna; con varias, cada una en
 * un valor, para que no se mezclen. Lo que está vacío dice «sin dato», nunca queda por fuera en silencio.
 */
final class AnswerRows
{
    /** Lo que recibe la IA cabe en lo que guarda el historial (`AgentActionRun::OUTPUT_MAX`). */
    private const MAX_BYTES = 3700;

    /** Hasta dónde se corta cada dato y cuántas columnas van de cada fila, hasta que quepa. */
    private const FITS = [[300, 30], [160, 30], [80, 30], [60, 12], [50, 5]];

    /**
     * @param  list<string>  $titles
     * @param  list<list<string>>  $rows  cada una con una celda por título; la vacía queda vacía
     * @return array<string, string>
     */
    public static function values(array $titles, array $rows): array
    {
        $values = [];
        foreach (self::FITS as [$long, $wide]) {
            $values = [];
            foreach ($rows as $n => $row) {
                $said = [];
                foreach (array_slice($row, 0, $wide) as $i => $cell) {
                    $said[$titles[$i]] = $cell === '' ? __('sin dato') : (mb_strlen($cell) > $long ? mb_substr($cell, 0, $long - 1).'…' : $cell);
                }
                if (count($rows) === 1) {
                    $values = $said;
                } else {
                    $values[__('Opción :n', ['n' => $n + 1])] = implode("\n", array_map(fn (string $title, string $cell): string => $title.': '.$cell, array_map(strval(...), array_keys($said)), $said));
                }
            }
            if (strlen((string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= self::MAX_BYTES) {
                break;
            }
        }

        return $values;
    }

    /**
     * Lo que hay que decirle si algún dato está vacío, o nada.
     *
     * @param  list<list<string>>  $rows
     */
    public static function emptyNote(array $rows): string
    {
        return in_array('', array_merge(...$rows), true) ? ' Lo que dice «sin dato» no está escrito ahí: dile que no lo tienes a mano; no lo calcules ni lo inventes.' : '';
    }
}
