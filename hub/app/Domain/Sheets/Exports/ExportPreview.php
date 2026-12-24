<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use Carbon\CarbonImmutable;

/** Cómo va a quedar la hoja antes de crearla: las columnas que se pueden elegir y las últimas filas de verdad. No llama a Google. */
final class ExportPreview
{
    /** «Traer también lo anterior»: nada, 30 días, 90 días o un año. */
    public const DAYS = [0, 30, 90, 365];

    private const ROWS = 5;

    /** Lo que se ve de una celda larga. */
    private const CELL = 120;

    /** @return array{what: string, file: string, columns: list<array{key: string, title: string, kind: string, chosen: bool}>, codes: list<string>, rows: list<list<string>>, counts: array<int, int>, past_max: int} */
    public function of(ExportScope $scope): array
    {
        $source = ExportSubjects::source($scope->subject);
        $columns = $source->columns($scope);
        $all = $scope->from(CarbonImmutable::createFromTimestamp(0));
        $found = array_reverse($source->find($all, self::ROWS));   // como en la hoja: lo más nuevo, abajo
        $ids = [];
        foreach ($found as $one) {
            $ids[$one['record']][] = $one['id'];
        }
        $says = $ids === [] ? [] : $source->values($all, $ids);
        [$codes, $rows] = [[], []];
        foreach ($found as $one) {
            $record = $says[$one['id']] ?? null;
            if ($record !== null) {
                $codes[] = ExportCodes::of($one['record'], $one['id']);
                $rows[] = array_map(fn (ExportColumn $c): string => mb_substr(SheetText::show($record->values[$c->key] ?? null, $c->kind, $c->decimals, $scope->workspace), 0, self::CELL), $columns);
            }
        }

        return [
            'what' => ExportNames::of($scope),
            'file' => ExportNames::file($scope),
            'columns' => array_map(fn (ExportColumn $c): array => ['key' => $c->key, 'title' => $c->title, 'kind' => $c->kind, 'chosen' => $c->chosen], $columns),
            // La primera columna de la hoja: con él se encuentra cada fila.
            'codes' => $codes,
            'rows' => $rows,
            // Cuántas filas entran con cada plazo.
            'counts' => array_combine(self::DAYS, array_map(fn (int $days): int => $source->count($scope->from(now()->toImmutable()->subDays($days))), self::DAYS)),
            // De las que haya, las más recientes que caben en «Traer también lo anterior».
            'past_max' => ExportQueue::PAST_MAX,
        ];
    }
}
