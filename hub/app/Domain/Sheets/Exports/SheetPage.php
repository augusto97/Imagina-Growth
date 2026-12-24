<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetGlance;
use App\Domain\Sheets\Models\SheetLink;

/**
 * La pestaña como está en este momento: dónde quedó cada columna y en qué fila está cada código. Se mira justo antes de escribir y otra vez
 * después; entre una y otra la persona pudo ordenar, borrar o mover.
 */
final class SheetPage
{
    /** Filas que se miran para saber si una columna con otro título es la nuestra. */
    private const SAMPLE = 60;

    /** @var array<string, int> clave de la columna => su número */
    public array $at = [];

    /** La fila de los títulos. */
    public int $row = 0;

    /** @var array<string, list<int>> código => sus filas */
    public array $rows = [];

    /** @var array<int, string> fila => su código */
    public array $codes = [];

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
        [$this->at, $this->row, $this->rows, $this->codes] = [$layout->at, $layout->row, [], []];
        foreach ($codes ? $seen->column : [] as $row => $code) {
            if ($row > $layout->row) {
                $this->rows[trim($code)][] = $row;
                $this->codes[$row] = trim($code);
            }
        }
        $this->remember(['row' => $layout->row, 'at' => $layout->at]);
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
     * Un título que no está: ¿lo cambió la persona? Se sabe por lo que hay escrito debajo, si las demás columnas no se movieron. Con eso claro se
     * sigue con el título que ella puso; con cualquier duda, falta.
     */
    private function renamed(SheetLayout $layout): SheetLayout
    {
        $before = (array) ($this->link->layout['at'] ?? []);
        if ($layout->at === [] || array_intersect_key($before, $layout->at) != $layout->at) {
            return $layout;
        }
        $seen = $this->glance(null, self::SAMPLE);
        $code = (int) ($before[ExportColumn::CODE] ?? 0);
        [$body, $ids] = [[], []];
        foreach (array_slice($seen->head, $layout->row + 1) as $row) {
            if (($read = ExportCodes::read($row[$code] ?? '')) !== null) {
                $body[$read[1]] = $row;
                $ids[$read[0]][] = $read[1];
            }
        }
        $says = $ids === [] ? [] : ExportSubjects::source($this->scope->subject)->values($this->scope, $ids);
        $names = [];
        foreach ($layout->missing as $key) {
            $column = (int) ($before[$key] ?? -1);
            $name = trim((string) ($seen->head[$layout->row][$column] ?? ''));
            if ($name === '' || ! $this->isOurs($key, $column, $body, $says)) {
                return $layout;
            }
            $names[$key] = $name;
        }
        $this->remember(['renamed' => $names + (array) ($this->link->layout['renamed'] ?? [])]);

        return SheetLayout::read($seen->head, self::titles($this->link));
    }

    /**
     * ¿Lo que hay en esa columna es lo que escribimos nosotros?
     *
     * @param  array<array-key, list<string>>  $body  las filas con un código nuestro, por el id del registro
     * @param  array<array-key, ExportRecord>  $says
     */
    private function isOurs(string $key, int $column, array $body, array $says): bool
    {
        if ($key === ExportColumn::CODE) {
            return $body !== [];
        }
        [$equal, $all] = [0, 0];
        foreach ($body as $id => $row) {
            $value = $says[$id]->values[$key] ?? null;
            if ($value !== null) {
                $all++;
                $equal += (int) SheetText::same($value, $row[$column] ?? '');
            }
        }

        // Algo pudo cambiar hace un momento y no haberse escrito todavía: no se pide que coincida todo.
        return $all > 0 && $equal / $all >= 0.7;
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
