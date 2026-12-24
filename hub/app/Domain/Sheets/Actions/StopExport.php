<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Actions;

use App\Domain\Sheets\Exports\ExportCodes;
use App\Domain\Sheets\Exports\ExportIndex;
use App\Domain\Sheets\Exports\ExportLock;
use App\Domain\Sheets\Exports\ExportNames;
use App\Domain\Sheets\Exports\ExportScope;
use App\Domain\Sheets\Exports\SheetWriter;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Models\SheetRow;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * «Dejar de guardar» (0.90.0): la hoja se queda en el Google de la persona como está y la app la olvida. Si alguien acababa de pedir que
 * borraran sus datos, su fila se vacía antes: después ya no hay cómo encontrarla.
 */
final class StopExport
{
    public function __construct(private readonly SheetWriter $writer, private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** @return list<string> los códigos de las filas que no se pudieron vaciar: hay que borrarlas a mano */
    public function handle(SheetLink $link): array
    {
        $what = ExportNames::of(ExportScope::of($link, $this->current->get()));
        $left = ExportLock::wait($link, function () use ($link): array {
            $link->forceFill(['status' => 'off'])->save();
            ExportIndex::forget($link->workspace_id);
            $erase = fn () => SheetRow::query()->where('link_id', $link->id)->whereNotNull('erase')->where('pending', true)->where('state', '<>', 'gone');
            if ($erase()->exists()) {
                $this->writer->run($link);
            }
            $left = array_values($erase()->orderBy('id')->get()->map(fn (SheetRow $r): string => ExportCodes::of($r->record, $r->record_id))->all());
            DB::transaction(function () use ($link): void {
                SheetRow::query()->where('link_id', $link->id)->delete();
                $link->delete();
            });

            return $left;
        });
        $this->audit->handle('sheets.export_stopped', null, ['what' => $what, 'file' => $link->file_name], $link->workspace_id);

        return $left;
    }
}
