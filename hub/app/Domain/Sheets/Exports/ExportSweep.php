<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Models\SheetRow;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * El repaso de la noche de una hoja (0.90.0): compara lo que dice cada fila con lo que dice hoy la app y deja pendiente lo que no coincide.
 * Encuentra lo que cambió sin avisar: una etiqueta puesta en masa, el nombre de alguien del equipo, un cobro que venció, un registro que se
 * borró. Solo lee lo que está en la hoja, por partes, y no llama a Google si todo coincide.
 */
final class ExportSweep
{
    private const CHUNK = 500;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** @return int filas que quedaron por corregir o agregar */
    public function handle(SheetLink $link): int
    {
        if ($link->status === 'off') {
            return 0;
        }
        $scope = ExportScope::of($link, $this->current->get());
        $source = ExportSubjects::source($scope->subject);
        $count = 0;
        foreach ([false, true] as $old) {
            for ($last = 0; ; $last = (int) $rows->max('id')) {
                $rows = SheetRow::query()->where('link_id', $link->id)->where('pending', false)->where('old', $old)->where('id', '>', $last)->orderBy('id')->limit(self::CHUNK)->get();
                if ($rows->isEmpty()) {
                    break;
                }
                $ids = [];
                foreach ($rows as $row) {
                    if ($row->state === 'written' && $row->erase === null) {
                        $ids[$row->record][] = $row->record_id;
                    }
                }
                $says = $ids === [] ? [] : $source->values($scope, $ids);
                $wrong = $rows->filter(fn (SheetRow $row): bool => $row->state === 'written' && $row->erase === null
                    && SheetLine::of($link, $row->record, $row->record_id, $says[$row->record_id] ?? null, null)->hash !== $row->hash)->pluck('id')->all();
                $count += $wrong === [] ? 0 : SheetRow::query()->whereIn('id', $wrong)->where('pending', false)->update(['pending' => true, 'old' => true]);
            }
        }
        // Lo que entró sin pasar por la cola: desde el último repaso, con dos días de margen.
        $since = $link->swept_at?->toImmutable()->subDays(2) ?? $scope->since;
        $count += ExportQueue::fill($link, $since->greaterThan($scope->since) ? $scope->from($since) : $scope);
        $link->forceFill(['swept_at' => now()])->save();

        return $count;
    }
}
