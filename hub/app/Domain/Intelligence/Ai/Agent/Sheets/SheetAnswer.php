<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Sheets;

use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Sheets\Data\SheetMatches;
use App\Domain\Sheets\Data\SheetSnapshot;
use App\Domain\Sheets\Support\SheetTable;

/**
 * Lo que el agente recibe de una búsqueda en una hoja (0.90.0, docs/diseno/conexiones-abiertas.md §2.3): solo las columnas que la persona dejó
 * decir, tal como se leen en la hoja, y qué hacer con eso (`note`).
 *
 * - **Está**: la fila, o hasta cinco, y cuántas hay en total.
 * - **No está**: lo dice así. Si otras comparten palabras van aparte, solo con su nombre y sin su precio, para preguntar por ellas: nunca como
 *   si fueran la que se buscó.
 */
final class SheetAnswer
{
    /** Lo que recibe la IA cabe en lo que guarda el historial (`AgentActionRun::OUTPUT_MAX`). */
    private const MAX_BYTES = 3700;

    /** Hasta dónde se corta cada dato y cuántas columnas van de cada fila, hasta que quepa. */
    private const FITS = [[300, 30], [160, 30], [80, 30], [60, 12], [50, 5]];

    private const TITLE_MAX = 40;

    /** Minutos desde los que se dice de cuándo es la copia: antes de eso es la de siempre. */
    private const OLD = 5;

    /**
     * @param  'equal'|'contains'|'similar'|'none'  $level
     * @param  list<string>  $titles
     * @param  list<list<string>>  $rows  una celda vacía queda vacía
     * @param  list<string>  $alike  los nombres de las parecidas
     * @param  int|null  $minutes  de hace cuántos minutos es, si Google no contesta
     */
    private function __construct(
        public readonly string $level,
        public readonly int $total,
        public readonly array $titles,
        public readonly array $rows,
        public readonly array $alike,
        public readonly ?int $minutes,
        public readonly bool $cut,
    ) {}

    /**
     * @param  list<array{title: string, n: int, of: int, search: bool}>  $columns  las que eligió la persona
     * @param  list<int>  $at  dónde está cada una
     */
    public static function read(SheetTable $table, SheetMatches $matches, array $columns, array $at, SheetSnapshot $copy): self
    {
        $titles = $names = [];
        foreach ($columns as $i => $c) {
            $titles[] = mb_substr($c['title'], 0, self::TITLE_MAX).($c['of'] > 1 ? ' ('.__('columna :letter', ['letter' => SheetTable::letter($at[$i])]).')' : '');
            if ($c['search']) {
                $names[] = $at[$i];
            }
        }
        $rows = $alike = [];
        foreach ($matches->items as $item) {
            if (! $matches->found()) {
                $name = implode(' ', array_slice(array_values(array_filter(array_map(fn (int $c): string => $table->name($item, $c), $names), fn (string $n): bool => $n !== '')), 0, 1));
                $alike[] = mb_substr($name, 0, 120);

                continue;
            }
            $cells = $table->items[$item]['cells'];
            // Por donde se busca, el nombre de una celda unida vale para sus filas; en las demás, lo que está vacío no está.
            $rows[] = array_map(fn (array $c, int $i): string => $c['search'] ? $table->name($item, $i) : ($cells[$i] ?? ''), $columns, $at);
        }

        return new self($matches->level, $matches->total, $titles, $rows, array_values(array_unique(array_filter($alike, fn (string $n): bool => $n !== ''))),
            $copy->minutes() > self::OLD ? $copy->minutes() : null, $copy->cut);
    }

    public function found(): bool
    {
        return $this->rows !== [];
    }

    /**
     * Cada dato con el título de su columna; con varias filas, cada una en un valor.
     *
     * @return array<string, string>
     */
    public function values(): array
    {
        if (! $this->found()) {
            return [__('Resultado') => __('No está en la hoja')] + ($this->alike === [] ? [] : [__('Parecidos') => implode("\n", $this->alike)]);
        }
        $values = [];
        foreach (self::FITS as [$long, $wide]) {
            $values = [];
            foreach ($this->rows as $n => $row) {
                $said = [];
                foreach (array_slice($row, 0, $wide) as $i => $cell) {
                    $said[$this->titles[$i]] = $cell === '' ? __('sin dato') : (mb_strlen($cell) > $long ? mb_substr($cell, 0, $long - 1).'…' : $cell);
                }
                if (count($this->rows) === 1) {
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

    /** Qué hace la IA con esto. */
    public function note(): string
    {
        $old = $this->minutes === null ? '' : ' Google no contesta en este momento: esto es lo que decía la hoja hace '.$this->minutes.' minutos. Dilo así («según la hoja de hace '.$this->minutes.' minutos») si das un precio o una cantidad.';
        if (! $this->found()) {
            return match (true) {
                $this->alike !== [] => 'No está en la hoja del negocio como lo pidió. Los parecidos no son lo que pidió: pregúntale si se refiere a uno de ellos y, si dice que sí, búscalo por ese nombre. No des todavía ningún precio ni digas que es lo mismo.',
                default => 'No está en la hoja del negocio. Dile que no lo encontraste, sin inventar un dato ni ofrecer otro como si fuera ese. Si se puede llamar de otra forma, búscalo una vez más con ese nombre; si no, ofrécele confirmarlo con una persona.',
            }.($this->cut ? ' La hoja es más larga de lo que se alcanza a leer: puede que esté más abajo, así que no digas que no lo manejan.' : '').$old;
        }
        $empty = in_array('', array_merge(...$this->rows), true) ? ' Lo que dice «sin dato» no está escrito en la hoja: dile que no lo tienes a mano; no lo calcules ni lo inventes.' : '';
        $shown = count($this->rows);

        return match (true) {
            $this->total > $shown => 'En la hoja del negocio hay '.$this->total.' que coinciden y aquí van '.$shown.'. No digas que son todas: pídele un dato más (la medida, el color, la referencia) y busca otra vez.',
            $shown > 1 => 'Son '.$shown.' opciones distintas de la hoja del negocio: dile cuáles son con sus datos tal cual, o pregúntale cuál quiere. No las mezcles ni elijas por él.',
            default => 'Es lo que dice la hoja del negocio: úsalo tal cual, sin agregar ni calcular cifras.',
        }.$empty.$old;
    }

    public function outcome(int $ms): ActionOutcome
    {
        return new ActionOutcome(true, null, $ms, $this->values(), note: $this->note(), found: $this->found());
    }
}
