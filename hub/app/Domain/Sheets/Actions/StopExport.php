<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Actions;

use App\Domain\Sheets\Exports\ExportIndex;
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

    public function handle(SheetLink $link): void
    {
        $what = ExportNames::of(ExportScope::of($link, $this->current->get()));
        $link->forceFill(['status' => 'off'])->save();
        ExportIndex::forget($link->workspace_id);
        if (SheetRow::query()->where('link_id', $link->id)->whereNotNull('erase')->where('pending', true)->exists()) {
            $this->writer->handle($link);
        }
        DB::transaction(function () use ($link): void {
            SheetRow::query()->where('link_id', $link->id)->delete();
            $link->delete();
        });
        $this->audit->handle('sheets.export_stopped', null, ['what' => $what, 'file' => $link->file_name], $link->workspace_id);
    }
}
