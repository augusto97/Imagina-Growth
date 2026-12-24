<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetCell;
use App\Domain\Sheets\Data\SheetChanges;
use App\Domain\Sheets\Data\SheetColumn;
use App\Domain\Sheets\Data\SheetDate;
use App\Domain\Sheets\Data\SheetGlance;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Models\SheetRow;
use App\Domain\Sheets\Support\SheetsError;

/**
 * La pestaña como está en este momento: dónde quedó cada columna y en qué fila está cada código. Se mira justo antes de escribir y otra vez
 * después; entre una y otra la persona pudo ordenar, borrar o mover.
 */
final class SheetPage
{
    /** Filas que se miran para saber si una columna con otro título es la nuestra. */
    private const SAMPLE = 60;

    /** Filas de las que se recuerda la huella de cada celda, para reconocer la columna aunque el dato acabe de cambiar. */
    private const MARKED = 5;

    /** @var array<string, int> clave de la columna => su número */
    public array $at = [];

    /** La fila de los títulos. */
    public int $row = 0;

    /** @var array<string, list<int>> código => sus filas */
    public array $rows = [];

    /** @var array<int, string> fila => su código */
    public array $codes = [];

    /** @var list<string> todos los títulos, también los de la persona */
    public array $heads = [];

    public function __construct(private readonly SheetsApi $sheets, private readonly SheetLink $link, private readonly ExportScope $scope) {}

    /**
     * Vuelve a mirar. Con `$codes`, también en qué fila está cada código (una sola lectura si la columna sigue donde estaba).
     *
     * @throws SheetProblem un título que falta o que está dos veces
     */
    public function look(bool $codes): void
    {
        $guess = $this->link->layout['at'][ExportColumn::CODE] ?? 0;
        $seen = $this->glance($codes ? $guess : null);
        $layout = SheetLayout::read($seen->head, self::titles($this->link));
        if ($layout->missing !== [] && $layout->twice === null) {
            $layout = $this->renamed($layout);
        }
        if (! $layout->complete()) {
            throw new SheetProblem($layout->twice !== null ? 'column_twice' : 'column_missing', self::titles($this->link)[$layout->twice ?? $layout->missing[0]]);
        }
        if ($codes && $layout->at[ExportColumn::CODE] !== $guess) {
            $seen = $this->glance($layout->at[ExportColumn::CODE]);
        }
        [$this->at, $this->row, $this->rows, $this->codes, $this->heads] = [$layout->at, $layout->row, [], [], $seen->head[$layout->row] ?? []];
        foreach ($codes ? $seen->column : [] as $row => $code) {
            if ($row > $layout->row) {
                $this->rows[trim($code)][] = $row;
                $this->codes[$row] = trim($code);
            }
        }
        $this->remember(['row' => $layout->row, 'at' => $layout->at]);
    }

    /**
     * Estas filas quedaron escritas (y estas otras ya no están): se recuerda la huella de las primeras.
     *
     * @param  list<SheetLine>  $lines
     * @param  list<SheetLine>  $gone
     */
    public function wrote(array $lines, array $gone = []): void
    {
        $marks = array_diff_key((array) ($this->link->layout['marks'] ?? []), array_flip(array_map(fn (SheetLine $l): string => $l->code, $gone)));
        foreach ($lines as $line) {
            if ($line->hash === null) {
                unset($marks[$line->code]);   // la fila de alguien que se borró
            } elseif (isset($marks[$line->code]) || count($marks) < self::MARKED) {
                foreach ($line->values as $key => $value) {
                    $marks[$line->code][$key] = $this->mark($key, $value);
                }
            }
        }
        $this->remember(['marks' => $marks]);
    }

    /** @return array<string, int> dónde están las nuestras, sin la del código */
    public function ours(): array
    {
        return array_diff_key($this->at, [ExportColumn::CODE => true]);
    }

    /**
     * En qué filas quedaron esos códigos dentro de otra columna.
     *
     * @param  list<string>  $codes
     * @return list<int>
     */
    public function find(array $codes, int $column): array
    {
        return array_keys(array_filter($this->glance($column)->column, fn (string $code): bool => in_array(trim($code), $codes, true)));
    }

    /**
     * Los títulos que lleva la hoja: el que puso la persona, si lo cambió.
     *
     * @return array<string, string>
     */
    public static function titles(SheetLink $link): array
    {
        $ours = array_column((array) $link->columns, 'title', 'key');

        return array_replace($ours, array_intersect_key((array) ($link->layout['renamed'] ?? []), $ours));
    }

    /**
     * La primera columna libre a la derecha de todo lo que hay, también de lo que la persona escribió sin título, o null si no caben tantas.
     */
    public function free(int $count): ?int
    {
        $width = count($this->sheets->rows($this->link->workspace_id, $this->link->file_id, $this->link->tab_id, 1000, 1000)[0] ?? []);
        $tab = $this->sheets->open($this->link->workspace_id, $this->link->file_id)->tab($this->link->tab_id) ?? throw new SheetsError('tab');

        return $width + $count <= $tab->columns ? $width : null;
    }

    /**
     * Vuelve a poner las columnas que faltan: si solo se borró el título, en su sitio; si se borró la columna, al final. En null no se puede
     * (ya no están los códigos, o no queda sitio) y hay que empezar en una pestaña nueva; si no, cuántas hay que volver a llenar.
     */
    public function restore(): ?int
    {
        $titles = self::titles($this->link);
        $layout = SheetLayout::read($this->glance(null)->head, $titles);
        if ($layout->twice !== null) {
            throw new SheetProblem('column_twice', $titles[$layout->twice]);
        }
        $placed = $layout->missing === [] ? [] : $this->placed($layout);
        [$cells, $lost] = [[], array_flip($layout->missing)];
        foreach ($placed as $key => [$column, $name]) {
            unset($lost[$key]);
            $name === '' ? $cells[] = new SheetCell($layout->row, $column, $titles[$key]) : $this->remember(['renamed' => [$key => $name] + (array) ($this->link->layout['renamed'] ?? [])]);
        }
        if (isset($lost[ExportColumn::CODE])) {
            return null;
        }
        $add = array_values(array_filter((array) $this->link->columns, fn (array $c): bool => isset($lost[$c['key']])));
        $free = $add === [] ? 0 : $this->free(count($add));
        if ($free === null) {
            return null;
        }
        if ($cells !== []) {
            $this->sheets->change($this->link->workspace_id, $this->link->file_id, $this->link->tab_id, new SheetChanges($cells, []), true);
        }
        $this->sheets->addColumns($this->link->workspace_id, $this->link->file_id, $this->link->tab_id, $layout->row, $free,
            array_map(fn (array $c): SheetColumn => ExportColumn::sheet(['title' => $titles[$c['key']]] + $c), $add));

        return count($add);
    }

    /**
     * Las columnas nuestras que no están en la hoja.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $layout = SheetLayout::read($this->glance(null)->head, self::titles($this->link));

        return ($layout->missing === [] ? $layout : $this->renamed($layout))->missing;
    }

    /**
     * Un título que no está: ¿lo cambió la persona? Se sabe por lo que hay escrito debajo, si las demás columnas no se movieron. Con eso claro se
     * sigue con el título que ella puso; con cualquier duda, falta.
     */
    private function renamed(SheetLayout $layout): SheetLayout
    {
        $names = array_filter(array_map(fn (array $p): string => $p[1], $this->placed($layout)), fn (string $name): bool => $name !== '');
        if ($names === []) {
            return $layout;
        }
        $this->remember(['renamed' => $names + (array) ($this->link->layout['renamed'] ?? [])]);

        return SheetLayout::read($this->glance(null)->head, self::titles($this->link));
    }

    /**
     * De las que perdieron su título, las que siguen en su sitio: lo que hay debajo es lo que escribimos nosotros.
     *
     * @return array<string, array{0: int, 1: string}> clave => en qué columna y qué título tiene ahora (vacío, si lo borraron)
     */
    private function placed(SheetLayout $layout): array
    {
        $before = (array) ($this->link->layout['at'] ?? []);
        if ($layout->at === [] || array_intersect_key($before, $layout->at) != $layout->at) {
            return [];
        }
        $seen = $this->glance(null, self::SAMPLE);
        $rows = array_slice($seen->head, $layout->row + 1);
        $code = (int) ($before[ExportColumn::CODE] ?? 0);
        [$body, $ids] = [[], []];
        foreach ($rows as $row) {
            if (($read = ExportCodes::read($row[$code] ?? '')) !== null) {
                $body[trim($row[$code])] = $row;
                $ids[$read[0]][] = $read[1];
            }
        }
        $says = $ids === [] ? [] : ExportSubjects::source($this->scope->subject)->values($this->scope, $ids);
        $out = [];
        foreach ($layout->missing as $key) {
            $column = (int) ($before[$key] ?? -1);
            if ($column < 0) {
                continue;
            }
            $ours = $key === ExportColumn::CODE && $body !== [] ? true : $this->isOurs($key, $column, $body, $says);
            // Nada que comparar: la hoja está recién hecha o esa columna va vacía. Con otra de las nuestras a su derecha y sin nada escrito debajo,
            // solo le cambiaron el título; la última pudo ser borrada y reemplazada por una de la persona.
            $ours ??= max($layout->at) > $column && trim(implode('', array_column($rows, $column))) === '' && ($key !== ExportColumn::CODE || ! $this->written());
            if ($ours) {
                $out[$key] = [$column, trim((string) ($seen->head[$layout->row][$column] ?? ''))];
            }
        }

        return $out;
    }

    /**
     * ¿Lo que hay en esa columna es lo que escribimos nosotros? Primero, contra la huella de lo último que se escribió en las filas marcadas; si no
     * se ve ninguna, contra lo que dice hoy la app, donde algo pudo cambiar hace un momento: no se pide que coincida todo. Null: no hay con qué saberlo.
     *
     * @param  array<string, list<string>>  $body  las filas con un código nuestro, por su código
     * @param  array<array-key, ExportRecord>  $says
     */
    private function isOurs(string $key, int $column, array $body, array $says): ?bool
    {
        $marks = array_intersect_key((array) ($this->link->layout['marks'] ?? []), $body);
        [$equal, $all] = [0, 0];
        foreach ($marks !== [] ? $marks : $body as $code => $_) {
            $there = $body[$code][$column] ?? '';
            if ($marks !== []) {
                $mark = $marks[$code][$key] ?? $this->mark($key, '');
                $counts = $mark !== $this->mark($key, '') || trim($there) !== '';
                $same = $mark === $this->mark($key, $there);
            } else {
                $value = $says[ExportCodes::read($code)[1] ?? '']->values[$key] ?? null;
                [$counts, $same] = [$value !== null, SheetText::same($value, $there)];
            }
            $all += (int) $counts;
            $equal += (int) ($counts && $same);
        }

        return $all === 0 ? null : $equal / $all >= 0.7;
    }

    /** La huella de una celda, con la clave de la app: sirve para comparar y no dice qué tenía. */
    private function mark(string $key, string|int|float|bool|SheetDate|null $value): string
    {
        $kind = array_column((array) $this->link->columns, 'kind', 'key')[$key] ?? 'text';

        return substr(hash_hmac('sha256', $key.'|'.SheetText::core($value, $kind), $this->link->id.config('app.key')), 0, 10);
    }

    private function written(): bool
    {
        return SheetRow::query()->where('link_id', $this->link->id)->whereIn('state', ['sending', 'written'])->exists();
    }

    /** @param array<string, mixed> $facts */
    private function remember(array $facts): void
    {
        $layout = $facts + (array) $this->link->layout;
        if ($layout != $this->link->layout) {
            $this->link->forceFill(['layout' => $layout])->save();
        }
    }

    private function glance(?int $column, int $head = SheetLayout::HEAD): SheetGlance
    {
        return $this->sheets->glance($this->link->workspace_id, $this->link->file_id, $this->link->tab_id, $head, $column);
    }
}
